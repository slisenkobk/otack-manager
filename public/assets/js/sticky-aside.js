// Side panels that stay in view (sticky-aside.css). One that is taller than the
// window sticks by its bottom edge, so all of it can be reached by scrolling.
const GAP = 24; // free space under the panel

const page = document.querySelector('.body-wrap');
const asides = page ? page.querySelectorAll('.task-sidebar, .project-sidebar, .submission-aside, .knowledge-rail') : [];

function place() {
  // The panel sticks below the padding of the scrolling box.
  const room = page.clientHeight - parseFloat(getComputedStyle(page).paddingTop) - GAP;
  asides.forEach(el => el.style.setProperty('--aside-top', Math.min(0, room - el.offsetHeight) + 'px'));
}

if (asides.length) {
  const watch = new ResizeObserver(place);
  watch.observe(page);
  asides.forEach(el => watch.observe(el));
}
