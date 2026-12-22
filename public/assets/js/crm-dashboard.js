// Dashboard "Reminders" widget (C6b): the Done button marks a reminder done via the
// existing CRM endpoint and removes its row; "Show more" adds the next portion.
// The only HTML inserted is the server partial (DOMParser); user text never is.
import { UI } from './ui.js';
import { api } from './ui-fetch.js';
import { skeleton, whileLoading } from './skeleton.js';
import { logSilent, withButtonBusy } from './utils.js';

const root = document.querySelector('[data-crm-dashboard]');

async function markDone(btn) {
  const row = btn.closest('[data-reminder-id]');
  if (!row) return;
  btn.disabled = true;
  try {
    await api('/crm/api/reminders/' + row.dataset.reminderId + '/done', { method: 'POST', body: JSON.stringify({ done: true }) });
  } catch (e) {
    btn.disabled = false;
    return;
  }
  const list = row.closest('.crm-dash__list');
  const group = row.closest('[data-crm-dash-group]');
  const count = root.querySelector('[data-crm-dash-count="' + group?.dataset.crmDashGroup + '"]');
  if (count) {
    const left = +count.querySelector('span').textContent - 1;
    if (left > 0) count.querySelector('span').textContent = left;
    else count.remove();
  }
  row.remove();
  if (list && !list.children.length && group) group.remove();
  if (!root.querySelector('[data-reminder-id], [data-crm-dash-more]')) {
    root.querySelector('.crm-dash__later')?.remove();
    const empty = root.querySelector('[data-crm-dash-empty]');
    if (empty) empty.hidden = false;
  }
  UI.toast(root.dataset.msgDone, 'success');
}

const ORDER = ['overdue', 'today', 'week'];

// Rows join their group; a group not on screen takes its place by urgency.
function addGroups(html) {
  const groups = root.querySelector('.crm-dash__groups');
  const doc = new DOMParser().parseFromString(html, 'text/html');
  for (const group of [...doc.body.children]) {
    const key = group.dataset.crmDashGroup;
    const list = groups.querySelector('[data-crm-dash-group="' + key + '"] .crm-dash__list');
    if (list) {
      list.append(...[...group.querySelectorAll('[data-reminder-id]')]
        .filter(row => !list.querySelector('[data-reminder-id="' + row.dataset.reminderId + '"]')));
    } else {
      const next = [...groups.children].find(g => ORDER.indexOf(g.dataset.crmDashGroup) > ORDER.indexOf(key));
      groups.insertBefore(group, next || null);
    }
  }
}

async function showMore(box) {
  const btn = box.querySelector('button');
  await withButtonBusy(btn, async () => {
    try {
      // Done reminders leave the open list, so the rows on screen are the offset.
      const res = await whileLoading(api('/api/crm-reminders?offset=' + root.querySelectorAll('[data-reminder-id]').length), skeleton('line', 2), n => box.before(n));
      addGroups(res.html);
      if (res.remaining > 0) btn.textContent = res.label;
      else box.remove();
    } catch (e) { logSilent(e, 'crmDashboard.showMore'); }
  });
}

if (root) {
  root.querySelector('[data-crm-dash-more] button')?.addEventListener('click', e => showMore(e.target.closest('[data-crm-dash-more]')));
  root.addEventListener('click', e => {
    const btn = e.target.closest('[data-crm-dash-done]');
    if (btn) markDone(btn);
  });
}
