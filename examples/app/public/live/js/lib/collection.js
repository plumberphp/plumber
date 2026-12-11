// @ts-check
import { connectFeed } from './feed.js';

/**
 * A live collection: the server's copy, kept current by a change feed, with local edits laid over it.
 *
 * The view is always `server state + pending edits`, which makes optimistic updates fall out of the design:
 * an edit is visible at once because it is pending, and it stops being pending when the server confirms it (or
 * refuses it, in which case the server's state shows through again).
 *
 * Changes are idempotent by revision, so the feed can repeat or reorder them (a snapshot overlapping the feed,
 * the same change from two tabs, our own write coming back) and the state stays right.
 *
 * Events: `update` (the view changed), `change` (a change arrived, detail: the change), `conflict` (a write lost,
 * detail: `{ id, current }`) and `rejected` (the server refused the input, detail: `{ id, errors }`).
 *
 * @typedef {{ id: string, title: string, done: boolean, rev: number, createdAt: string }} Task
 * @typedef {Task & { pending: boolean }} Item
 * @typedef {{ seq: number, kind: 'upsert' | 'delete', id: string, rev: number, task: Task | null }} Change
 * @typedef {{ title: string, done: boolean, createdAt: string }} Draft
 * @typedef {import('./feed.js').Status} Status
 */
export class Collection extends EventTarget {
  #endpoint;
  /** @type {Map<string, Task>} */
  #server = new Map();
  /** @type {Map<string, number>} id -> revision of its deletion, so a late older upsert can't bring it back */
  #deleted = new Map();
  /** @type {Map<string, Draft | null>} null: a pending delete */
  #pending = new Map();
  #cursor = 0;
  /** @type {Status} */
  #status = 'connecting';
  /** @type {readonly Item[] | null} */
  #view = null;
  /** @type {{ stack: DisposableStack, signal: AbortSignal } | null} what a started collection holds: `stop()` disposes the stack */
  #session = null;
  /** @type {Promise<void> | null} the flush in progress */
  #flushing = null;
  /** @type {{ restart: () => void } | null} */
  #feed = null;

  /** @param {string} endpoint the collection's URL, e.g. `/api/tasks`; its feed is `${endpoint}/stream` */
  constructor(endpoint) {
    super();
    this.#endpoint = endpoint;
  }

  get status() {
    return this.#status;
  }

  /** @returns {readonly Item[]} the same array until something changes, newest first, open items on top */
  get items() {
    return (this.#view ??= this.#derive());
  }

  /** Loads a snapshot, then follows the feed from its cursor. Safe to call again: it starts over. */
  async start() {
    this.stop();
    const stack = new DisposableStack();
    const { signal } = stack.adopt(new AbortController(), (controller) => controller.abort());
    this.#session = { stack, signal };
    await this.#load(signal);
    if (signal.aborted) return;

    this.#feed = stack.use(connectFeed({
      url: `${this.#endpoint}/stream`,
      name: this.#endpoint,
      cursor: () => this.#cursor,
      onChange: (change) => this.#apply(change),
      onStatus: (status) => this.#setStatus(status),
      onReset: () => void this.#resync(),
    }));

    const online = () => void this.#flush();
    addEventListener('online', online);
    stack.defer(() => removeEventListener('online', online));
  }

  /** Loads a fresh snapshot over the current state, e.g. after the tab was frozen and may have missed changes. */
  async resync() {
    if (this.#session) await this.#load(this.#session.signal);
  }

  /** Closes the feed and every listener. Edits still pending stay pending. */
  stop() {
    this.#session?.stack.dispose();
    this.#session = null;
    this.#feed = null;
  }

  /** `using tasks = new Collection(url)` stops it at the end of the scope. */
  [Symbol.dispose]() {
    this.stop();
  }

  /** `await using`: stops, then waits for the edit that is on its way to the server. */
  async [Symbol.asyncDispose]() {
    this.stop();
    await this.#flushing;
  }

  /** @param {string} title */
  add(title) {
    this.#edit(crypto.randomUUID(), { title, done: false, createdAt: new Date().toISOString() });
  }

  /**
   * @param {string} id
   * @param {Partial<Pick<Draft, 'title' | 'done'>>} patch
   */
  update(id, patch) {
    const current = this.items.find((item) => item.id === id);
    if (current) this.#edit(id, { title: current.title, done: current.done, createdAt: current.createdAt, ...patch });
  }

  /** @param {string} id */
  remove(id) {
    this.#pending.set(id, null);
    this.#changed();
    void this.#flush();
  }

  /**
   * @param {string} id
   * @param {Draft} draft
   */
  #edit(id, draft) {
    this.#pending.set(id, draft);
    this.#changed();
    void this.#flush();
  }

  /** @param {AbortSignal} signal */
  async #load(signal) {
    try {
      // No custom headers: the page preloads this exact request (see index.html) and the preload only matches
      // a request that is the same.
      const response = await fetch(this.#endpoint, { signal });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      /** @type {{ cursor: number, items: Task[] }} */
      const snapshot = await response.json();

      this.#server = new Map(snapshot.items.map((task) => [task.id, task]));
      this.#deleted.clear();
      this.#cursor = snapshot.cursor;
      this.#changed();
      void this.#flush();
    } catch (error) {
      if (signal.aborted) return;
      this.#setStatus('offline');
      throw error;
    }
  }

  /** The feed's cursor is from another life of the data: start over from a fresh snapshot. */
  async #resync() {
    await this.resync();
    this.#feed?.restart();
  }

  /** @param {Change} change */
  #apply(change) {
    this.#cursor = Math.max(this.#cursor, change.seq);
    this.dispatchEvent(new CustomEvent('change', { detail: change }));

    if (change.kind === 'delete') this.#applyDelete(change.id, change.rev);
    else if (change.task) this.#applyUpsert(change.task);
  }

  /** @param {Task} task */
  #applyUpsert(task) {
    const known = Math.max(this.#server.get(task.id)?.rev ?? 0, this.#deleted.get(task.id) ?? 0);
    if (task.rev <= known) return;

    this.#server.set(task.id, task);
    this.#changed();
  }

  /**
   * @param {string} id
   * @param {number} rev
   */
  #applyDelete(id, rev) {
    if (rev <= (this.#deleted.get(id) ?? 0)) return;

    this.#deleted.set(id, rev);
    if ((this.#server.get(id)?.rev ?? 0) < rev) this.#server.delete(id);
    this.#changed();
  }

  /** One flush at a time: a call while one runs joins it, and its loop picks up the new edit. */
  #flush() {
    if (!this.#session) return Promise.resolve();

    return (this.#flushing ??= this.#drain().finally(() => {
      this.#flushing = null;
    }));
  }

  /** Sends pending edits one at a time, oldest first. Stops at the first failure to reach the server. */
  async #drain() {
    while (this.#pending.size > 0 && this.#session) {
      const [id, draft] = /** @type {[string, Draft | null]} */ (this.#pending.entries().next().value);
      if (!(await this.#send(id, draft))) return;
    }
  }

  /**
   * @param {string} id
   * @param {Draft | null} draft
   * @returns {Promise<boolean>} false: the server can't be reached, keep the edit and try later
   */
  async #send(id, draft) {
    const rev = this.#server.get(id)?.rev ?? 0;
    const url = `${this.#endpoint}/${id}`;

    try {
      const response =
        draft === null
          ? await fetch(url, { method: 'DELETE' })
          : await fetch(url, {
              method: 'PUT',
              headers: { 'content-type': 'application/json' },
              body: JSON.stringify({ title: draft.title, done: draft.done, rev }),
            });

      if (response.status >= 500) return false;

      const body = await response.json().catch(() => ({})); // 204 and error pages have none

      // An edit made while this one was in flight replaced it in `#pending`: leave that one for the next round.
      if (this.#pending.get(id) === draft) this.#pending.delete(id);

      if (response.ok) {
        if (draft === null) this.#applyDelete(id, rev + 1);
        else this.#applyUpsert(body);
      } else if (response.status === 409) {
        const { current } = body;
        if (current) this.#applyUpsert(current);
        else this.#applyDelete(id, rev + 1); // it was deleted elsewhere
        this.dispatchEvent(new CustomEvent('conflict', { detail: { id, current } }));
      } else {
        this.dispatchEvent(new CustomEvent('rejected', { detail: { id, errors: body.errors } }));
      }
      this.#changed();

      return true;
    } catch {
      return false; // offline: the edit stays pending and shows as such
    }
  }

  /** @returns {readonly Item[]} */
  #derive() {
    /** @type {Map<string, Item>} */
    const merged = new Map([...this.#server].map(([id, task]) => [id, { ...task, pending: false }]));

    for (const [id, draft] of this.#pending) {
      if (draft === null) merged.delete(id);
      else merged.set(id, { id, rev: 0, ...merged.get(id), ...draft, pending: true });
    }

    return Object.freeze(
      [...merged.values()].toSorted(
        (a, b) => Number(a.done) - Number(b.done) || b.createdAt.localeCompare(a.createdAt) || a.id.localeCompare(b.id),
      ),
    );
  }

  /** @param {Status} status */
  #setStatus(status) {
    if (status === this.#status) return;
    this.#status = status;
    this.dispatchEvent(new Event('update'));
    if (status === 'live') void this.#flush();
  }

  #changed() {
    this.#view = null;
    this.dispatchEvent(new Event('update'));
  }
}
