// UI primitives: modal, confirm, prompt, toast, lightbox.
// Pure render/dispatch — no DOM mutation observers, no auto-init.
//
// **Import via `./ui.js` (the façade), not directly from this file.** The
// façade also pulls in `./ui-bootstrap.js`, which side-effects the
// user-menu, flash relay, mobile-nav, auto-submit and custom-select
// observers. Importing only `./ui-modal.js` bypasses those bootstraps
// and silently breaks the shell on whatever page does it.

import { t } from './utils.js';

const ROOT_MODAL = () => document.getElementById('modal-root');
const ROOT_TOAST = () => document.getElementById('toast-root');
const ROOT_LIGHT = () => document.getElementById('lightbox-root');

function el(html) {
  const t = document.createElement('template');
  t.innerHTML = html.trim();
  return t.content.firstElementChild;
}

function escapeText(s) {
  return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

// Closing plays a short exit; the node is inert meanwhile, so callers may
// treat close() as immediate.
function leave(node) {
  if (node.classList.contains('is-closing')) return;
  node.classList.add('is-closing');
  setTimeout(() => node.remove(), 150);
}

let modalSeq = 0;
const TOAST_ICON = { success: 'fa-check', warning: 'fa-exclamation', error: 'fa-xmark', info: 'fa-info' };

// "Delete this? Everything inside goes too." → the question is the heading, the rest is the text.
function splitQuestion(message) {
  const text = String(message).trim();
  const lead = text.match(/^([^?]{3,140}\?)\s+(\S[\s\S]*)$/);
  if (lead) return [lead[1], lead[2]];
  const tail = text.match(/^([\s\S]+\.)\s+([^.?]{3,140}\?)$/);
  return tail ? [tail[2], tail[1]] : [text, ''];
}

export const UI = {
  // onDismiss runs when the dialog is closed by ×, Escape or a click outside.
  modal({ title = '', body = '', actions = [], className = '', icon = '', onDismiss = null } = {}) {
    const id = 'modal-title-' + (++modalSeq);
    const node = el(`
      <div class="modal-backdrop">
        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="${id}">
          <div class="modal-head"><h2 id="${id}">${escapeText(title)}</h2>
            <button type="button" class="modal-close" aria-label="${escapeText(t('js.common.close', 'Close'))}">
              <i class="fa-solid fa-xmark"></i>
            </button></div>
          <div class="modal-body"></div>
          <div class="modal-actions"></div>
        </div>
      </div>`);
    const box = node.querySelector('.modal');
    if (className) box.classList.add(...className.split(' '));
    if (icon) {
      const ico = document.createElement('span');
      ico.className = 'modal-ico';
      ico.setAttribute('aria-hidden', 'true');
      ico.appendChild(document.createElement('i')).className = 'fa-solid ' + icon;
      node.querySelector('.modal-head').prepend(ico);
    }
    const bodyEl = node.querySelector('.modal-body');
    if (body instanceof Node) {
      bodyEl.appendChild(body);
    } else if (body) {
      const wrap = document.createElement('div');
      wrap.innerHTML = body;  // intentional — caller controls
      bodyEl.appendChild(wrap);
    }
    const actionsEl = node.querySelector('.modal-actions');
    actions.forEach(a => {
      const b = document.createElement('button');
      // BEM modifiers (btn--ghost / btn--danger / btn--secondary / btn--primary)
      // require the base `.btn` for padding/min-height/typography. Legacy
      // `submit` is a self-contained alias and stays as-is.
      const variant = a.variant || 'btn--secondary';
      b.className = variant.startsWith('btn--') ? ('btn ' + variant) : variant;
      b.textContent = a.label;
      b.addEventListener('click', () => a.onClick && a.onClick(close));
      actionsEl.appendChild(b);
    });
    const prevFocus = document.activeElement;
    function close() {
      leave(node);
      document.removeEventListener('keydown', onKey, true);
      if (prevFocus && prevFocus.focus) prevFocus.focus();
    }
    function dismiss() { close(); if (onDismiss) onDismiss(); }
    // Escape closes the top dialog only, not the panel or menu under it.
    function onKey(e) {
      if (e.key !== 'Escape' || e.isComposing) return;
      const open = ROOT_MODAL().querySelectorAll('.modal-backdrop:not(.is-closing)');
      if (open[open.length - 1] !== node) return;
      e.preventDefault();
      e.stopPropagation();
      dismiss();
    }
    node.querySelector('.modal-close').addEventListener('click', dismiss);
    // Selecting text and releasing the mouse outside must not close the form.
    let pressedOutside = false;
    node.addEventListener('pointerdown', e => { pressedOutside = e.target === node; });
    node.addEventListener('click', e => { if (e.target === node && pressedOutside) dismiss(); });
    document.addEventListener('keydown', onKey, true);
    ROOT_MODAL().appendChild(node);
    setTimeout(() => {
      if (!node.contains(document.activeElement)) node.querySelector('button')?.focus();
    }, 0);

    // Focus trap — Tab cycles within the modal, Shift+Tab too. Without
    // this, Tab from the last button bleeds into the underlying page —
    // particularly disorienting when a modal is opened from a kanban
    // card with dozens of focusables behind the backdrop.
    const focusableSel = 'a[href], button, textarea, input, select, [tabindex]:not([tabindex="-1"])';
    node.addEventListener('keydown', (e) => {
      if (e.key !== 'Tab') return;
      const focusables = Array.from(node.querySelectorAll(focusableSel))
        .filter(el => !el.disabled && el.offsetParent !== null);
      if (focusables.length === 0) return;
      const first = focusables[0];
      const last  = focusables[focusables.length - 1];
      if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    });
    return { close, node };
  },

  confirm(message, { title, confirmLabel = t('js.common.ok', 'OK'), danger = false } = {}) {
    const [heading, text] = title ? [title, String(message)] : splitQuestion(message);
    const p = document.createElement('p');
    p.textContent = text;
    const deletes = confirmLabel === t('js.common.delete', 'Delete');
    return new Promise(resolve => {
      const m = this.modal({
        title: heading,
        body: text ? p : '',
        icon: deletes ? 'fa-trash-can' : danger ? 'fa-triangle-exclamation' : 'fa-question',
        className: 'modal--ask' + (danger ? ' modal--danger' : ''),
        onDismiss: () => resolve(false),
        actions: [
          { label: t('js.common.cancel', 'Cancel'), variant: 'btn--ghost', onClick: (close) => { close(); resolve(false); } },
          { label: confirmLabel, variant: danger ? 'btn--danger' : 'submit',
            onClick: (close) => { close(); resolve(true); } },
        ],
      });
      // "Cancel" is right there, a second way out would only repeat it.
      m.node.querySelector('.modal-close').remove();
    });
  },

  prompt(message, { default: def = '', placeholder = '' } = {}) {
    return new Promise(resolve => {
      const input = document.createElement('input');
      input.className = 'input';
      input.value = def;
      input.placeholder = placeholder;
      input.setAttribute('aria-label', message);
      const m = this.modal({
        title: message, body: input, onDismiss: () => resolve(null),
        actions: [
          { label: t('js.common.cancel', 'Cancel'), variant: 'btn--ghost', onClick: (close) => { close(); resolve(null); } },
          { label: t('js.common.ok', 'OK'), variant: 'submit', onClick: (close) => { const v = input.value; close(); resolve(v); } },
        ],
      });
      setTimeout(() => input.focus(), 0);
      input.addEventListener('keydown', e => {
        if (e.key === 'Enter') { const v = input.value; m.close(); resolve(v); }
      });
    });
  },

  toast(message, type = 'info') {
    const node = document.createElement('div');
    node.className = 'toast toast--' + type;
    if (type === 'error') node.setAttribute('role', 'alert');
    const ico = document.createElement('span');
    ico.className = 'toast__ico';
    ico.setAttribute('aria-hidden', 'true');
    ico.appendChild(document.createElement('i')).className = 'fa-solid ' + (TOAST_ICON[type] || TOAST_ICON.info);
    const text = document.createElement('span');
    text.textContent = message;
    node.append(ico, text);
    ROOT_TOAST().appendChild(node);
    const remove = () => leave(node);
    node.addEventListener('click', remove);
    setTimeout(remove, 4000);
  },

  lightbox(images, startIndex = 0) {
    let i = startIndex;
    const node = el(`
      <div class="lightbox-backdrop">
        <button class="lb-close"><i class="fa-solid fa-xmark"></i></button>
        <button class="lb-prev"><i class="fa-solid fa-chevron-left"></i></button>
        <img class="lightbox-img" alt="">
        <button class="lb-next"><i class="fa-solid fa-chevron-right"></i></button>
      </div>`);
    const img = node.querySelector('img');
    function render() { img.src = images[i]; }
    function close() {
      node.remove();
      document.removeEventListener('keydown', onKey);
    }
    function onKey(e) {
      if (e.key === 'Escape') close();
      if (e.key === 'ArrowLeft') { i = (i - 1 + images.length) % images.length; render(); }
      if (e.key === 'ArrowRight') { i = (i + 1) % images.length; render(); }
    }
    node.querySelector('.lb-close').addEventListener('click', close);
    node.querySelector('.lb-prev').addEventListener('click', () => { i = (i - 1 + images.length) % images.length; render(); });
    node.querySelector('.lb-next').addEventListener('click', () => { i = (i + 1) % images.length; render(); });
    node.addEventListener('click', e => { if (e.target === node) close(); });
    document.addEventListener('keydown', onKey);
    ROOT_LIGHT().appendChild(node);
    render();
  },
};
