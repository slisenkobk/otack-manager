import { api } from './ui.js';
import { skeleton, whileLoading } from './skeleton.js';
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
      const list = document.getElementById('activity-list');
      const res = await whileLoading(api('/api/activity?offset=' + offset), skeleton('line', 3), n => list?.append(n));
      if (list && res.html) appendRows(list, res.html);
      btn.dataset.offset = String(offset + 10);
      // When there's nothing left, drop the button entirely. The helper
      // re-enables it on exit, but we removed the parent first — harmless.
      if (!res.has_more) btn.parentElement?.remove();
    } catch (e) { logSilent(e, 'dashboard.loadMoreActivity'); }
  }));
}

const moreTasks = document.querySelector('.load-more-tasks');
if (moreTasks) {
  moreTasks.addEventListener('click', () => withButtonBusy(moreTasks, async () => {
    const list = document.getElementById('my-tasks');
    try {
      const res = await whileLoading(api('/api/my-tasks?offset=' + list.children.length), skeleton('card', 4), n => list.append(n));
      // A task touched meanwhile moves up the order and may come again.
      const shown = new Set([...list.children].map(a => a.getAttribute('href')));
      const doc = new DOMParser().parseFromString(res.html, 'text/html');
      list.append(...[...doc.body.children].filter(a => !shown.has(a.getAttribute('href'))));
      if (res.remaining > 0) moreTasks.textContent = res.label;
      else moreTasks.parentElement?.remove();
    } catch (e) { logSilent(e, 'dashboard.loadMoreTasks'); }
  }));
}
