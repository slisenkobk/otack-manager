// kanban-toolbar.js — filter chips, search, mine-only toggle, sort toggle.
//
// Cross-module state:
// - `renderCounts` / `loadAll` come from `./kanban-load.js`, which in turn reads
//   the filter and sort state from here. Functions are hoisted so the
//   import cycle resolves cleanly at call time.
// - `_searchIds` / `_mineOnly` are module-private: the filter now in effect.
// - `mineOnly` persists per-project in localStorage under `kanban-mine-<id>`.
// - Sort mode persists per-project in localStorage under `kanban-sort-<id>`.

import { UI } from './ui.js';
import { logSilent, t } from './utils.js';
import { renderCounts, loadAll } from './kanban-load.js';

let _searchIds = null; // null = no server filter active; Set<int> otherwise
let _mineOnly = false;
let _request = 0;      // only the latest search answer is applied

export function isFilterActive() {
  return _searchIds !== null || _mineOnly;
}

export function applyVisibility(root) {
  const meId = +(root.dataset.currentUserId || 0);
  root.querySelectorAll('.kanban-card').forEach(card => {
    const id = +(card.dataset.taskId || 0);
    const assignee = +(card.dataset.assigneeId || 0);
    const matchesServer = _searchIds === null || _searchIds.has(id);
    // "Mine" = responsible (assignee) or one of the task's participants.
    const participants = (card.dataset.participantIds || '').split(',').map(Number).filter(Boolean);
    const matchesMine = !_mineOnly || assignee === meId || participants.includes(meId);
    card.style.display = matchesServer && matchesMine ? '' : 'none';
  });
}

async function applyFilter(root, q, tag, mineOnly) {
  const request = ++_request;
  let ids = null;
  // Hit server when there's a text query OR tag — server-side filtering & case-insensitive.
  if (q || tag) {
    const projectId = root.dataset.projectId;
    try {
      const params = new URLSearchParams();
      if (q) params.set('q', q);
      if (tag) params.set('tag', tag);
      const res = await fetch('/api/projects/' + projectId + '/tasks/search?' + params.toString(), {
        headers: { 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]')?.content || '' },
      });
      const data = await res.json();
      if (!res.ok || !Array.isArray(data.ids)) throw new Error('HTTP ' + res.status);
      ids = new Set(data.ids);
    } catch (e) {
      logSilent(e, 'kanban.search');
      if (request === _request) UI.toast(t('js.toast.task_search_failed'), 'error');
      ids = _searchIds; // keep what was shown: never silently show everything
    }
  }
  if (request !== _request) return;
  _searchIds = ids;
  _mineOnly = mineOnly;
  applyVisibility(root);
  renderCounts(root);
  if (isFilterActive()) loadAll(root);
}

export function initToolbar(root) {
  const toolbar = document.querySelector('.kanban-toolbar');
  if (!toolbar) return;
  const search = toolbar.querySelector('[data-task-search]');
  const chips = toolbar.querySelectorAll('.kanban-tagbar .chip');
  const projectId = root.dataset.projectId;
  const mineKey = 'kanban-mine-' + projectId;
  let currentTag = '';
  let currentQ = '';
  let mineOnly = (() => { try { return localStorage.getItem(mineKey) === '1'; } catch { return false; } })();

  function refilter() { applyFilter(root, currentQ, currentTag, mineOnly); }

  chips.forEach(chip => {
    chip.addEventListener('click', () => {
      chips.forEach(c => c.classList.remove('chip--active'));
      chip.classList.add('chip--active');
      currentTag = chip.dataset.tag || '';
      refilter();
    });
  });

  if (search) {
    const trigger = () => { currentQ = search.value.trim(); refilter(); };
    search.addEventListener('keydown', e => {
      if (e.key === 'Enter') { e.preventDefault(); trigger(); }
      if (e.key === 'Escape') { search.value = ''; trigger(); }
    });
    toolbar.querySelector('[data-task-search-submit]')?.addEventListener('click', trigger);
  }

  const mineBtn = toolbar.querySelector('[data-mine-toggle]');
  const mineLbl = toolbar.querySelector('[data-mine-label]');
  if (mineBtn) {
    const labelMine = mineBtn.dataset.labelMine || 'Mine';
    const labelAll  = mineBtn.dataset.labelAll  || 'All';
    function paintMine() {
      mineBtn.dataset.sort = mineOnly ? 'priority' : ''; // reuse highlight style
      mineLbl.textContent = mineOnly ? labelMine : labelAll;
    }
    paintMine();
    refilter();
    mineBtn.addEventListener('click', () => {
      mineOnly = !mineOnly;
      try { localStorage.setItem(mineKey, mineOnly ? '1' : '0'); } catch (e) { logSilent(e, 'kanban.localStorage.mineOnly'); }
      paintMine();
      refilter();
    });
  }

  const sortBtn = toolbar.querySelector('[data-sort-toggle]');
  const sortLbl = toolbar.querySelector('[data-sort-label]');
  const sortKey = 'kanban-sort-' + projectId;
  const labelPriority = sortBtn?.dataset.labelPriority || 'Priority';
  const labelManual   = sortBtn?.dataset.labelManual   || 'Manual';
  const sortLabels = {
    manual:   labelManual,
    priority: labelPriority,
    newest:   sortBtn?.dataset.labelNewest || 'Newest first',
    oldest:   sortBtn?.dataset.labelOldest || 'Oldest first',
  };
  // Click cycles through the modes in this order.
  const sortCycle = ['manual', 'priority', 'newest', 'oldest'];
  function setSortMode(mode) {
    if (!sortCycle.includes(mode)) mode = 'manual'; // stale/unknown localStorage value
    sortBtn.dataset.sort = mode;
    sortLbl.textContent = sortLabels[mode];
    applySort(root, mode);
    try { localStorage.setItem(sortKey, mode); } catch (e) { logSilent(e, 'kanban.localStorage.sort'); }
  }
  if (sortBtn) {
    const initial = (() => { try { return localStorage.getItem(sortKey); } catch { return null; } })() || 'manual';
    setSortMode(initial);
    sortBtn.addEventListener('click', () => {
      const i = sortCycle.indexOf(sortBtn.dataset.sort);
      setSortMode(sortCycle[(i + 1) % sortCycle.length]);
    });
  }
}

export function sortMode() {
  return document.querySelector('[data-sort-toggle]')?.dataset.sort || 'manual';
}

const PRIO_WEIGHT = { urgent: 4, high: 3, medium: 2, low: 1, none: 0 };
export function applySort(root, mode) {
  root.querySelectorAll('.kanban-list').forEach(list => {
    const cards = [...list.querySelectorAll('.kanban-card')];
    if (mode === 'priority') {
      cards.sort((a, b) => {
        const pa = PRIO_WEIGHT[a.dataset.priority || 'none'] ?? 0;
        const pb = PRIO_WEIGHT[b.dataset.priority || 'none'] ?? 0;
        if (pa !== pb) return pb - pa;
        return (+a.dataset.position || 0) - (+b.dataset.position || 0);
      });
    } else if (mode === 'newest' || mode === 'oldest') {
      // created_at is "YYYY-MM-DD HH:MM:SS" (or ISO), so string compare is
      // chronological; ties fall back to the task id (ids grow with time).
      const dir = mode === 'newest' ? -1 : 1;
      cards.sort((a, b) => {
        const ca = a.dataset.created || '';
        const cb = b.dataset.created || '';
        if (ca !== cb) return ca < cb ? -dir : dir;
        return ((+a.dataset.taskId || 0) - (+b.dataset.taskId || 0)) * dir;
      });
    } else {
      cards.sort((a, b) => (+a.dataset.position || 0) - (+b.dataset.position || 0));
    }
    cards.forEach(c => list.appendChild(c));
    const sentinel = list.querySelector('[data-load-sentinel]');
    if (sentinel) list.appendChild(sentinel); // the next page always lands last
  });
}
