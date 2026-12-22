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
    tip.style.removeProperty('--tip-shift');
    // Under its "i"; near the right edge it moves left just enough to fit.
    const over = open ? tip.getBoundingClientRect().right - (document.documentElement.clientWidth - 16) : 0;
    if (over > 0) tip.style.setProperty('--tip-shift', -Math.ceil(over) + 'px');
  });
  // Any tap that is not on an "i" closes the hint, the hint itself included: on a
  // phone it can cover the next "i".
  document.addEventListener('click', e => { if (!e.target.closest('[data-tip]')) closeAll(null); });
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    const openBtn = tips().find(b => b.getAttribute('aria-expanded') === 'true');
    if (openBtn) { close(openBtn); openBtn.focus(); }
  });
}
