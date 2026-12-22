// Pipeline board (/crm): drag between and within stages (SortableJS), the
// "Move to…" menu (WCAG 2.5.7), "Show more" paging, New project / Add existing
// modals, phone stage switcher. Cards are rendered by the server; this module
// only moves, inserts (server-escaped HTML via DOMParser) and updates text.
// Card click fires a cancelable `crm:open-project` event (C5's side panel
// listens); without a listener it opens the regular project page. A
// `?project=ID` deep link scrolls to and highlights the card and fires the
// same event with detail.deepLink = true (no navigation).
import { skeleton, whileLoading } from './skeleton.js';
import { api, UI } from './ui.js';
import { t, loadSortable, logSilent, withButtonBusy } from './utils.js';
import { dispatchOpenProject } from './crm-open.js';
import { leave } from './closing.js';
import { initStrips, syncStrips, setTotal, bumpTotals, stripDrag } from './board-strips.js';

const root = document.querySelector('[data-crm-board]');
if (root) init();

function init() {
  const board = root.querySelector('[data-board]');
  const switcher = root.querySelector('[data-switcher]');
  const money = root.dataset.money === '1';
  let menu = null;
  initStrips(board);

  const post = (url, body) => api(url, { method: 'POST', body: JSON.stringify(body || {}) });
  const cols = () => Array.from(board.querySelectorAll('[data-col]'));
  const colOf = id => board.querySelector('[data-col][data-stage-id="' + id + '"]');
  const listOf = col => col.querySelector('[data-list]');
  const cardsOf = list => Array.from(list.querySelectorAll(':scope > [data-card]'));
  const stageName = col => col.querySelector('[data-name]').textContent;
  const hasMore = col => { const b = col.querySelector('[data-more]'); return !!b && !b.hidden; };

  function parseCards(html) {
    const doc = new DOMParser().parseFromString('<ul>' + html + '</ul>', 'text/html');
    return Array.from(doc.querySelectorAll('li[data-card]')).map(li => document.importNode(li, true));
  }

  function refreshEmpty(col) {
    const list = listOf(col);
    list.querySelector('[data-empty]').hidden = cardsOf(list).length > 0;
  }

  // ── counts and sums after a write ───────────────────────────────────────
  const countForms = JSON.parse(root.dataset.countForms || '{}');
  const plural = new Intl.PluralRules(document.documentElement.lang || 'en');
  function countLabel(n) {
    const f = countForms[plural.select(n)] || countForms.other || countForms.many || '';
    return f.replace(':n', String(n));
  }
  function applyColumns(columns) {
    (columns || []).forEach(c => {
      const col = colOf(c.stage_id);
      if (!col) return;
      const n = col.querySelector('[data-count]');
      n.textContent = String(c.total);
      n.setAttribute('aria-label', countLabel(c.total));
      setTotal(col, c.total);
      const sums = col.querySelector('[data-sums]');
      if (sums && c.sums_text) {
        sums.replaceChildren(...c.sums_text.map(line => {
          const s = document.createElement('span');
          s.className = 'crm-col__sum';
          s.textContent = line;
          return s;
        }));
      }
      const opt = switcher && switcher.querySelector('option[value="' + c.stage_id + '"]');
      if (opt) opt.textContent = stageName(col) + ' (' + c.total + ')';
    });
    syncStrips(board);
  }

  // ── move ────────────────────────────────────────────────────────────────
  // Returns true when the server accepted the move.
  async function sendMove(card, stageId, prevId, nextId) {
    const body = { stage_id: stageId };
    if (prevId) body.prev_id = prevId;
    if (nextId) body.next_id = nextId;
    try {
      const res = await post('/crm/api/projects/' + card.dataset.projectId + '/move', body);
      card.dataset.stageId = String(stageId);
      applyColumns(res.columns);
      if (res.changed) UI.toast(t('js.crm_board.moved').replace(':stage', res.stage.name), 'success');
      return true;
    } catch (e) {
      if (e instanceof TypeError) UI.toast(t('js.crm_board.move_failed'), 'error');
      return false;
    }
  }

  function restore(card, fromList, index) {
    const left = card.closest('[data-col]');
    card.remove();
    if (left) refreshEmpty(left);
    const rest = cardsOf(fromList);
    fromList.insertBefore(card, rest[index] || fromList.querySelector(':scope > [data-empty]'));
    refreshEmpty(fromList.closest('[data-col]'));
  }

  async function onDrop(evt) {
    const card = evt.item;
    const toCol = evt.to.closest('[data-col]');
    const fromCol = evt.from.closest('[data-col]');
    if (evt.from === evt.to && evt.oldDraggableIndex === evt.newDraggableIndex) return;
    refreshEmpty(toCol);
    refreshEmpty(fromCol);
    bumpTotals(board, fromCol, toCol);
    const prev = card.previousElementSibling && card.previousElementSibling.matches('[data-card]') ? card.previousElementSibling : null;
    const next = card.nextElementSibling && card.nextElementSibling.matches('[data-card]') ? card.nextElementSibling : null;
    card.classList.add('crm-card--busy');
    const ok = await sendMove(card, Number(toCol.dataset.stageId), prev && prev.dataset.projectId, next && next.dataset.projectId);
    card.classList.remove('crm-card--busy');
    if (!ok) { restore(card, evt.from, evt.oldDraggableIndex); bumpTotals(board, toCol, fromCol); }
  }

  // "Move to…": the card goes to the end of the target stage.
  async function moveTo(card, stageId) {
    const fromList = card.parentElement;
    const index = cardsOf(fromList).indexOf(card);
    const target = colOf(stageId);
    if (!target) return;
    const toList = listOf(target);
    const keep = !hasMore(target);
    const fromCol = fromList.closest('[data-col]');
    if (keep) {
      toList.insertBefore(card, toList.querySelector(':scope > [data-empty]'));
      bumpTotals(board, fromCol, target);
      card.querySelector('[data-move-menu]').focus();
    }
    refreshEmpty(target);
    refreshEmpty(fromCol);
    card.classList.add('crm-card--busy');
    const ok = await sendMove(card, stageId, null, null);
    card.classList.remove('crm-card--busy');
    if (!ok && keep) { restore(card, fromList, index); bumpTotals(board, target, fromCol); }
    if (ok && !keep) { card.remove(); refreshEmpty(fromCol); }
  }

  loadSortable().then(Sortable => {
    board.querySelectorAll('[data-list]').forEach(list => {
      Sortable.create(list, {
        group: 'crm-board',
        draggable: '[data-card]',
        filter: '[data-move-menu]',
        preventOnFilter: false,
        animation: 150,
        delay: 250,
        delayOnTouchOnly: true,
        touchStartThreshold: 6,
        emptyInsertThreshold: 24,
        ghostClass: 'crm-card--ghost',
        dragClass: 'crm-card--drag',
        ...stripDrag(board, onDrop),
      });
    });
  }).catch(e => logSilent(e, 'crm-board.sortable'));

  // ── "Move to…" menu ─────────────────────────────────────────────────────
  function closeMenu(refocus) {
    if (!menu) return;
    const { el, btn } = menu;
    leave(el);
    btn.setAttribute('aria-expanded', 'false');
    document.removeEventListener('keydown', onMenuKey, true);
    document.removeEventListener('pointerdown', onOutside, true);
    menu = null;
    if (refocus) btn.focus();
  }
  function onOutside(e) { if (menu && !menu.el.contains(e.target)) closeMenu(false); }
  function onMenuKey(e) {
    if (!menu) return;
    const items = Array.from(menu.el.querySelectorAll('[role="menuitem"]'));
    const i = items.indexOf(document.activeElement);
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenu(true); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
    else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
    else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
    else if (e.key === 'Tab') closeMenu(false);
  }
  function openMenu(btn) {
    if (menu) { const same = menu.btn === btn; closeMenu(false); if (same) return; }
    const card = btn.closest('[data-card]');
    const el = document.createElement('div');
    el.className = 'crm-menu';
    el.setAttribute('role', 'menu');
    const title = document.createElement('div');
    title.className = 'crm-menu__title';
    title.textContent = t('js.crm_board.menu_title');
    el.appendChild(title);
    cols().forEach(col => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'crm-menu__item';
      b.setAttribute('role', 'menuitem');
      const dot = document.createElement('span');
      dot.className = 'crm-menu__dot';
      dot.dataset.bg = col.querySelector('.crm-col__dot').dataset.bg;
      const label = document.createElement('span');
      label.textContent = stageName(col);
      b.append(dot, label);
      if (col.dataset.stageId === card.dataset.stageId) b.setAttribute('aria-current', 'true');
      b.addEventListener('click', () => {
        closeMenu(true);
        if (col.dataset.stageId !== card.dataset.stageId) moveTo(card, Number(col.dataset.stageId));
      });
      el.appendChild(b);
    });
    document.body.appendChild(el);
    const r = btn.getBoundingClientRect();
    const mw = el.offsetWidth, mh = el.offsetHeight;
    el.style.left = Math.max(8, Math.min(r.right - mw, window.innerWidth - mw - 8)) + 'px';
    el.style.top = (r.bottom + mh + 8 > window.innerHeight ? Math.max(8, r.top - mh - 4) : r.bottom + 4) + 'px';
    btn.setAttribute('aria-expanded', 'true');
    menu = { el, btn };
    document.addEventListener('keydown', onMenuKey, true);
    document.addEventListener('pointerdown', onOutside, true);
    (el.querySelector('[role="menuitem"]:not([aria-current])') || el.querySelector('[role="menuitem"]')).focus();
  }

  // ── open a project: shared dispatch (crm-open.js; C5 replaces the default) ──
  const openProject = dispatchOpenProject;

  board.addEventListener('click', e => {
    const mv = e.target.closest('[data-move-menu]');
    if (mv) { e.preventDefault(); openMenu(mv); return; }
    const add = e.target.closest('[data-add-here]');
    if (add) { newProject(Number(add.closest('[data-col]').dataset.stageId)); return; }
    const more = e.target.closest('[data-more]');
    if (more) { showMore(more); return; }
    const card = e.target.closest('[data-card]');
    if (!card || e.target.closest('button, select, input')) return;
    const link = e.target.closest('a');
    if (link && (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1)) return;
    e.preventDefault();
    if (openProject(card, {})) window.location.href = '/projects/' + card.dataset.projectId;
  });

  // ── side panel sync (C5b): detail.board = {project_id, stage_id, card_html, column}; detail.moved = {project_id, stage_id, columns}
  document.addEventListener('crm:project-updated', e => {
    const b = e.detail && (e.detail.board || e.detail.moved);
    if (!b) return;
    const old = board.querySelector('[data-card][data-project-id="' + b.project_id + '"]');
    const target = colOf(b.stage_id), from = old && old.closest('[data-col]');
    const fresh = b.card_html ? parseCards(b.card_html)[0] : old;
    if (old && target === from) { if (fresh !== old) old.replaceWith(fresh); }
    else {
      if (old) old.remove();
      if (fresh && target && !hasMore(target)) listOf(target).insertBefore(fresh, listOf(target).querySelector(':scope > [data-empty]'));
      if (from) refreshEmpty(from);
      if (target) refreshEmpty(target);
    }
    if (fresh) fresh.dataset.stageId = String(b.stage_id);
    applyColumns(e.detail.moved ? b.columns : [b.column]);
  });

  // ── show more ───────────────────────────────────────────────────────────
  async function showMore(btn) {
    const col = btn.closest('[data-col]');
    await withButtonBusy(btn, async () => {
      const res = await whileLoading(api('/crm/api/stages/' + col.dataset.stageId + '/cards?offset=' + encodeURIComponent(btn.dataset.offset)), skeleton('card', 2), n => listOf(col).append(n));
      const list = listOf(col);
      const anchor = list.querySelector(':scope > [data-empty]');
      parseCards(res.html).forEach(c => list.insertBefore(c, anchor));
      btn.dataset.offset = String(res.next_offset);
      btn.hidden = !res.has_more;
      refreshEmpty(col);
    }).catch(() => {});
  }

  // ── phone stage switcher ────────────────────────────────────────────────
  function showStage(id) {
    cols().forEach(c => c.classList.toggle('is-active', c.dataset.stageId === String(id)));
  }
  if (switcher) switcher.addEventListener('change', () => showStage(switcher.value));

  // ── modals ──────────────────────────────────────────────────────────────
  const tpl = name => root.querySelector('[data-tpl="' + name + '"]').content.firstElementChild.cloneNode(true);

  function insertEntered(res) {
    const col = colOf(res.stage_id);
    if (col && !hasMore(col)) {
      const list = listOf(col);
      parseCards(res.html).forEach(c => list.insertBefore(c, list.querySelector(':scope > [data-empty]')));
      refreshEmpty(col);
    }
    applyColumns(res.columns);
  }

  function newProject(stageId) {
    const form = tpl('new-project');
    const clientSel = form.querySelector('[data-client-select]');
    const newRow = form.querySelector('[data-client-new]');
    const newName = form.querySelector('[data-client-new-name]');
    if (stageId) form.querySelector('[data-stage-select]').value = String(stageId);
    clientSel.addEventListener('change', () => {
      newRow.hidden = clientSel.value !== '__new__';
      if (!newRow.hidden) newName.focus();
    });
    form.querySelector('[data-client-create]').addEventListener('click', async e => {
      const name = newName.value.trim();
      if (!name) { newName.focus(); UI.toast(t('js.crm_board.name_required'), 'error'); return; }
      await withButtonBusy(e.currentTarget, async () => {
        const res = await post('/crm/api/clients', { name });
        const opt = document.createElement('option');
        opt.value = String(res.id);
        opt.textContent = res.name;
        clientSel.insertBefore(opt, clientSel.querySelector('option[value="__new__"]'));
        clientSel.value = opt.value;
        newRow.hidden = true;
        newName.value = '';
        UI.toast(t('js.crm_board.client_created'), 'success');
      }).catch(() => {});
    });
    let submitBtn = null;
    async function submit(close) {
      const f = form.elements;
      if (!f.name.value.trim()) { f.name.focus(); UI.toast(t('js.crm_board.name_required'), 'error'); return; }
      if (clientSel.value === '__new__') { newName.focus(); UI.toast(t('js.crm_board.client_pending'), 'error'); return; }
      const body = {
        name: f.name.value.trim(), client_id: clientSel.value, type_id: f.type_id.value,
        owner_id: f.owner_id.value, stage_id: f.stage_id.value,
      };
      if (money) { body.amount = f.amount.value.trim(); body.currency = f.currency.value; }
      await withButtonBusy(submitBtn, async () => {
        const res = await post('/crm/api/board/projects', body);
        insertEntered(res);
        UI.toast(t('js.crm_board.created'), 'success');
        close();
      }).catch(() => {});
    }
    const m = UI.modal({
      title: t('js.crm_board.new_title'), body: form,
      actions: [
        { label: t('js.crm_board.cancel'), variant: 'btn--ghost', onClick: close => close() },
        { label: t('js.crm_board.create'), variant: 'btn--primary', onClick: close => submit(close) },
      ],
    });
    submitBtn = m.node.querySelector('.modal-actions .btn--primary');
    form.addEventListener('submit', e => { e.preventDefault(); submit(m.close); });
    setTimeout(() => form.elements.name.focus(), 0);
  }

  function addExisting() {
    const form = tpl('existing');
    const list = form.querySelector('[data-candidates]');
    const empty = form.querySelector('[data-candidates-empty]');
    const search = form.querySelector('[data-candidate-search]');
    let timer = null, seq = 0;
    async function load() {
      const my = ++seq;
      const res = await whileLoading(api('/crm/api/board/candidates?q=' + encodeURIComponent(search.value.trim())), skeleton('row', 3), n => { empty.hidden = true; list.replaceChildren(n); }).catch(() => null);
      if (!res || my !== seq) return;
      list.replaceChildren(...res.projects.map(p => {
        const label = document.createElement('label');
        label.className = 'crm-pick__item';
        const input = document.createElement('input');
        input.type = 'radio';
        input.name = 'project';
        input.value = String(p.id);
        const span = document.createElement('span');
        span.textContent = p.name;
        label.append(input, span);
        return label;
      }));
      empty.hidden = res.projects.length > 0;
    }
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
    let addBtn = null;
    async function submit(close) {
      const picked = form.querySelector('input[name="project"]:checked');
      if (!picked) { UI.toast(t('js.crm_board.pick_required'), 'error'); return; }
      await withButtonBusy(addBtn, async () => {
        const res = await post('/crm/api/projects/' + picked.value + '/enroll', { stage_id: form.elements.stage_id.value });
        insertEntered(res);
        UI.toast(t('js.crm_board.added'), 'success');
        close();
      }).catch(() => {});
    }
    const m = UI.modal({
      title: t('js.crm_board.existing_title'), body: form,
      actions: [
        { label: t('js.crm_board.cancel'), variant: 'btn--ghost', onClick: close => close() },
        { label: t('js.crm_board.add'), variant: 'btn--primary', onClick: close => submit(close) },
      ],
    });
    addBtn = m.node.querySelector('.modal-actions .btn--primary');
    form.addEventListener('submit', e => { e.preventDefault(); submit(m.close); });
    load();
    setTimeout(() => search.focus(), 0);
  }

  root.querySelector('[data-new-project]').addEventListener('click', () => newProject(0));
  root.querySelector('[data-add-existing]').addEventListener('click', addExisting);
  if (new URLSearchParams(location.search).get('new') === '1') newProject(0); // from the list view

  // ── ?project=ID deep link ───────────────────────────────────────────────
  const focusId = Number(root.dataset.focus || 0);
  if (focusId) {
    const card = board.querySelector('[data-card][data-project-id="' + focusId + '"]');
    if (card) {
      const col = card.closest('[data-col]');
      showStage(col.dataset.stageId);
      if (switcher) switcher.value = col.dataset.stageId;
      card.classList.add('is-focused');
      card.scrollIntoView({ block: 'center', inline: 'center' });
      openProject(card, { deepLink: true });
    }
  }
}
