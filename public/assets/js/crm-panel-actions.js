// Side panel behaviour (C5b): one blur-save model for every [data-panel-input],
// stage move, payment / reminder forms and row actions, attachments init and
// board sync via the `crm:project-updated` event (handled in crm-board.js).
// Server partials are the only HTML inserted (DOMParser); user text never is.
import { trackSave } from './panel-foot.js';
import { UI } from './ui.js';
import { t, withButtonBusy } from './utils.js';
import { initAttachments } from './attachments.js';
import { askReceivedDate } from './crm-payment-receipt.js';

const rootOf = host => host.querySelector('[data-crm-panel]');
const idOf = host => { const r = rootOf(host); return r ? Number(r.dataset.projectId) : 0; };
const flashTimers = new WeakMap();

// api() toasts every error, but a 422 must show inline next to its field, so the
// panel calls fetch itself with the same CSRF header and decides how to report.
async function call(url, body) {
  const headers = { Accept: 'application/json', 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]')?.content || '' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  let res;
  try { res = await fetch(url, { method: 'POST', headers, body: body === undefined ? undefined : JSON.stringify(body) }); }
  catch (e) { return { ok: false, status: 0, data: null }; }
  const data = await res.json().catch(() => null);
  return { ok: res.ok, status: res.status, data };
}

function fail(r) {
  UI.toast((r.data && r.data.error) || t(r.status === 403 ? 'js.crm_panel.forbidden' : 'js.crm_panel.save_failed'), 'error');
}

function parseRoot(html, selector) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  const el = doc.querySelector(selector);
  return el ? document.importNode(el, true) : null;
}

function setError(wrap, msg) {
  const slot = wrap.querySelector('[data-panel-error]');
  if (!slot) return;
  slot.textContent = msg || '';
  slot.hidden = !msg;
  wrap.classList.toggle('has-error', !!msg);
}

function flashSaved(wrap) {
  clearTimeout(flashTimers.get(wrap));
  let s = wrap.querySelector('.crm-panel__saved');
  if (!s) {
    s = document.createElement('span');
    s.className = 'crm-panel__saved';
    s.setAttribute('role', 'status');
    wrap.appendChild(s);
  }
  s.textContent = t('js.crm_panel.saved');
  flashTimers.set(wrap, setTimeout(() => s.remove(), 2000));
}

function boardSync(detail) {
  document.dispatchEvent(new CustomEvent('crm:project-updated', { detail }));
}

// Refetch the panel and swap one section/pane (totals after an amount change, history after a move).
async function refreshPart(host, selector) {
  try {
    const res = await fetch('/crm/api/projects/' + idOf(host) + '/panel', { headers: { Accept: 'application/json' } });
    const data = await res.json();
    const fresh = parseRoot(data.html, selector);
    const old = host.querySelector(selector);
    if (fresh && old) old.replaceChildren(...fresh.childNodes);
  } catch (e) { /* stale totals are corrected on the next open */ }
}

// ── blur-save ───────────────────────────────────────────────────────────────
const remember = input => { input.dataset.saved = input.value; };

async function saveField(host, input) {
  const wrap = input.closest('[data-panel-field]');
  if (!wrap) return true;
  setError(wrap, '');
  if (input.value === input.dataset.saved) return true;
  const field = wrap.dataset.panelField;
  const id = idOf(host);
  input.setAttribute('aria-busy', 'true');
  const r = await call('/crm/api/projects/' + id + '/field', { field, value: input.value });
  input.removeAttribute('aria-busy');
  if (!r.ok) {
    // A click beside the panel saves and closes at once (it may still be sliding out): then only a toast can tell.
    if (r.status === 422 && r.data && wrap.isConnected && !host.hidden) setError(wrap, r.data.error);
    else fail(r);
    return false; // the typed value stays
  }
  remember(input);
  flashSaved(wrap);
  if (field === 'client_id') { applyClient(host, r.data); syncClientLink(host, input.value); }
  if (/^url_/.test(field)) syncLink(wrap, input.value);
  if (field === 'amount' || field === 'currency') refreshPart(host, '[data-panel-section="payments"]');
  if (r.data.board) boardSync({ board: r.data.board });
  return true;
}

function applyClient(host, data) {
  const sel = host.querySelector('[name="contact_id"][data-panel-input]');
  if (!sel) return;
  const none = sel.options[0];
  const opts = (data.contacts || []).map(c => {
    const o = document.createElement('option');
    o.value = String(c.id);
    o.textContent = c.name;
    return o;
  });
  sel.replaceChildren(none, ...opts);
  const reset = data.reset || {};
  sel.value = reset.contact_id ? String(reset.contact_id) : '';
  remember(sel);
}

function syncClientLink(host, value) {
  const a = host.querySelector('[data-open-client]');
  if (!a) return;
  a.hidden = !value;
  a.href = '/crm/clients/' + value;
  a.dataset.openClient = value;
}

function syncLink(wrap, value) {
  let a = wrap.querySelector('[data-panel-link]');
  if (!value) { if (a) a.remove(); return; }
  if (!a) {
    a = document.createElement('a');
    a.className = 'crm-panel__open-link';
    a.target = '_blank';
    a.rel = 'noopener';
    a.dataset.panelLink = '';
    a.textContent = t('js.crm_panel.open_link');
    wrap.insertBefore(a, wrap.querySelector('[data-panel-error]'));
  }
  a.href = value;
}

async function moveStage(host, select) {
  const wrap = select.closest('[data-panel-field]');
  const stageId = Number(select.value);
  if (select.value === select.dataset.saved) return true;
  setError(wrap, '');
  const id = idOf(host);
  const r = await call('/crm/api/projects/' + id + '/move', { stage_id: stageId });
  if (!r.ok) {
    select.value = select.dataset.saved;
    if (r.status === 422 && r.data) setError(wrap, r.data.error); else fail(r);
    return false;
  }
  remember(select);
  flashSaved(wrap);
  const st = r.data.stage;
  const badge = host.querySelector('[data-panel-stage-badge]');
  if (badge && st) {
    badge.querySelector('[data-panel-stage-name]').textContent = st.name;
    const dot = badge.querySelector('.crm-col__dot');
    dot.dataset.bg = st.color;
    dot.style.setProperty('--bg', st.color);
  }
  rootOf(host).dataset.stageId = String(stageId);
  boardSync({ moved: { project_id: id, stage_id: stageId, columns: r.data.columns } });
  refreshPart(host, '[data-panel-pane="history"]');
  return true;
}

// ── payment / reminder sections ─────────────────────────────────────────────
function replaceSection(host, form, html) {
  const sec = form.closest('[data-panel-section]');
  const fresh = parseRoot(html, '[data-panel-payments], [data-panel-reminders]');
  if (!sec || !fresh) return null;
  sec.replaceChildren(fresh);
  return sec;
}

async function submitForm(host, form) {
  const kind = form.dataset.panelForm;
  const path = kind === 'payment-add' ? '/payments' : '/reminders';
  const body = Object.fromEntries(new FormData(form).entries());
  const btn = form.querySelector('[type=submit]');
  setError(form, '');
  await withButtonBusy(btn, async () => {
    const r = await call('/crm/api/projects/' + idOf(host) + path, body);
    if (!r.ok) {
      if (r.status === 422 && r.data) setError(form, r.data.error); else fail(r);
      return;
    }
    const sec = replaceSection(host, form, r.data.html);
    if (r.data.board) boardSync({ board: r.data.board });
    const add = sec && sec.querySelector('.crm-panel__add > summary'); // the form is folded again
    if (add) add.focus();
  });
}

async function rowAction(host, btn) {
  const action = btn.dataset.action;
  const row = btn.closest('[data-payment-id], [data-reminder-id]');
  if (!row) return;
  let url, body;
  if (row.dataset.paymentId) {
    const base = '/crm/api/payments/' + row.dataset.paymentId;
    if (action === 'pay') {
      const date = await askReceivedDate(row);
      if (!date) return;
      url = base + '/paid'; body = { paid_date: date };
    }
    else if (action === 'unpay') { url = base + '/paid'; body = { paid_date: null }; }
    else if (action === 'delete-payment') { url = base + '/delete'; }
  } else {
    const base = '/crm/api/reminders/' + row.dataset.reminderId;
    if (action === 'reminder-done') { url = base + '/done'; body = { done: true }; }
    else if (action === 'reminder-undo') { url = base + '/done'; body = { done: false }; }
    else if (action === 'reminder-delete') { url = base + '/delete'; }
  }
  if (!url) return;
  if (/delete/.test(action)) {
    const msg = btn.dataset.confirm;
    if (!await UI.confirm(msg, { danger: true, confirmLabel: t('js.crm_panel.delete') })) return;
  }
  const sec = btn.closest('[data-panel-section]');
  await withButtonBusy(btn, async () => {
    const r = await call(url, body);
    if (!r.ok) { fail(r); return; }
    const fresh = parseRoot(r.data.html, '[data-panel-payments], [data-panel-reminders]');
    if (!fresh) return;
    sec.replaceChildren(fresh);
    if (r.data.board) boardSync({ board: r.data.board });
    const h = fresh.querySelector('.crm-panel__h');
    if (h) { h.tabIndex = -1; h.focus(); }
  });
}

// ── wiring ──────────────────────────────────────────────────────────────────
export function initPanel(host) {
  host.querySelectorAll('[data-panel-input]').forEach(remember);
  host.querySelectorAll('.attachments-section').forEach(initAttachments);
}

export function bindPanel(host) {
  host.addEventListener('change', e => {
    const input = e.target.closest('[data-panel-input]');
    if (!input) return;
    trackSave(host, input, input.dataset.action === 'move' ? moveStage(host, input) : saveField(host, input));
  });
  host.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.matches('input[data-panel-input]')) { e.preventDefault(); e.target.blur(); }
  });
  host.addEventListener('submit', e => {
    const form = e.target.closest('[data-panel-form]');
    if (form) { e.preventDefault(); submitForm(host, form); }
  });
  host.addEventListener('click', e => {
    const btn = e.target.closest('button[data-action]');
    if (btn && btn.closest('[data-panel-section]')) rowAction(host, btn);
  });
}
