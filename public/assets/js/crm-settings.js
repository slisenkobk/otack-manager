// Settings → Pipeline tab: stages and project types. Inline edit (save on
// blur / Enter, Esc cancels), reorder by drag (SortableJS) or Up/Down buttons,
// add row, delete (stages with projects ask where to move them).
import { api, UI } from './ui.js';
import { t, loadSortable, logSilent } from './utils.js';

const root = document.querySelector('[data-crm-settings]');

function post(url, body) {
  return api(url, { method: 'POST', body: JSON.stringify(body || {}) });
}

function rows(list) { return Array.from(list.querySelectorAll(':scope > [data-row]')); }
function ids(list) { return rows(list).map(r => Number(r.dataset.id)); }

function setSwatch(row, color) {
  const sw = row.querySelector('.crm-row__swatch');
  if (!sw) return;
  sw.dataset.bg = color;
  sw.style.setProperty('--bg', color);
}

function setCount(row, n) {
  const el = row.querySelector('[data-count]');
  if (!el) return;
  row.querySelector('[data-count-n]').textContent = String(n);
  el.setAttribute('aria-label', root.dataset.countLabel.replace(':n', String(n)));
}

function rowCount(row) { return Number(row.querySelector('[data-count-n]')?.textContent || 0); }

function fill(row, item, kind) {
  row.dataset.id = String(item.id);
  const name = row.querySelector('[data-name]');
  name.value = item.name;
  name.dataset.original = item.name;
  if (kind === 'stages') {
    const color = row.querySelector('[data-color]');
    color.value = item.color;
    row.dataset.colorPrev = item.color;
    setSwatch(row, item.color);
    const phase = row.querySelector('[data-phase]');
    phase.value = item.phase;
    row.dataset.phasePrev = item.phase;
    setCount(row, item.project_count || 0);
  }
}

function initSection(section) {
  const kind = section.dataset.section;
  const list = section.querySelector('[data-list]');
  const empty = section.querySelector('[data-empty]');
  const form = section.querySelector('[data-add]');
  const addInput = form.querySelector('input[name="name"]');
  const endpoint = list.dataset.endpoint;
  const tpl = root.querySelector('[data-tpl="' + kind + '"]');

  rows(list).forEach(r => {
    r.dataset.colorPrev = r.querySelector('[data-color]')?.value || '';
    r.dataset.phasePrev = r.querySelector('[data-phase]')?.value || '';
  });

  function refresh() {
    const rs = rows(list);
    rs.forEach((r, i) => {
      r.querySelector('[data-move="-1"]').setAttribute('aria-disabled', i === 0 ? 'true' : 'false');
      r.querySelector('[data-move="1"]').setAttribute('aria-disabled', i === rs.length - 1 ? 'true' : 'false');
    });
    list.hidden = rs.length === 0;
    empty.hidden = rs.length !== 0;
  }

  async function saveOrder(prev) {
    try {
      await post(endpoint + '/reorder', { ids: ids(list) });
    } catch {
      prev.forEach(id => list.appendChild(list.querySelector('[data-row][data-id="' + id + '"]')));
    }
    refresh();
  }

  loadSortable().then(Sortable => {
    let before = [];
    Sortable.create(list, {
      handle: '[data-handle]',
      draggable: '[data-row]',
      animation: 150,
      ghostClass: 'crm-row--ghost',
      onStart: () => { before = ids(list); },
      onEnd: () => {
        if (before.join() !== ids(list).join()) saveOrder(before); else refresh();
      },
    });
  }).catch(e => logSilent(e, 'crm-settings.sortable'));

  list.addEventListener('click', async e => {
    const row = e.target.closest('[data-row]');
    if (!row) return;
    const mv = e.target.closest('[data-move]');
    if (mv) {
      if (mv.getAttribute('aria-disabled') === 'true') return;
      const before = ids(list);
      const dir = Number(mv.dataset.move);
      const sib = dir < 0 ? row.previousElementSibling : row.nextElementSibling;
      if (!sib) return;
      if (dir < 0) list.insertBefore(row, sib); else list.insertBefore(sib, row);
      refresh();
      mv.focus();
      saveOrder(before);
      return;
    }
    if (e.target.closest('[data-delete]')) removeRow(row);
  });

  async function removeRow(row) {
    const name = row.querySelector('[data-name]').dataset.original;
    const id = row.dataset.id;
    let moveTo = null;
    if (kind === 'stages' && rowCount(row) > 0) {
      const others = rows(list).filter(r => r !== row);
      if (others.length) {
        moveTo = await askMoveTarget(name, rowCount(row), others);
        if (moveTo === null) return;
      }
    } else {
      const msg = t(kind === 'stages' ? 'js.crm_settings.confirm_delete_stage' : 'js.crm_settings.confirm_delete_type').replace(':name', name);
      if (!await UI.confirm(msg, { danger: true, confirmLabel: t('js.crm_settings.delete') })) return;
    }
    try {
      const res = await post(endpoint + '/' + id + '/delete', moveTo ? { move_to: moveTo } : {});
      if (moveTo && res.moved) {
        const target = list.querySelector('[data-row][data-id="' + moveTo + '"]');
        if (target) setCount(target, rowCount(target) + res.moved);
      }
      row.remove();
      refresh();
      UI.toast(t(kind === 'stages' ? 'js.crm_settings.stage_deleted' : 'js.crm_settings.type_deleted'), 'success');
    } catch { /* api() already toasted the reason */ }
  }

  // Stage that still has projects: in-page modal with a "Move projects to…" select.
  function askMoveTarget(name, count, others) {
    return new Promise(resolve => {
      const body = document.createElement('div');
      const p = document.createElement('p');
      p.textContent = t('js.crm_settings.move_body').replace(':name', name).replace(':n', String(count));
      const label = document.createElement('label');
      label.className = 'crm-move__label';
      label.textContent = t('js.crm_settings.move_label');
      const sel = document.createElement('select');
      sel.className = 'input';
      others.forEach(r => {
        const o = document.createElement('option');
        o.value = r.dataset.id;
        o.textContent = r.querySelector('[data-name]').dataset.original;
        sel.appendChild(o);
      });
      label.appendChild(sel);
      body.append(p, label);
      let done = false;
      const finish = v => { if (!done) { done = true; resolve(v); } };
      const m = UI.modal({
        title: t('js.crm_settings.move_title'), body,
        actions: [
          { label: t('js.crm_settings.cancel'), variant: 'btn--ghost', onClick: close => { close(); finish(null); } },
          { label: t('js.crm_settings.move_confirm'), variant: 'btn--danger', onClick: close => { const v = Number(sel.value); close(); finish(v); } },
        ],
      });
      // Esc / backdrop / X close the modal without calling an action.
      new MutationObserver((_, obs) => { if (!m.node.isConnected) { obs.disconnect(); finish(null); } })
        .observe(document.getElementById('modal-root'), { childList: true });
    });
  }

  // Inline name edit: Enter / blur saves, Esc cancels.
  list.addEventListener('keydown', e => {
    const input = e.target.closest('[data-name]');
    if (!input) return;
    if (e.key === 'Enter') { e.preventDefault(); input.blur(); }
    if (e.key === 'Escape') { input.value = input.dataset.original; input.blur(); }
  });
  list.addEventListener('focusout', async e => {
    const input = e.target.closest('[data-name]');
    if (!input) return;
    const row = input.closest('[data-row]');
    const val = input.value.trim();
    if (val === '' || val === input.dataset.original) { input.value = input.dataset.original; return; }
    try {
      const res = await post(endpoint + '/' + row.dataset.id, { name: val });
      const saved = (res.stage || res.type).name;
      input.value = saved;
      input.dataset.original = saved;
      UI.toast(t(kind === 'stages' ? 'js.crm_settings.stage_saved' : 'js.crm_settings.type_saved'), 'success');
    } catch { input.value = input.dataset.original; }
  });

  list.addEventListener('input', e => {
    const c = e.target.closest('[data-color]');
    if (c) setSwatch(c.closest('[data-row]'), c.value);
  });
  list.addEventListener('change', async e => {
    const row = e.target.closest('[data-row]');
    if (!row) return;
    const c = e.target.closest('[data-color]');
    const ph = e.target.closest('[data-phase]');
    if (!c && !ph) return;
    try {
      await post(endpoint + '/' + row.dataset.id, c ? { color: c.value } : { phase: ph.value });
      if (c) row.dataset.colorPrev = c.value; else row.dataset.phasePrev = ph.value;
      UI.toast(t('js.crm_settings.stage_saved'), 'success');
    } catch {
      if (c) { c.value = row.dataset.colorPrev; setSwatch(row, c.value); } else { ph.value = row.dataset.phasePrev; }
    }
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();
    const name = addInput.value.trim();
    if (!name) { addInput.focus(); return; }
    const body = { name };
    if (kind === 'stages') body.phase = form.querySelector('[name="phase"]').value;
    try {
      const res = await post(endpoint, body);
      const row = tpl.content.firstElementChild.cloneNode(true);
      fill(row, res.stage || res.type, kind);
      list.appendChild(row);
      addInput.value = '';
      refresh();
      UI.toast(t(kind === 'stages' ? 'js.crm_settings.stage_added' : 'js.crm_settings.type_added'), 'success');
      addInput.focus();
    } catch { /* api() already toasted */ }
  });

  empty.querySelector('[data-focus-add]').addEventListener('click', () => addInput.focus());
  refresh();
}

if (root) root.querySelectorAll('[data-section]').forEach(initSection);
