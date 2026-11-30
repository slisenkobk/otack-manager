// Shared "open a project" dispatch for the pipeline board and list (C6).
// Fires the cancelable `crm:open-project` event; C5's side panel listens and
// cancels it. Returns true when nobody handled it (caller then navigates).
export function dispatchOpenProject(el, extra) {
  const ev = new CustomEvent('crm:open-project', {
    cancelable: true, bubbles: true,
    detail: { projectId: Number(el.dataset.projectId), card: el, ...extra },
  });
  return document.dispatchEvent(ev);
}

// Click on a row/card: modified clicks keep the browser default (new tab).
// Returns true when the event was taken over (handled or navigated).
export function openFromClick(e, el) {
  if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) return false;
  e.preventDefault();
  if (dispatchOpenProject(el, {})) window.location.href = '/projects/' + el.dataset.projectId;
  return true;
}
