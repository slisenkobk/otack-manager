// Task sidebar: snapshot of what one `data-field` control shows. The returned
// function puts it back after a refused save.
export function snapshotField(field) {
  const value = field.value;
  const box = field.closest('.custom-select, [data-assignee-picker]');
  if (!box) return () => { field.value = value; };

  const face = box.querySelector('.custom-select__btn, .assignee-picker__btn');
  const shown = [...face.childNodes].map(n => n.cloneNode(true));
  const opts = [...box.querySelectorAll('.custom-select__opt')];
  const selected = opts.map(o => o.classList.contains('is-selected'));
  const priority = box.dataset.priority;
  return () => {
    field.value = value;
    // Children are restored in place: the picker keeps references to them.
    [...face.childNodes].forEach((node, i) => restoreNode(node, shown[i]));
    opts.forEach((o, i) => o.classList.toggle('is-selected', selected[i]));
    if (priority !== undefined) box.dataset.priority = priority;
  };
}

function restoreNode(node, saved) {
  if (!saved) return;
  if (node.nodeType !== Node.ELEMENT_NODE) { node.textContent = saved.textContent; return; }
  // Class and CSSOM style only: the CSP refuses a `style` attribute write.
  node.className = saved.className;
  node.style.cssText = saved.style.cssText;
  node.replaceChildren(...[...saved.childNodes].map(n => n.cloneNode(true)));
}
