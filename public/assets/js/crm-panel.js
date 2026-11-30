// Pipeline project side panel (C5b). Opens on the cancelable `crm:open-project`
// event from crm-board.js: GET /crm/api/projects/{id}/panel returns the one
// trusted server-escaped partial, inserted via DOMParser (no string concat of
// user text). >=1024 side panel, <1024 full-screen sheet with a focus trap.
// Saving, payments, reminders, stage move and board sync: crm-panel-actions.js.
import { t } from './utils.js';
import { bindPanel, initPanel } from './crm-panel-actions.js';

const wide = window.matchMedia('(min-width: 1024px)');
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';
let host = null;
let current = null; // {id, card}
let lastTab = 'overview'; // this session only, no storage
let seq = 0;

const isOpen = () => !!host && !host.hidden;

function setUrl(id) {
  const u = new URL(window.location.href);
  if (id) u.searchParams.set('project', String(id)); else u.searchParams.delete('project');
  window.history.replaceState(window.history.state, '', u);
}

function layout() {
  const bar = document.querySelector('.topbar');
  host.style.setProperty('--crm-panel-top', wide.matches ? Math.max(0, Math.round(bar ? bar.getBoundingClientRect().bottom : 0)) + 'px' : '0px');
  host.setAttribute('aria-modal', wide.matches ? 'false' : 'true');
}

function ensureHost() {
  if (host) return host;
  host = document.createElement('aside');
  host.className = 'crm-panel-host';
  host.setAttribute('role', 'dialog');
  host.hidden = true;
  document.body.appendChild(host);
  host.addEventListener('click', e => {
    if (e.target.closest('[data-panel-close]')) close();
    else if (e.target.closest('[data-panel-retry]')) load();
  });
  host.addEventListener('click', onTabClick);
  host.addEventListener('keydown', onTabKey);
  bindPanel(host);
  wide.addEventListener('change', () => { if (isOpen()) layout(); });
  window.addEventListener('resize', () => { if (isOpen()) layout(); });
  document.addEventListener('keydown', onDocKey);
  return host;
}

function stateNode(kind, message) {
  const box = document.createElement('div');
  box.className = 'crm-panel-state';
  box.setAttribute('role', kind === 'error' ? 'alert' : 'status');
  const row = document.createElement('div');
  row.className = 'crm-panel-state__row';
  if (kind === 'loading') {
    const sp = document.createElement('span');
    sp.className = 'crm-panel-state__spinner';
    sp.setAttribute('aria-hidden', 'true');
    row.appendChild(sp);
  }
  const text = document.createElement('span');
  text.textContent = message;
  row.appendChild(text);
  box.appendChild(row);
  const actions = document.createElement('div');
  actions.className = 'crm-panel-state__row';
  const mk = (attr, label, variant) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn ' + variant;
    b.setAttribute(attr, '');
    b.textContent = label;
    return b;
  };
  if (kind === 'error') actions.appendChild(mk('data-panel-retry', t('js.crm_panel.retry'), 'btn--secondary'));
  actions.appendChild(mk('data-panel-close', t('js.crm_panel.close'), 'btn--ghost'));
  box.appendChild(actions);
  return box;
}

function showState(kind, message) {
  host.replaceChildren(stateNode(kind, message));
  host.setAttribute('aria-label', message);
}

async function load() {
  const my = ++seq;
  const id = current.id;
  showState('loading', t('js.crm_panel.loading'));
  let html = null, err = t('js.crm_panel.load_failed');
  try {
    const res = await fetch('/crm/api/projects/' + id + '/panel', { headers: { Accept: 'application/json' } });
    const data = await res.json().catch(() => null);
    if (res.ok && data && data.html) html = data.html;
    else if (data && data.error) err = data.error;
  } catch (e) { /* network: generic message */ }
  if (my !== seq || !isOpen()) return;
  if (html === null) { showState('error', err); host.querySelector('[data-panel-retry]').focus(); return; }
  insert(html);
}

function insert(html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  doc.querySelectorAll('script').forEach(s => s.remove());
  const root = doc.querySelector('[data-crm-panel]');
  if (!root) { showState('error', t('js.crm_panel.load_failed')); return; }
  host.replaceChildren(document.importNode(root, true));
  host.scrollTop = 0;
  initPanel(host);
  showTab(lastTab);
  const title = host.querySelector('[data-panel-title]');
  host.setAttribute('aria-label', title ? title.textContent : '');
  if (title) title.focus({ preventScroll: true, focusVisible: false });
}

// ── tabs ──────────────────────────────────────────────────────────────────
const tabsOf = () => Array.from(host.querySelectorAll('[data-panel-tab]'));

function showTab(key) {
  const tabs = tabsOf();
  if (!tabs.some(b => b.dataset.panelTab === key)) key = 'overview';
  tabs.forEach(b => {
    const on = b.dataset.panelTab === key;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
    b.tabIndex = on ? 0 : -1;
  });
  host.querySelectorAll('[data-panel-pane]').forEach(p => { p.hidden = p.dataset.panelPane !== key; });
  lastTab = key;
}

function onTabClick(e) {
  const b = e.target.closest('[data-panel-tab]');
  if (b) showTab(b.dataset.panelTab);
}

function onTabKey(e) {
  const cur = e.target.closest('[data-panel-tab]');
  if (!cur) return;
  const tabs = tabsOf();
  const i = tabs.indexOf(cur);
  let n = -1;
  if (e.key === 'ArrowRight') n = (i + 1) % tabs.length;
  else if (e.key === 'ArrowLeft') n = (i - 1 + tabs.length) % tabs.length;
  else if (e.key === 'Home') n = 0;
  else if (e.key === 'End') n = tabs.length - 1;
  if (n < 0) return;
  e.preventDefault();
  showTab(tabs[n].dataset.panelTab);
  tabs[n].focus();
}

// ── keyboard: Esc closes, the sheet (<1024) traps Tab ─────────────────────
function onDocKey(e) {
  if (!isOpen()) return;
  if (document.querySelector('.modal-backdrop, .crm-menu')) return; // a modal or menu owns the key
  if (e.key === 'Escape' && !e.defaultPrevented) { e.preventDefault(); close(); return; }
  if (e.key !== 'Tab' || wide.matches) return;
  const items = Array.from(host.querySelectorAll(FOCUSABLE)).filter(el => el.offsetParent !== null);
  if (!items.length) return;
  const first = items[0], last = items[items.length - 1];
  if (!host.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
  else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
}

// ── open / close ──────────────────────────────────────────────────────────
function open(id, card) {
  ensureHost();
  if (isOpen() && current && current.id === id) { const t0 = host.querySelector('[data-panel-title]'); if (t0) t0.focus(); return; }
  const keep = isOpen() && current ? current.card : null; // switching between cards keeps the first return target
  current = { id, card: keep || card || null };
  host.hidden = false;
  document.documentElement.classList.add('crm-panel-open');
  layout();
  setUrl(id);
  load();
}

function close() {
  if (!isOpen()) return;
  const id = current && current.id;
  seq++;
  host.hidden = true;
  host.replaceChildren();
  document.documentElement.classList.remove('crm-panel-open');
  setUrl(null);
  const card = id && document.querySelector('[data-card][data-project-id="' + id + '"]');
  const target = card ? (card.querySelector('[data-open]') || card) : (current && current.card);
  current = null;
  if (target && target.isConnected && typeof target.focus === 'function') target.focus();
}

document.addEventListener('crm:open-project', e => {
  const id = Number(e.detail && e.detail.projectId);
  if (!id) return;
  e.preventDefault();
  open(id, e.detail.card);
});

// Deep link to a project whose card is not on the board (beyond the first page of its column):
// if ?project=ID is present and the board's own init did not open it, open it here.
requestAnimationFrame(() => {
  const id = Number(new URL(location.href).searchParams.get('project'));
  if (id && !isOpen()) open(id);
});
