// /projects: pin (row or card), row "…" and filter menus, copy link, "/" to search.
import { api, UI } from './ui.js';
import { logSilent, t, withButtonBusy } from './utils.js';

// In the cards view the button sits inside the card's <a>, so the click must not reach it.
document.querySelectorAll('[data-project-id] [data-action="toggle-pin"]').forEach(btn => {
  btn.addEventListener('click', async (e) => {
    e.preventDefault();
    e.stopPropagation();
    const item = btn.closest('[data-project-id]');
    await withButtonBusy(btn, async () => {
      try {
        const res = await api('/api/projects/' + item.dataset.projectId + '/pin', { method: 'POST' });
        const pinned = !!res.pinned;
        btn.classList.toggle('is-on', pinned);
        btn.setAttribute('aria-pressed', pinned ? 'true' : 'false');
        item.classList.toggle('is-pinned', pinned);
        UI.toast(t(pinned ? 'js.projects.pinned' : 'js.projects.unpinned'), 'success');
        const list = item.parentElement;
        if (pinned) list.prepend(item);
        else {
          const rest = list.querySelectorAll(':scope > .is-pinned');
          rest[rest.length - 1]?.after(item);
        }
      } catch (err) { logSilent(err, 'projects.pin'); }
    });
  });
});

// Menus are <details>: they work without JS; here only one stays open and
// a click elsewhere, Escape or a choice closes it.
const menus = [...document.querySelectorAll('details[data-menu]')];
document.addEventListener('click', e => {
  menus.forEach(m => {
    if (!m.contains(e.target) || e.target.closest('.row-menu__item')) m.open = false;
  });
});
document.addEventListener('keydown', e => {
  if (e.key !== 'Escape') return;
  const open = menus.filter(m => m.open);
  if (open.length) e.preventDefault(); // one layer per press
  open.forEach(m => { m.open = false; m.querySelector('summary')?.focus(); });
});

document.addEventListener('click', async e => {
  const btn = e.target.closest('[data-action="copy-link"]');
  if (!btn) return;
  try {
    await navigator.clipboard.writeText(new URL(btn.dataset.url, location.origin).href);
    UI.toast(t('js.toast.link_copied'), 'success');
  } catch (err) {
    logSilent(err, 'projects.copy_link');
    UI.toast(t('js.toast.copy_failed'), 'error');
  }
});

document.addEventListener('keydown', e => {
  if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
  if (e.target.closest?.('input, textarea, select, [contenteditable], .modal')) return;
  const search = document.querySelector('[data-project-search]');
  if (!search) return;
  e.preventDefault();
  search.focus();
});

// Below 1440px the filters fold behind one button: a popover on desktop, a block on phones.
const bar = document.querySelector('[data-filter-bar]');
const toggle = bar?.querySelector('[data-action="toggle-filters"]');
if (toggle) {
  const setOpen = (on) => {
    bar.classList.toggle('is-open', on);
    toggle.setAttribute('aria-expanded', String(on));
  };
  toggle.addEventListener('click', () => setOpen(!bar.classList.contains('is-open')));
  document.addEventListener('click', e => {
    if (!e.target.closest('.pl-filters, .pl-toggle')) setOpen(false);
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && !e.defaultPrevented && bar.classList.contains('is-open')) { setOpen(false); toggle.focus(); }
  });
}
