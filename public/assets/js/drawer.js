// Side drawer shell shared by the pipeline project panel and the client card.
// GET url(id) returns {html}: one trusted server-escaped partial, inserted via
// DOMParser (no string concat of user text). A modal layer over a dimmed page
// (full-screen sheet below 1024) with a focus trap; Esc, the cross and a click
// on the dimmed page close it. Drawers can lie on each other: keys go to the top one.
import { t } from './utils.js';
import { skeleton } from './skeleton.js';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';
const stack = []; // open drawers, the top one last

// The shape of a card while it loads: title bar, groups of fields, a way out.
function loadingNode(message) {
  const box = document.createElement('div');
  box.setAttribute('role', 'status');
  const said = document.createElement('span');
  said.className = 'sr-only';
  said.textContent = message;
  const head = document.createElement('div');
  head.className = 'skel-drawer__head';
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'crm-panel__close';
  close.setAttribute('data-panel-close', '');
  close.setAttribute('aria-label', t('js.crm_panel.close'));
  const x = document.createElement('i');
  x.className = 'fa-solid fa-xmark';
  x.setAttribute('aria-hidden', 'true');
  close.append(x);
  const title = skeleton('title', 1);
  title.classList.add('skel-drawer__title');
  head.append(title, close);
  const body = document.createElement('div');
  body.className = 'skel-drawer__body';
  body.append(skeleton('field', 4), skeleton('field', 4), skeleton('row', 2));
  box.append(said, head, body);
  return box;
}

function errorNode(message) {
  const box = document.createElement('div');
  box.className = 'crm-panel-state';
  box.setAttribute('role', 'alert');
  const row = () => { const r = document.createElement('div'); r.className = 'crm-panel-state__row'; box.appendChild(r); return r; };
  const line = row();
  const text = document.createElement('span');
  text.textContent = message;
  line.appendChild(text);
  const actions = row();
  const mk = (attr, label, variant) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn ' + variant;
    b.setAttribute(attr, '');
    b.textContent = label;
    actions.appendChild(b);
  };
  mk('data-panel-retry', t('js.crm_panel.retry'), 'btn--secondary');
  mk('data-panel-close', t('js.crm_panel.close'), 'btn--ghost');
  return box;
}

document.addEventListener('keydown', e => {
  const top = stack[stack.length - 1];
  if (!top) return;
  if (document.querySelector(':is(.modal-backdrop, .crm-menu):not(.is-closing)')) return; // a modal or menu owns the key
  if (e.key === 'Escape' && !e.defaultPrevented) { e.preventDefault(); top.close(); return; }
  if (e.key !== 'Tab') return;
  const items = Array.from(top.host.querySelectorAll(FOCUSABLE)).filter(el => el.offsetParent !== null);
  if (!items.length) return;
  const first = items[0], last = items[items.length - 1];
  if (!top.host.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
  else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
});

/**
 * @param {object} o
 * @param {string} o.param    query parameter that keeps the open id (?project=ID)
 * @param {(id:number)=>string} o.url   endpoint answering {html}
 * @param {string} o.root     selector of the partial's root element
 * @param {(host:HTMLElement, close:()=>void)=>void} o.bind    once, when the host is created
 * @param {(host:HTMLElement)=>void} o.init    after every insert
 * @param {(id:number)=>?HTMLElement} [o.returnTo]   where the focus goes after closing
 * @param {(id:number)=>void} [o.onClose]
 */
export function createDrawer(o) {
  let host = null;
  let scrim = null;
  let current = null; // {id, from}
  let seq = 0;
  const isOpen = () => !!host && !host.hidden;

  function setUrl(id) {
    const u = new URL(window.location.href);
    if (id) u.searchParams.set(o.param, String(id)); else u.searchParams.delete(o.param);
    window.history.replaceState(window.history.state, '', u);
  }

  function ensureHost() {
    if (host) return;
    scrim = document.createElement('div');
    scrim.className = 'crm-panel-scrim';
    scrim.hidden = true;
    scrim.addEventListener('click', close);
    host = document.createElement('aside');
    host.className = 'crm-panel-host';
    host.setAttribute('role', 'dialog');
    host.setAttribute('aria-modal', 'true');
    host.hidden = true;
    host.addEventListener('click', e => {
      if (e.target.closest('[data-panel-close]')) close();
      else if (e.target.closest('[data-panel-retry]')) load();
    });
    o.bind(host, close);
  }

  function showState(kind, message) {
    host.replaceChildren(kind === 'loading' ? loadingNode(message) : errorNode(message));
    host.setAttribute('aria-label', message);
  }

  // quiet: the old content stays until the new one is here
  async function load(quiet) {
    const my = ++seq;
    if (!quiet) showState('loading', t('js.crm_panel.loading'));
    let html = null, err = t('js.crm_panel.load_failed');
    try {
      const res = await fetch(o.url(current.id), { headers: { Accept: 'application/json' } });
      const data = await res.json().catch(() => null);
      if (res.ok && data && data.html) html = data.html;
      else if (data && data.error) err = data.error;
    } catch (e) { /* network: generic message */ }
    if (my !== seq || !isOpen()) return;
    const doc = html === null ? null : new DOMParser().parseFromString(html, 'text/html');
    if (doc) doc.querySelectorAll('script').forEach(s => s.remove());
    const root = doc && doc.querySelector(o.root);
    if (!root && quiet) return;
    if (!root) { showState('error', err); host.querySelector('[data-panel-retry]').focus(); return; }
    const top = quiet ? host.scrollTop : 0;
    host.replaceChildren(document.importNode(root, true));
    o.init(host);
    host.scrollTop = top;
    const title = host.querySelector('[data-panel-title]');
    host.setAttribute('aria-label', title ? title.textContent : '');
    if (title && !quiet) title.focus({ preventScroll: true, focusVisible: false });
  }

  function open(id, from) {
    ensureHost();
    if (isOpen() && current && current.id === id) { host.querySelector('[data-panel-title]')?.focus(); return; }
    const keep = isOpen() && current ? current.from : null; // switching keeps the first return target
    current = { id, from: keep || from || null };
    const root = document.documentElement;
    if (!stack.length) root.classList.toggle('had-scrollbar', window.innerWidth > root.clientWidth);
    if (!stack.includes(self)) {
      document.body.append(scrim, host); // the last opened lies on top
      stack.push(self);
    }
    host.hidden = false;
    host.inert = false;
    scrim.hidden = false;
    root.classList.add('crm-panel-open');
    setUrl(id);
    load();
  }

  function close() {
    if (!isOpen()) return;
    const { id, from } = current;
    seq++;
    host.hidden = true;
    scrim.hidden = true;
    host.inert = true;
    setTimeout(() => { if (!isOpen()) host.replaceChildren(); }, 300); // after it slid away
    stack.splice(stack.indexOf(self), 1);
    if (!stack.length) document.documentElement.classList.remove('crm-panel-open');
    setUrl(null);
    current = null;
    const target = (o.returnTo && o.returnTo(id)) || from;
    if (target && target.isConnected && typeof target.focus === 'function') target.focus();
    if (o.onClose) o.onClose(id);
  }

  const self = { open, close, isOpen, reload() { if (isOpen()) load(true); }, get host() { return host; } };

  // Deep link: ?param=ID opens the drawer unless the page has already done it.
  requestAnimationFrame(() => {
    const id = Number(new URL(location.href).searchParams.get(o.param));
    if (id && !isOpen()) open(id);
  });
  return self;
}
