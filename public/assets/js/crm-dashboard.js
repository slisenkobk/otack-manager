// Dashboard "Reminders" widget (C6b): the Done button marks a reminder done via the
// existing CRM endpoint and removes its row. Rows are server-rendered; no HTML inserted.
import { UI } from './ui.js';
import { api } from './ui-fetch.js';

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
