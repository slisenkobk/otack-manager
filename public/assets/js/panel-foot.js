// Bottom bar of a side drawer (views/crm/panel-foot.php). Fields save by
// themselves; the bar says so and shows the state, "Done" saves what is still
// being typed and closes only when nothing was refused.
import { t } from './utils.js';

const TEXT = { auto: 'js.panel_foot.auto', dirty: 'js.panel_foot.dirty', saving: 'js.panel_foot.saving', saved: 'js.panel_foot.saved', error: 'js.panel_foot.error' };
const states = new WeakMap();
const stateOf = host => {
  if (!states.has(host)) states.set(host, { pending: new Set(), refused: new Set(), typing: null, saved: false });
  return states.get(host);
};
const storedOf = input => input.dataset.saved ?? input.dataset.original;
const isField = el => el.matches('[data-panel-input], [data-section] [data-field]');

function paint(host) {
  const el = host.querySelector('[data-panel-status]');
  if (!el) return;
  const s = stateOf(host);
  // A refused value that was put back or left the page is not a problem any more.
  for (const i of s.refused) if (!i.isConnected || i.value === storedOf(i)) s.refused.delete(i);
  const key = s.pending.size ? 'saving' : s.refused.size ? 'error' : s.typing ? 'dirty' : s.saved ? 'saved' : 'auto';
  if (el.dataset.panelStatus === key) return;
  el.dataset.panelStatus = key;
  el.querySelector('[data-panel-status-text]').textContent = t(TEXT[key]);
}

/** Shows the progress of one save. `promise` gives false when the value was refused. */
export async function trackSave(host, input, promise) {
  const s = stateOf(host);
  s.pending.add(promise);
  s.refused.delete(input);
  paint(host);
  let ok = false;
  try { ok = await promise !== false; } finally {
    s.pending.delete(promise);
    if (ok) s.saved = true; else s.refused.add(input);
    paint(host);
  }
}

/** A freshly loaded drawer starts clean. */
export function resetFoot(host) {
  states.delete(host);
  paint(host);
}

// An add form with something typed in it is not saved by itself.
const unsentForm = host => Array.from(host.querySelectorAll('details[open] [data-panel-form]'))
  .find(form => Array.from(form.elements).some(el => el.matches('input, textarea') && el.value !== el.defaultValue));

async function done(host, close) {
  if (host.contains(document.activeElement)) document.activeElement.blur(); // saves the field being typed in
  const s = stateOf(host);
  while (s.pending.size) await Promise.allSettled([...s.pending]);
  await null; // trackSave notes the outcome first
  paint(host);
  const [refused] = s.refused;
  if (refused) { refused.focus(); return; }
  const form = unsentForm(host);
  if (form) {
    s.typing = form;
    paint(host);
    form.querySelector('[type=submit]').focus();
    return;
  }
  close();
}

export function bindFoot(host, close) {
  host.addEventListener('input', e => {
    if (!isField(e.target)) return;
    stateOf(host).typing = e.target.value === storedOf(e.target) ? null : e.target;
    paint(host);
  });
  host.addEventListener('focusout', () => { stateOf(host).typing = null; paint(host); });
  host.addEventListener('keyup', e => { if (e.key === 'Escape') { stateOf(host).typing = null; paint(host); } });
  host.addEventListener('click', e => { if (e.target.closest('[data-panel-done]')) done(host, close); });
}
