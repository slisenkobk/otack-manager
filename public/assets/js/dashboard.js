import { api } from './ui.js';
import { logSilent, withButtonBusy } from './utils.js';

// Server partials are the only HTML inserted (DOMParser); user text never is.
function appendRows(list, html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  list.append(...doc.body.children);
}

const btn = document.querySelector('.load-more-activity');
if (btn) {
  btn.addEventListener('click', () => withButtonBusy(btn, async () => {
    const offset = parseInt(btn.dataset.offset, 10) || 10;
    try {
      const res = await api('/api/activity?offset=' + offset);
      const list = document.getElementById('activity-list');
      if (list && res.html) appendRows(list, res.html);
      btn.dataset.offset = String(offset + 10);
      // When there's nothing left, drop the button entirely. The helper
      // re-enables it on exit, but we removed the parent first — harmless.
      if (!res.has_more) btn.parentElement?.remove();
    } catch (e) { logSilent(e, 'dashboard.loadMoreActivity'); }
  }));
}
