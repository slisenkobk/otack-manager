// Settings tab row: on narrow screens it scrolls sideways. Scroll the active
// tab into view on load and flag which edges still hide tabs, so CSS can fade
// them (scroll affordance).
function init() {
  const row = document.querySelector('[data-settings-tabs]');
  if (!row) return;

  const update = () => {
    const max = row.scrollWidth - row.clientWidth;
    row.toggleAttribute('data-fade-start', row.scrollLeft > 2);
    row.toggleAttribute('data-fade-end', max - row.scrollLeft > 2);
  };

  const active = row.querySelector('.project-tab--active');
  if (active && row.scrollWidth > row.clientWidth) {
    row.scrollLeft = active.offsetLeft - (row.clientWidth - active.offsetWidth) / 2;
  }
  update();
  row.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}
