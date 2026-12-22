import { api, UI } from './ui.js';
import { logSilent, t } from './utils.js';

// Task page: participants multi-select next to the assignee picker. Reuses
// the assignee picker's button/popover classes; rows are server-rendered
// checkboxes (one per project member), the summary is rebuilt from them.

export function initParticipants(sidebar, taskId) {
  const picker = sidebar.querySelector('[data-participants-picker]');
  if (!picker) return;
  const btn     = picker.querySelector('[data-toggle]');
  const pop     = picker.querySelector('.assignee-picker__pop');
  const summary = picker.querySelector('[data-summary]');
  const rows    = [...pop.querySelectorAll('.participants-picker__row')];
  const emptyText = picker.dataset.emptyText || '';
  let assigneeId = +picker.dataset.assigneeId || 0;
  let confirmed = checkedIds();
  let chain = Promise.resolve();

  function checkedIds() {
    return rows.filter(r => r.querySelector('input').checked).map(r => +r.dataset.userId);
  }

  function renderSummary() {
    summary.textContent = '';
    const picked = rows.filter(r => r.querySelector('input').checked);
    if (!picked.length) {
      const empty = document.createElement('span');
      empty.className = 'assignee-picker__name assignee-picker__name--muted';
      empty.textContent = emptyText;
      summary.appendChild(empty);
      return;
    }
    const stack = document.createElement('span');
    stack.className = 'participants-picker__avatars';
    picked.slice(0, 4).forEach(r => {
      const av = r.querySelector('.user-avatar');
      if (av) stack.appendChild(av.cloneNode(true));
    });
    summary.appendChild(stack);
    const names = picked.map(r => r.dataset.name).join(', ');
    const label = document.createElement('span');
    label.className = 'assignee-picker__name';
    label.textContent = names;
    label.title = names;
    summary.appendChild(label);
  }

  function applyAssignee(id) {
    assigneeId = id;
    picker.dataset.assigneeId = String(id);
    rows.forEach(r => {
      const isResp = +r.dataset.userId === id;
      const input = r.querySelector('input');
      if (isResp) input.checked = false;
      input.disabled = isResp;
      r.querySelector('[data-hint]').hidden = !isResp;
    });
    confirmed = confirmed.filter(uid => uid !== id);
    renderSummary();
  }

  function applySet(ids) {
    rows.forEach(r => { r.querySelector('input').checked = ids.includes(+r.dataset.userId); });
    renderSummary();
  }

  function setOpen(open) {
    pop.hidden = !open;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  btn.addEventListener('click', e => { e.stopPropagation(); setOpen(pop.hidden); });
  document.addEventListener('click', e => { if (!picker.contains(e.target)) setOpen(false); });
  picker.addEventListener('keydown', e => {
    if (e.key === 'Escape' && !pop.hidden) {
      e.stopPropagation();
      setOpen(false);
      btn.focus();
    }
  });

  pop.addEventListener('change', e => {
    if (!(e.target instanceof HTMLInputElement)) return;
    renderSummary();
    const ids = checkedIds();
    chain = chain.then(async () => {
      try {
        const res = await api('/api/tasks/' + taskId + '/participants', {
          method: 'POST',
          body: JSON.stringify({ user_ids: ids }),
        });
        confirmed = (res.participants || []).map(p => +p.user_id);
        if (+res.assignee_id !== assigneeId) applyAssignee(+res.assignee_id || 0);
        applySet(confirmed);
        UI.toast(t('js.toast.participants_changed'), 'success');
      } catch (err) {
        logSilent(err, 'task-participants.save');
        applySet(confirmed);
      }
    });
  });

  // Assignee picker writes its hidden input and fires `change`.
  const assigneeInput = sidebar.querySelector('input[data-field=assignee_id]');
  let before = null;
  assigneeInput?.addEventListener('change', ev => {
    before = { id: assigneeId, confirmed };
    applyAssignee(+ev.target.value || 0);
  });
  // The assignee save was refused: the picker went back, so do the rows.
  assigneeInput?.addEventListener('restored', () => {
    if (!before) return;
    applyAssignee(before.id);
    confirmed = before.confirmed;
    applySet(confirmed);
  });

  renderSummary();
}
