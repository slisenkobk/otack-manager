// Takes a node off the page after its closing animation (the *-out keyframes in
// CSS). It is inert meanwhile, so callers may treat this as immediate.
export function leave(node) {
  if (node.classList.contains('is-closing')) return;
  node.classList.add('is-closing');
  node.inert = true;
  const remove = () => node.remove();
  const out = node.getAnimations({ subtree: true }).filter(a => /-out$/.test(a.animationName || ''));
  Promise.allSettled(out.map(a => a.finished)).then(remove);
  setTimeout(remove, 600); // a tab in the background may not run animations
}
