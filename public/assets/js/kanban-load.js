// kanban-load.js — column paging (sentinel, retry, load-all under a filter) and
// the header counts. `data-total` on a list is the full number of tasks in the
// column, `data-loaded` the server offset of the next page. A card placed past
// the unloaded ones carries `data-uncounted`: the server sends it again later.

import { t, logSilent } from './utils.js';
import { syncStrips } from './board-strips.js';
import { skeleton, whileLoading } from './skeleton.js';
import { applySort, applyVisibility, isFilterActive, sortMode } from './kanban-toolbar.js';

export function renderCounts(root) {
  root.querySelectorAll('.kanban-col').forEach(col => {
    const list = col.querySelector('.kanban-list');
    const countEl = col.querySelector('.kanban-col__count, .kanban-col-count');
    if (!list || !countEl) return;
    countEl.textContent = isFilterActive()
      ? [...list.querySelectorAll('.kanban-card')].filter(c => c.style.display !== 'none').length
      : list.dataset.total;
  });
  syncStrips(root);
}

const pending = new Map(); // list → in-flight request
let observer = null;

/** Loads the next page of a column. Resolves false when the request failed. */
export function loadPage(root, list) {
  const sentinel = list.querySelector('[data-load-sentinel]');
  if (!sentinel) return Promise.resolve(true);
  if (!pending.has(list)) {
    pending.set(list, fetchPage(root, list, sentinel).finally(() => pending.delete(list)));
  }
  return pending.get(list);
}

async function fetchPage(root, list, sentinel) {
  sentinel.dataset.label ||= sentinel.textContent.trim();
  sentinel.textContent = sentinel.dataset.label;
  sentinel.hidden = true; // the placeholders stand for it
  const offset = +(list.dataset.loaded || 0);
  try {
    const request = fetch('/api/projects/' + root.dataset.projectId + '/columns/' + list.dataset.columnId + '/tasks?offset=' + offset + '&limit=50', {
      headers: { 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]')?.content || '' },
    }).then(async res => ({ res, data: await res.json() }));
    const { res, data } = await whileLoading(request, skeleton('card', 2), n => sentinel.before(n));
    if (!res.ok || !data.ok) throw new Error('HTTP ' + res.status);
    // server-rendered HTML; parsed via DOMParser to avoid direct innerHTML assignment
    const doc = new DOMParser().parseFromString('<div>' + data.html + '</div>', 'text/html');
    const rows = doc.body.firstChild ? Array.from(doc.body.firstChild.children) : [];
    rows.forEach(card => {
      const known = root.querySelector('.kanban-card[data-task-id="' + card.dataset.taskId + '"]');
      if (known) delete known.dataset.uncounted;
      else sentinel.before(card);
    });
    list.dataset.loaded = String(offset + rows.length);
    list.dataset.total = String(data.total);
    if (!rows.length || offset + rows.length >= data.total) sentinel.remove();
    applyVisibility(root);
    applySort(root, sortMode()); // loaded cards join the current order
    renderCounts(root);
    return true;
  } catch (e) {
    logSilent(e, 'kanban.lazyLoad');
    showRetry(root, list, sentinel);
    return false;
  } finally {
    sentinel.hidden = false;
  }
}

function showRetry(root, list, sentinel) {
  const text = document.createElement('p');
  text.textContent = t('js.kanban.load_failed');
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'btn btn--secondary btn--sm';
  btn.textContent = t('js.kanban.load_retry');
  btn.addEventListener('click', async () => {
    if (!await loadPage(root, list)) return;
    if (isFilterActive()) loadAll(root);
    else if (sentinel.isConnected) observer?.observe(sentinel);
  });
  sentinel.replaceChildren(text, btn);
}

/** A filter has to see every card: fetch the columns to the end. */
export async function loadAll(root) {
  await Promise.all([...root.querySelectorAll('.kanban-list')].map(async list => {
    while (isFilterActive() && list.querySelector('[data-load-sentinel]')) {
      if (!await loadPage(root, list)) return;
    }
  }));
}

export function initLazyLoad(root) {
  if (!root.dataset.projectId) return;
  observer = new IntersectionObserver(async (entries) => {
    for (const entry of entries) {
      if (!entry.isIntersecting) continue;
      const sentinel = entry.target;
      observer.unobserve(sentinel);
      const ok = await loadPage(root, sentinel.closest('.kanban-list'));
      if (ok && sentinel.isConnected) observer.observe(sentinel);
    }
  }, { root: null, rootMargin: '200px' });
  root.querySelectorAll('[data-load-sentinel]').forEach(s => observer.observe(s));
}
