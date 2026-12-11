// @ts-check
import { Collection } from './lib/collection.js';

/** @typedef {import('./lib/collection.js').Item} Item */

/** @template {HTMLElement} T @param {string} id @param {new () => T} type @returns {T} */
const byId = (id, type) => {
  const element = document.getElementById(id);
  if (!(element instanceof type)) throw new Error(`#${id} is missing`);
  return element;
};

const list = byId('list', HTMLUListElement);
const form = byId('add', HTMLFormElement);
const input = byId('new-title', HTMLInputElement);
const toast = byId('toast', HTMLElement);
const status = byId('status', HTMLElement);
const statusText = byId('status-text', HTMLElement);
const summary = byId('summary', HTMLElement);
const empty = byId('empty', HTMLElement);
const activity = byId('activity', HTMLOListElement);
const template = /** @type {HTMLTemplateElement} */ (byId('task-row', HTMLTemplateElement));

const tasks = new Collection('/api/tasks');
const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
const STATUS_LABEL = { connecting: 'Connecting', live: 'Live', offline: 'Offline, changes are kept' };

/** @type {Map<string, HTMLLIElement>} */
const rows = new Map();
let frame = 0;

// ── Rendering ────────────────────────────────────────────────────────────────────────────────────────────────
// State changes are cheap and frequent; the DOM is touched at most once per frame.
function schedule() {
  frame ||= requestAnimationFrame(() => {
    frame = 0;
    // Animate moves, inserts and removals as one view transition; skip it when nobody sees it.
    if (document.startViewTransition && !reducedMotion.matches && !document.hidden) {
      document.startViewTransition(render);
    } else {
      render();
    }
  });
}

function render() {
  const items = tasks.items;
  const ids = new Set(items.map((item) => item.id));

  for (const [id, row] of rows) {
    if (!ids.has(id)) {
      row.remove();
      rows.delete(id);
    }
  }

  items.forEach((item, index) => {
    let row = rows.get(item.id);
    if (!row) {
      row = /** @type {HTMLLIElement} */ (template.content.firstElementChild?.cloneNode(true));
      row.dataset.id = item.id;
      row.style.viewTransitionName = `task-${item.id}`;
      rows.set(item.id, row);
    }
    patch(row, item);
    if (list.children[index] !== row) list.insertBefore(row, list.children[index] ?? null);
  });

  const open = items.filter((item) => !item.done).length;
  summary.textContent = items.length ? `${open} open · ${items.length - open} done` : '';
  empty.hidden = items.length > 0;
  status.dataset.status = tasks.status;
  statusText.textContent = STATUS_LABEL[tasks.status];
}

/**
 * @param {HTMLLIElement} row
 * @param {Item} item
 */
function patch(row, item) {
  const done = /** @type {HTMLInputElement} */ (row.querySelector('.done'));
  const title = /** @type {HTMLElement} */ (row.querySelector('.title'));

  row.classList.toggle('is-done', item.done);
  row.classList.toggle('is-pending', item.pending);
  done.checked = item.done;
  // Never overwrite a title somebody is typing in: their edit wins until they commit it.
  if (title.textContent !== item.title && document.activeElement !== title) title.textContent = item.title;
}

// ── Input ────────────────────────────────────────────────────────────────────────────────────────────────────
form.addEventListener('submit', (event) => {
  event.preventDefault();
  const title = input.value.trim();
  if (!title) return;
  tasks.add(title);
  input.value = '';
});

/** @param {Event} event */
const rowOf = (event) => /** @type {HTMLElement} */ (event.target).closest('li');

list.addEventListener('change', (event) => {
  const row = rowOf(event);
  if (row?.dataset.id && event.target instanceof HTMLInputElement) {
    tasks.update(row.dataset.id, { done: event.target.checked });
  }
});

list.addEventListener('click', (event) => {
  const row = rowOf(event);
  if (row?.dataset.id && /** @type {HTMLElement} */ (event.target).closest('.remove')) tasks.remove(row.dataset.id);
});

list.addEventListener('keydown', (event) => {
  const target = /** @type {HTMLElement} */ (event.target);
  if (!target.classList.contains('title')) return;
  if (event.key === 'Enter') {
    event.preventDefault();
    target.blur();
  } else if (event.key === 'Escape') {
    const item = tasks.items.find((candidate) => candidate.id === rowOf(event)?.dataset.id);
    target.textContent = item?.title ?? '';
    target.blur();
  }
});

list.addEventListener('focusout', (event) => {
  const target = /** @type {HTMLElement} */ (event.target);
  const id = rowOf(event)?.dataset.id;
  if (!id || !target.classList.contains('title')) return;

  const title = (target.textContent ?? '').trim();
  const item = tasks.items.find((candidate) => candidate.id === id);
  if (title && item && title !== item.title) tasks.update(id, { title });
  else if (item) target.textContent = item.title; // empty or unchanged: put the real title back
});

// ── Feedback ─────────────────────────────────────────────────────────────────────────────────────────────────
let toastTimer = 0;

/** @param {string} message */
function notify(message) {
  toast.textContent = message;
  if (!toast.matches(':popover-open')) toast.showPopover?.();
  clearTimeout(toastTimer);
  // @ts-ignore
  toastTimer = setTimeout(() => toast.hidePopover?.(), 4_000);
}

const clock = new Intl.DateTimeFormat(undefined, { timeStyle: 'medium' });

tasks.addEventListener('update', schedule);
tasks.addEventListener('conflict', () => notify('Someone changed that task first. Showing their version.'));
tasks.addEventListener('rejected', (event) => {
  notify(Object.values(/** @type {CustomEvent} */ (event).detail.errors ?? {}).join(' ') || 'The server refused that.');
});
tasks.addEventListener('change', (event) => {
  const { seq, kind, task, id } = /** @type {CustomEvent} */ (event).detail;
  const entry = document.createElement('li');
  const time = document.createElement('time');
  time.textContent = clock.format();
  entry.append(time, ` #${seq} ${kind} ${task?.title ?? id.slice(0, 8)}`);
  activity.prepend(entry);
  while (activity.children.length > 20) activity.lastElementChild?.remove();
});

// ── Lifecycle ────────────────────────────────────────────────────────────────────────────────────────────────
// Close the connection when the page is put away, so it can enter the back/forward cache, and start again when it
// comes back. A tab that was hidden for a while may have been frozen and missed changes: reload the snapshot.
const boot = () => tasks.start().catch(() => addEventListener('online', boot, { once: true }));
let hiddenAt = 0;

addEventListener('pagehide', () => tasks.stop());
addEventListener('pageshow', (event) => event.persisted && void boot());
document.addEventListener('visibilitychange', () => {
  if (document.hidden) hiddenAt = Date.now();
  else if (hiddenAt && Date.now() - hiddenAt > 30_000) void tasks.resync().catch(() => {});
});

void boot();
