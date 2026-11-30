// Pipeline list view (/crm?view=list): row click opens the project via the
// shared cancelable `crm:open-project` event (real <a href> stays the
// fallback), the ≤768px filters panel toggles, selects submit the GET form
// (the URL is the whole state — nothing is remembered in the browser).
import { openFromClick } from './crm-open.js';

const root = document.querySelector('[data-crm-list]');
if (root) init();

function init() {
  root.addEventListener('click', e => {
    const row = e.target.closest('[data-row]');
    if (!row || e.target.closest('button, select, input, [data-lf]')) return;
    openFromClick(e, row);
  });

  const wrap = root.querySelector('.crm-list__wrap');
  if (wrap) {
    const edges = () => {
      wrap.classList.toggle('can-left', wrap.scrollLeft > 1);
      wrap.classList.toggle('can-right', wrap.scrollLeft + wrap.clientWidth < wrap.scrollWidth - 1);
    };
    wrap.addEventListener('scroll', edges, { passive: true });
    window.addEventListener('resize', edges);
    edges();
  }

  const form = root.querySelector('[data-lf]');
  if (!form) return;
  const toggle = form.querySelector('[data-lf-toggle]');
  const panel = form.querySelector('[data-lf-panel]');
  const setOpen = open => {
    panel.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  toggle.addEventListener('click', () => setOpen(!panel.classList.contains('is-open')));
  form.addEventListener('keydown', e => {
    if (e.key === 'Escape' && panel.classList.contains('is-open')) { setOpen(false); toggle.focus(); }
  });
  // Wide screens: filters apply as soon as a select changes; on phones "Done" submits.
  form.addEventListener('change', e => {
    if (e.target.matches('select') && window.matchMedia('(min-width: 769px)').matches) form.submit();
  });
}
