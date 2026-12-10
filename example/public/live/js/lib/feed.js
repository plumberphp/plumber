// @ts-check

/**
 * A change feed shared by every tab of the browser. One tab (the leader) holds the EventSource and relays what
 * it receives over a BroadcastChannel; the others just listen. The leader is whoever holds a Web Lock, so when
 * its tab closes the lock passes to the next tab, which resumes from its own cursor: no gap, no extra connection.
 *
 * The feed is a disposable: `using feed = connectFeed(...)`, or `stack.use(feed)`, closes the channel, releases
 * the lock and closes the EventSource.
 *
 * @typedef {'connecting' | 'live' | 'offline'} Status
 * @typedef {{ type: 'change', change: unknown } | { type: 'status', status: Status } | { type: 'reset' } | { type: 'sync' }} Message
 * @typedef {{
 *   url: string,
 *   name: string,
 *   cursor: () => number,
 *   onChange: (change: any) => void,
 *   onStatus: (status: Status) => void,
 *   onReset: () => void,
 * }} FeedOptions
 */

const BACKOFF_MS = [1_000, 2_000, 5_000, 10_000];

/**
 * @param {FeedOptions} options
 * @returns {Disposable & { restart: () => void }} `restart` reconnects the leader from the current cursor
 *   (after a reset)
 */
export function connectFeed({ url, name, cursor, onChange, onStatus, onReset }) {
  // Disposed in reverse order: the lock is released first, then the channel closes.
  const resources = new DisposableStack();
  const channel = resources.adopt(new BroadcastChannel(`live:${name}`), (channel) => channel.close());
  const { signal } = resources.adopt(new AbortController(), (controller) => controller.abort());
  /** @type {Status} */
  let status = 'connecting';
  /** @type {(() => void) | null} */
  let reconnect = null;

  /** @param {Status} next */
  const setStatus = (next) => {
    status = next;
    onStatus(next);
  };

  /** @param {Message} message */
  const share = (message) => channel.postMessage(message);

  channel.addEventListener('message', ({ data }) => {
    /** @type {Message} */
    const message = data;
    switch (message.type) {
      case 'change':
        onChange(message.change);
        break;
      case 'status':
        onStatus(message.status);
        break;
      case 'reset':
        onReset();
        break;
      case 'sync': // a tab that just opened asks the leader how things are
        if (reconnect) share({ type: 'status', status });
        break;
    }
  });

  share({ type: 'sync' });

  // Lead for as long as this tab holds the lock; `request` queues us while another tab does.
  navigator.locks
    .request(`live:${name}`, { signal }, () => lead())
    .catch(() => {}); // aborted while waiting: the tab is going away

  /** Holds the lock (by not returning) until the feed is disposed. */
  async function lead() {
    using leading = new DisposableStack();
    /** @type {EventSource | null} */
    let source = null;
    let attempt = 0;
    /** @type {ReturnType<typeof setTimeout> | undefined} */
    let timer;

    leading.defer(() => {
      clearTimeout(timer);
      source?.close();
      reconnect = null;
    });

    /** @param {Status} next */
    const publishStatus = (next) => {
      setStatus(next);
      share({ type: 'status', status: next });
    };

    const open = () => {
      source?.close();
      source = new EventSource(`${url}?cursor=${cursor()}`);

      source.addEventListener('hello', () => {
        attempt = 0;
        publishStatus('live');
      });
      source.addEventListener('change', (event) => {
        const change = JSON.parse(/** @type {MessageEvent<string>} */ (event).data);
        onChange(change);
        share({ type: 'change', change });
      });
      source.addEventListener('reset', () => {
        source?.close();
        onReset();
        share({ type: 'reset' });
      });
      source.addEventListener('error', () => {
        // The browser retries on its own while it is CONNECTING (and sends Last-Event-ID). CLOSED means a hard
        // failure (an HTTP error): reconnect ourselves, slower each time.
        publishStatus('offline');
        if (source?.readyState === EventSource.CLOSED) {
          timer = setTimeout(open, BACKOFF_MS[Math.min(attempt++, BACKOFF_MS.length - 1)]);
        }
      });
    };

    reconnect = () => {
      clearTimeout(timer);
      open();
    };
    open();

    await new Promise((resolve) => signal.addEventListener('abort', resolve, { once: true }));
  } // `leading` is disposed here: the timer and the EventSource go, and the lock is released

  return {
    restart: () => reconnect?.(),
    [Symbol.dispose]: () => resources.dispose(),
  };
}
