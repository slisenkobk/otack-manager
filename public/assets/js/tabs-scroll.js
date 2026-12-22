// Tab rows (.project-tabs--scroll) scroll sideways on narrow screens. Bring the
// active tab into view on load and flag which edges still hide tabs, so CSS can
// fade them (scroll affordance).
function initRow(row) {
  const update = () => {
    const max = row.scrollWidth - row.clientWidth;
    row.toggleAttribute('data-fade-start', row.scrollLeft > 2);
    row.toggleAttribute('data-fade-end', max - row.scrollLeft > 2);
  };

  const active = row.querySelector('.project-tab--active, .project-tab.is-active');
  if (active && row.scrollWidth > row.clientWidth) {
    const r = row.getBoundingClientRect();
    const a = active.getBoundingClientRect();
    row.scrollLeft += a.left - r.left - (r.width - a.width) / 2;
  }
  update();
  row.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
}

document.querySelectorAll('.project-tabs--scroll').forEach(initRow);
