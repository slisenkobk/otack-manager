// board-strips.js — empty columns shrink to a narrow strip (/crm and the project
// kanban). The server renders the initial `.is-strip`; this module keeps it in
// step. A column is [data-strip-col]; its full card count is `data-total` on the
// column or inside it (never the number of loaded or visible cards). Widths and
// the "no strips up to 768px" rule live in board-strips.css.

const colsOf = board => Array.from(board.querySelectorAll('[data-strip-col]'));
const holderOf = col => col.hasAttribute('data-total') ? col : col.querySelector('[data-total]');

export const totalOf = col => Number(holderOf(col).dataset.total || 0);
export function setTotal(col, n) { holderOf(col).dataset.total = String(Math.max(0, n)); }

export function syncStrips(board) {
  const cols = colsOf(board);
  const any = cols.some(col => totalOf(col) > 0); // all empty → nothing collapses
  cols.forEach(col => {
    const total = totalOf(col);
    if (total > 0) delete col.dataset.stripOpen;
    const collapsible = any && total === 0;
    const strip = collapsible && !col.dataset.stripOpen;
    col.classList.toggle('is-strip', strip);
    const fold = col.querySelector('[data-fold]');
    if (fold) fold.hidden = !collapsible || strip;
    const count = col.querySelector('[data-strip-count]');
    if (count) count.textContent = String(total);
  });
}

/** One card goes from `from` to `to` (also used to roll that back). */
export function bumpTotals(board, from, to) {
  if (from === to) return;
  setTotal(from, totalOf(from) - 1);
  setTotal(to, totalOf(to) + 1);
  syncStrips(board);
}

export function initStrips(board) {
  board.addEventListener('click', e => {
    const strip = e.target.closest('[data-strip]');
    const fold = e.target.closest('[data-fold]');
    if (!strip && !fold) return;
    const col = (strip || fold).closest('[data-strip-col]');
    if (strip) col.dataset.stripOpen = '1';
    else delete col.dataset.stripOpen;
    syncStrips(board);
    col.querySelector(strip ? '[data-fold]' : '[data-strip]')?.focus();
  });
}

/** SortableJS hooks for a card list: strips accept drops and light up on hover. */
export function stripDrag(board, onEnd) {
  const clear = () => board.querySelectorAll('.is-over').forEach(c => c.classList.remove('is-over'));
  return {
    onStart: () => board.classList.add('is-card-drag'),
    onMove: evt => { clear(); evt.to.closest('.is-strip')?.classList.add('is-over'); },
    onEnd: evt => { board.classList.remove('is-card-drag'); clear(); return onEnd(evt); },
  };
}
