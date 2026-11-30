// Finance strip "i" hints: toggletip — opens on tap/click, one at a time,
// closes on Esc, on a click elsewhere and when focus leaves.
const strip = document.querySelector('[data-crm-finance]');
if (strip) {
  const tips = () => Array.from(strip.querySelectorAll('[data-tip]'));
  const textOf = btn => document.getElementById(btn.getAttribute('aria-controls'));
  const close = btn => { btn.setAttribute('aria-expanded', 'false'); textOf(btn).hidden = true; };
  const closeAll = except => tips().forEach(b => { if (b !== except) close(b); });

  strip.addEventListener('click', e => {
    const btn = e.target.closest('[data-tip]');
    if (!btn) return;
    const open = btn.getAttribute('aria-expanded') !== 'true';
    closeAll(btn);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    const tip = textOf(btn);
    tip.hidden = !open;
    tip.classList.remove('is-flip');
    // Keep the popover inside the viewport: flip to the tile's right edge.
    if (open && tip.getBoundingClientRect().right > window.innerWidth - 8) tip.classList.add('is-flip');
  });
  document.addEventListener('click', e => { if (!strip.contains(e.target)) closeAll(null); });
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    const openBtn = tips().find(b => b.getAttribute('aria-expanded') === 'true');
    if (openBtn) { close(openBtn); openBtn.focus(); }
  });
}
