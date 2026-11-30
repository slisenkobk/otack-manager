// Dashboard "Reminders" widget (C6b): the Done button marks a reminder done via the
// existing CRM endpoint and removes its row. Rows are server-rendered; no HTML inserted.
import { UI } from './ui.js';

const root = document.querySelector('[data-crm-dashboard]');

async function markDone(btn) {
  const row = btn.closest('[data-reminder-id]');
  if (!row) return;
  btn.disabled = true;
  const headers = {
    Accept: 'application/json', 'Content-Type': 'application/json',
    'X-CSRF-Token': document.querySelector('meta[name=csrf-token]')?.content || '',
  };
  let res = null;
  try {
    res = await fetch('/crm/api/reminders/' + row.dataset.reminderId + '/done', {
      method: 'POST', headers, body: JSON.stringify({ done: true }),
    });
  } catch (e) { res = null; }
  if (!res || !res.ok) {
    const data = res ? await res.json().catch(() => null) : null;
    UI.toast(data?.error || ('HTTP ' + (res ? res.status : 0)), 'error');
    btn.disabled = false;
    return;
  }
  const list = row.closest('.crm-dash__list');
  const group = row.closest('[data-crm-dash-group]');
  row.remove();
  if (list && !list.children.length && group) group.remove();
  if (!root.querySelector('[data-reminder-id]')) {
    root.querySelector('.crm-dash__later')?.remove();
    const empty = root.querySelector('[data-crm-dash-empty]');
    if (empty) empty.hidden = false;
  }
  UI.toast(root.dataset.msgDone, 'success');
}

if (root) {
  root.addEventListener('click', e => {
    const btn = e.target.closest('[data-crm-dash-done]');
    if (btn) markDone(btn);
  });
}
