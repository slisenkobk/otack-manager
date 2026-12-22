// kanban-board.js — per-card render, drag/drop sortable, quick-add, card-click.
//
// Cross-module state:
// - `applySort` / `sortMode` come from `./kanban-toolbar.js` (the sort toggle's
//   mode lives in `[data-sort-toggle].dataset.sort` on the DOM).
// - Paging and header counts live in `./kanban-load.js`.
// - The active board root is passed in via `initKanban(root)` and threaded explicitly
//   to functions that need it; we do NOT rely on a module-level `root` constant.

import { api, UI } from './ui.js';
import { logSilent, t, loadSortable } from './utils.js';
import { applySort, sortMode } from './kanban-toolbar.js';
import { renderCounts } from './kanban-load.js';
import { bumpTotals, stripDrag } from './board-strips.js';

export function syncEmptyState(list) {
  if (!list) return;
  const hasCards    = !!list.querySelector('.kanban-card');
  const placeholder = list.querySelector('.kanban-empty');
  if (hasCards && placeholder) placeholder.remove();
  if (!hasCards && !placeholder) {
    const el = document.createElement('div');
    el.className = 'kanban-empty';
    el.textContent = t('js.kanban.empty');
    list.prepend(el);
  }
}

// ─── Position helpers ────────────────────────────────────────────────────────

function midpoint(prev, next) {
  if (prev == null && next == null) return 1024;
  if (prev == null) return next - 1024;
  if (next == null) return prev + 1024;
  return (prev + next) / 2;
}

// ─── Count badge ─────────────────────────────────────────────────────────────

function updateCardSubStatus(card, sub) {
  const head = card.querySelector('.kanban-card__head');
  if (!head) return;
  let badge = head.querySelector('.sub-status');
  if (sub) {
    if (!badge) {
      badge = document.createElement('span');
      head.querySelector('.kanban-card__id')?.after(badge);
    }
    badge.className = 'sub-status sub-status--' + sub;
    badge.textContent = sub === 'reopened' ? '↻ Reopened' : '↩ Returned';
  } else if (badge) {
    badge.remove();
  }
}

// Loaded offset of a list moves by `delta` when a counted card joins or leaves it.
function shiftLoaded(list, delta) {
  list.dataset.loaded = String(Math.max(0, +(list.dataset.loaded || 0) + delta));
}

// ─── Build card (for AJAX quick-add) ─────────────────────────────────────────

function buildCard(task) {
  const card = document.createElement('div');
  card.className = 'kanban-card';
  card.dataset.taskId = task.id;
  card.dataset.taskUrl = '/tasks/' + task.id;
  card.dataset.position = task.position;
  card.dataset.priority = task.priority || 'none';
  card.dataset.assigneeId = task.assignee_id || 0;
  card.dataset.tags = '';
  card.dataset.created = task.created_at || '';
  card.dataset.title = (task.title || '').toLowerCase();

  const head = document.createElement('div');
  head.className = 'kanban-card__head';
  const id = document.createElement('span');
  id.className = 'kanban-card__id';
  id.textContent = 'TASK-' + task.id;
  head.appendChild(id);
  card.appendChild(head);

  const titleEl = document.createElement('div');
  titleEl.className = 'kanban-card__title';
  titleEl.textContent = task.title;
  card.appendChild(titleEl);
  return card;
}

// ─── Sortable drag/drop ───────────────────────────────────────────────────────

export async function initSortable(root, list) {
  const Sortable = await loadSortable();

  async function onDrop(evt) {
    const card = evt.item;
    const newList = evt.to;
    const oldList = evt.from;
    const oldIndex = evt.oldDraggableIndex;
    const manual = sortMode() === 'manual';
    const sameList = newList === oldList;
    // On a sorted board the order inside a column is not the manual one:
    // dropping in the same column changes nothing.
    if (sameList && (!manual || oldIndex === evt.newDraggableIndex)) {
      applySort(root, sortMode());
      return;
    }
    const id = +card.dataset.taskId;
    const body = { column_id: +newList.dataset.columnId };
    const before = { position: card.dataset.position, uncounted: card.dataset.uncounted, from: oldList.dataset.loaded, to: newList.dataset.loaded };
    const next = card.nextElementSibling?.dataset.position;
    if (manual) {
      const prev = card.previousElementSibling?.dataset.position;
      body.position = midpoint(prev ? +prev : null, next ? +next : null);
      card.dataset.position = body.position;
    } else {
      body.end = true;
    }
    const fromCol = oldList.closest('.kanban-col');
    const toCol = newList.closest('.kanban-col');
    if (!sameList) {
      if (!card.dataset.uncounted) shiftLoaded(oldList, -1);
      if (newList.querySelector('[data-load-sentinel]') && (!manual || !next)) {
        card.dataset.uncounted = '1';
      } else {
        delete card.dataset.uncounted;
        shiftLoaded(newList, 1);
      }
      bumpTotals(root, fromCol, toCol);
    }
    // The destination column may have shown "No tasks yet" — drop it now that we have one.
    newList.querySelector('.kanban-empty')?.remove();
    // The source column may now be empty — re-add the placeholder.
    syncEmptyState(oldList);
    renderCounts(root);
    try {
      const moveRes = await api('/api/tasks/' + id + '/move', {
        method: 'POST',
        body: JSON.stringify(body),
      });
      card.dataset.position = moveRes.position;
      updateCardSubStatus(card, moveRes.sub_status || null);
      applySort(root, sortMode());
      UI.toast(t('js.toast.task_moved'), 'success');
    } catch {
      // Rollback: put card back in old column at original index
      card.remove();
      const rest = oldList.querySelectorAll('.kanban-card');
      oldList.insertBefore(card, rest[oldIndex] || oldList.querySelector('[data-load-sentinel]'));
      card.dataset.position = before.position;
      if (before.uncounted) card.dataset.uncounted = before.uncounted;
      else delete card.dataset.uncounted;
      oldList.dataset.loaded = before.from;
      newList.dataset.loaded = before.to;
      bumpTotals(root, toCol, fromCol);
      syncEmptyState(oldList);
      syncEmptyState(newList);
      renderCounts(root);
    }
  }

  Sortable.create(list, {
    group: 'kanban',
    draggable: '.kanban-card', // not the placeholder, not the load sentinel
    animation: 150,
    emptyInsertThreshold: 24,
    ghostClass: 'kanban-ghost',
    dragClass: 'kanban-dragging',
    ...stripDrag(root, onDrop),
  });
}

// ─── Card click (click vs drag threshold 5px) ────────────────────────────────

export function initCardClick(root) {
  let downAt = null;
  root.addEventListener('pointerdown', e => {
    if (e.button !== 0) return; // middle / right must not open the task here
    const card = e.target.closest('.kanban-card');
    if (!card) return;
    downAt = { x: e.clientX, y: e.clientY, card };
  });
  root.addEventListener('pointerup', e => {
    if (!downAt || e.button !== 0) return;
    const dx = Math.abs(e.clientX - downAt.x);
    const dy = Math.abs(e.clientY - downAt.y);
    if (dx < 5 && dy < 5) {
      const url = downAt.card.dataset.taskUrl;
      if (url) location.href = url;
    }
    downAt = null;
  });
  root.addEventListener('auxclick', e => {
    const card = e.target.closest('.kanban-card');
    if (!card || e.button !== 1) return;
    window.open(card.dataset.taskUrl, '_blank', 'noopener');
  });
}

// ─── Quick-add fold (button → form → Esc closes) ─────────────────────────────

export function initQuickAdd(root) {
  root.querySelectorAll('.kanban-col__footer').forEach(footer => {
    const btn = footer.querySelector('[data-quickadd-trigger]');
    const form = footer.querySelector('form');
    if (!btn || !form) return;
    const input = form.querySelector('input[name=title]');

    function closeForm() {
      form.hidden = true;
      btn.hidden = false;
      input.value = '';
    }

    btn.addEventListener('click', () => {
      btn.hidden = true;
      form.hidden = false;
      input.focus();
    });

    input.addEventListener('keydown', e => {
      if (e.key === 'Escape') closeForm();
    });
    // Close form when focus leaves it entirely (next tick so click-on-Submit still fires)
    input.addEventListener('blur', () => {
      setTimeout(() => {
        if (!form.contains(document.activeElement)) closeForm();
      }, 150);
    });

    form.addEventListener('submit', async e => {
      e.preventDefault();
      const title = input.value.trim();
      if (!title || form.dataset.busy) return; // a second Enter must not create a twin
      form.dataset.busy = '1';
      input.readOnly = true; // not `disabled`: blur would close the form
      const projectId = root.dataset.projectId;
      const columnId = form.dataset.columnId;
      try {
        const res = await api('/projects/' + projectId + '/tasks', {
          method: 'POST',
          body: JSON.stringify({ column_id: +columnId, title }),
        });
        const list = footer.closest('.kanban-col').querySelector('.kanban-list');
        list.querySelector('.kanban-empty')?.remove();
        const card = buildCard(res.task);
        const sentinel = list.querySelector('[data-load-sentinel]');
        if (sentinel) {
          card.dataset.uncounted = '1';
          sentinel.before(card);
        } else {
          list.appendChild(card);
          shiftLoaded(list, 1);
        }
        list.dataset.total = String(+list.dataset.total + 1);
        applySort(root, sortMode());
        closeForm();
        renderCounts(root);
        UI.toast(t('js.toast.task_added'), 'success');
      } catch (e) { logSilent(e, 'kanban.quickAdd'); }
      finally {
        delete form.dataset.busy;
        input.readOnly = false;
      }
    });
  });
}
