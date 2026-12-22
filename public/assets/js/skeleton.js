// Placeholders shaped like what is being loaded (skeleton.css). They are hidden
// from screen readers and leave the page by themselves once the request ends.
const el = (tag, cls, ...kids) => {
  const n = document.createElement(tag);
  n.className = cls;
  n.append(...kids);
  return n;
};
const bar = (size = '') => el('span', 'skel__bar' + (size && ' skel__bar--' + size));
const lines = (...sizes) => sizes.map(bar);

const SHAPES = {
  row: () => el('div', 'skel__row', ...lines('l', 's')),
  line: () => el('div', 'skel__card skel__card--line', bar('m')),
  title: () => el('span', 'skel__bar skel__bar--title'),
  card: () => el('div', 'skel__card', ...lines('m', 'l', 's')),
  comment: () => el('div', 'skel__comment', el('span', 'skel__dot'), el('div', 'skel__lines', ...lines('s', 'l', 'm'))),
  text: () => el('div', 'skel__lines', ...lines('m', 'l', 'l', 's')),
  field: () => el('div', 'skel__field', bar('s'), el('span', 'skel__box')),
};

/** `count` placeholders of one kind in a wrapper (`tag`: li inside lists, …). */
export function skeleton(kind, count = 3, tag = 'div') {
  const box = el(tag, 'skel skel--' + kind, ...Array.from({ length: count }, SHAPES[kind]));
  box.setAttribute('aria-hidden', 'true');
  return box;
}

/** Table rows with as many cells as the table has. */
export function skeletonRows(table, count = 3) {
  const cells = table.querySelectorAll('thead th').length || 1;
  return Array.from({ length: count }, () => {
    const tr = el('tr', 'skel', ...Array.from({ length: cells }, (_, i) => el('td', '', bar(i ? 's' : 'm'))));
    tr.setAttribute('aria-hidden', 'true');
    return tr;
  });
}

/**
 * Shows `nodes` while `promise` is pending. A quick answer shows nothing at all,
 * so the page does not blink. Resolves (or fails) as the promise does.
 */
export async function whileLoading(promise, nodes, place) {
  const list = [].concat(nodes);
  const timer = setTimeout(() => place(...list), 120);
  try { return await promise; } finally {
    clearTimeout(timer);
    list.forEach(n => n.remove());
  }
}
