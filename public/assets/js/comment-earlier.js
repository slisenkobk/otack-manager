// "Show earlier comments": loads the previous portion above the shown one and
// keeps what the reader is looking at in place. Also opens #comment-N links to
// comments that are older than the first portion.
import { api } from './ui.js';
import { skeleton, whileLoading } from './skeleton.js';
import { logSilent, withButtonBusy } from './utils.js';

function scroller(el) {
  for (let n = el.parentElement; n; n = n.parentElement) {
    if (n.scrollHeight > n.clientHeight && /auto|scroll/.test(getComputedStyle(n).overflowY)) return n;
  }
  return document.scrollingElement;
}

/**
 * @param root     element holding the `[data-earlier]` button, if there is one
 * @param list     element the comments are in, oldest first
 * @param url      endpoint; `item` — selector of what one server row adds to `list`
 * @param onInsert called with each added row
 */
export function initEarlier({ root, list, url, item, onInsert }) {
  const box = root.querySelector('[data-earlier]');
  if (!box) return; // the whole thread is already here
  const btn = box.querySelector('button');

  async function load(until) {
    const query = new URLSearchParams();
    // The oldest shown comment is the cursor (one just posted has no date yet).
    const first = list.querySelector('[data-at]');
    if (first) {
      query.set('before_at', first.dataset.at);
      query.set('before', first.dataset.commentId);
    }
    if (until) query.set('until', until);
    const res = await whileLoading(api(url + (url.includes('?') ? '&' : '?') + query), skeleton('comment', 2), n => box.after(n));

    // Server partial (DOMParser); user text is never concatenated here.
    const doc = new DOMParser().parseFromString(res.html, 'text/html');
    const rows = [...doc.body.querySelectorAll(':scope > ' + item)].filter(row => {
      const own = row.dataset.commentId || row.dataset.rootId;
      return !list.querySelector('[data-comment-id="' + own + '"]');
    });
    const anchor = list.firstElementChild;
    const top = anchor?.getBoundingClientRect().top;
    list.prepend(...rows);
    rows.forEach(row => onInsert?.(row));
    if (res.earlier > 0) btn.textContent = res.label;
    else box.remove();
    if (anchor) scroller(list).scrollTop += anchor.getBoundingClientRect().top - top;
  }

  btn.addEventListener('click', () => withButtonBusy(btn, async () => {
    try { await load(); } catch (e) { logSilent(e, 'comments.earlier'); }
  }));

  const linked = location.hash.match(/^#comment-(\d+)$/);
  if (linked && !document.getElementById('comment-' + linked[1])) {
    load(linked[1])
      .then(() => document.getElementById('comment-' + linked[1])?.scrollIntoView({ block: 'center' }))
      .catch(e => logSilent(e, 'comments.linked'));
  }
}
