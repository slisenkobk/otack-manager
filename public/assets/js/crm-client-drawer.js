// CRM → client card in a side drawer (drawer.js): contacts first, projects,
// requisites. Fields save on blur / Enter, Esc puts the saved value back.
// Any link with [data-open-client="ID"] opens it; /crm/clients/ID stays the
// address for a new tab. Changes are announced once, on closing, by
// `crm:client-updated`: the project panel and the client list refresh then.
import { UI } from './ui.js';
import { t } from './utils.js';
import { post, crmField, crmInput } from './crm-clients.js';
import { createDrawer } from './drawer.js';
import { bindFoot, resetFoot, trackSave } from './panel-foot.js';

let root = null;
let clientId = '';
let changed = false;

function flashSaved(scope) {
  const el = scope.closest('[data-section]')?.querySelector('[data-saved]');
  if (drawer.isOpen()) changed = true;
  else announce(Number(clientId)); // the last field saved while the drawer was closing
  if (!el) return;
  el.textContent = t('js.crm_clients.saved');
  el.classList.add('is-visible');
  clearTimeout(el._hide);
  el._hide = setTimeout(() => el.classList.remove('is-visible'), 1800);
}

/** Save `input` through `url` when its value changed; reverts on a refused value. */
function bindInlineSave(input, url) {
  let busy = false;
  async function save() {
    const value = input.value;
    if (busy || value.trim() === input.dataset.original.trim()) return;
    busy = true;
    await trackSave(drawer.host, input, send(value));
    busy = false;
  }
  async function send(value) {
    try {
      const res = await post(url(), { [input.dataset.field]: value });
      const stored = (res.client || res.contact || {})[input.dataset.field];
      input.value = stored ?? value.trim();
      input.dataset.original = input.value;
      flashSaved(input);
      syncShown(input);
      return true;
    } catch {
      // api() already toasted the reason. Typed text stays (Esc reverts);
      // a select has nothing typed, so it shows the saved choice again.
      if (input.tagName === 'SELECT') input.value = input.dataset.original;
      return false;
    }
  }
  input.addEventListener(input.tagName === 'SELECT' ? 'change' : 'blur', save);
  input.addEventListener('keydown', e => {
    // Esc in a changed field only puts the value back; the next one closes the drawer.
    if (e.key === 'Escape' && input.tagName !== 'SELECT' && input.value !== input.dataset.original) e.preventDefault();
    if (e.key === 'Enter' && input.tagName === 'INPUT') { e.preventDefault(); input.blur(); }
    if (e.key === 'Escape' && e.defaultPrevented) input.value = input.dataset.original;
  });
}

const dial = phone => 'tel:' + phone.replace(/[^+0-9]/g, '');

/** The text beside the fields follows a saved value: contact line, title, kind, quick actions. */
function syncShown(input) {
  const row = input.closest('[data-contact]');
  const field = input.dataset.field;
  if (row) paintContact(row);
  else if (field === 'name') root.querySelector('[data-panel-title]').textContent = input.value;
  else if (field === 'kind') root.querySelector('[data-client-kind]').textContent = input.selectedOptions[0].textContent;
  paintQuick();
}

function paintContact(row) {
  row.querySelectorAll('[data-show]').forEach(el => {
    const value = row.querySelector('[data-field="' + el.dataset.show + '"]').dataset.original;
    el.textContent = value;
    if (el.dataset.show === 'phone') el.href = dial(value);
    if (el.dataset.show === 'email') el.href = 'mailto:' + value;
  });
}

function paintQuick() {
  const main = root.querySelector('[data-contact]');
  const of = (scope, f) => (scope && scope.querySelector('[data-field="' + f + '"]').dataset.original) || '';
  const values = { phone: of(main, 'phone'), email: of(main, 'email'), website: of(root.querySelector('[data-section="details"]'), 'website') };
  root.querySelectorAll('[data-quick]').forEach(a => {
    const v = values[a.dataset.quick];
    a.hidden = !v;
    a.href = a.dataset.quick === 'phone' ? dial(v) : a.dataset.quick === 'email' ? 'mailto:' + v : v;
  });
}

function initDetails() {
  root.querySelectorAll('[data-section="details"] [data-field]').forEach(input => {
    bindInlineSave(input, () => '/crm/api/clients/' + clientId);
  });
}

function initContacts() {
  const section = root.querySelector('[data-section="contacts"]');
  const list = section.querySelector('[data-contacts]');
  const empty = section.querySelector('[data-contacts-empty]');
  const tpl = section.querySelector('[data-tpl="contact"]');

  function refresh() {
    const has = list.querySelector('[data-contact]') !== null;
    list.hidden = !has;
    empty.hidden = has;
  }

  function setPrimary(primaryId) {
    list.querySelectorAll('[data-contact]').forEach(row => {
      const on = Number(row.dataset.id) === primaryId;
      row.classList.toggle('is-primary', on);
      const btn = row.querySelector('[data-primary]');
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      const label = on ? list.dataset.labelPrimary : list.dataset.labelMake;
      btn.setAttribute('aria-label', label);
      btn.title = label;
      const icon = btn.querySelector('i');
      icon.classList.toggle('fa-solid', on);
      icon.classList.toggle('fa-regular', !on);
      if (on) list.prepend(row);
    });
    paintQuick();
  }

  function bindRow(row) {
    row.querySelectorAll('[data-field]').forEach(input => {
      bindInlineSave(input, () => '/crm/api/contacts/' + row.dataset.id);
    });
  }

  function addRow(contact) {
    const row = tpl.content.firstElementChild.cloneNode(true);
    row.dataset.id = String(contact.id);
    row.querySelectorAll('[data-field]').forEach(input => {
      input.value = contact[input.dataset.field] || '';
      input.dataset.original = input.value;
    });
    paintContact(row);
    bindRow(row);
    list.appendChild(row);
    refresh();
  }

  list.querySelectorAll('[data-contact]').forEach(bindRow);

  list.addEventListener('click', async e => {
    const row = e.target.closest('[data-contact]');
    if (!row) return;
    const edit = e.target.closest('[data-edit]');
    if (edit) {
      const fields = row.querySelector('[data-edit-fields]');
      fields.hidden = !fields.hidden;
      edit.setAttribute('aria-expanded', fields.hidden ? 'false' : 'true');
      if (!fields.hidden) fields.querySelector('input').focus();
      return;
    }
    if (e.target.closest('[data-primary]')) {
      if (row.classList.contains('is-primary')) return;
      try {
        const res = await post('/crm/api/contacts/' + row.dataset.id + '/primary');
        setPrimary(res.primary_id);
        flashSaved(list);
      } catch { /* toasted */ }
    } else if (e.target.closest('[data-delete]')) {
      const name = row.querySelector('[data-field="name"]').dataset.original;
      const ok = await UI.confirm(t('js.crm_clients.confirm_contact').replace(':name', name),
        { danger: true, confirmLabel: t('js.crm_clients.confirm_delete') });
      if (!ok) return;
      try {
        const res = await post('/crm/api/contacts/' + row.dataset.id + '/delete');
        row.remove();
        changed = true;
        setPrimary(res.primary_id);
        refresh();
      } catch { /* toasted */ }
    }
  });

  section.querySelector('[data-add-contact]').addEventListener('click', openContactModal);

  function openContactModal() {
    const body = document.createElement('div');
    body.className = 'crm-modal';
    const inputs = {
      name: crmInput('name', 'text', 200),
      role: crmInput('role', 'text', 120),
      phone: crmInput('phone', 'tel', 64),
      email: crmInput('email', 'email', 190),
    };
    inputs.name.required = true;
    const labels = {
      name: t('js.crm_clients.contact_name'), role: t('js.crm_clients.contact_role'),
      phone: t('js.crm_clients.contact_phone'), email: t('js.crm_clients.contact_email'),
    };
    for (const key of Object.keys(inputs)) body.appendChild(crmField(labels[key], inputs[key]));

    let busy = false;
    async function submit(close) {
      if (busy) return;
      if (!inputs.name.value.trim()) { inputs.name.focus(); return; }
      busy = true;
      const data = {};
      for (const key of Object.keys(inputs)) data[key] = inputs[key].value;
      try {
        const res = await post('/crm/api/clients/' + clientId + '/contacts', data);
        close();
        addRow(res.contact);
        setPrimary(res.primary_id);
        flashSaved(list);
      } catch { busy = false; }
    }

    const modal = UI.modal({
      title: t('js.crm_clients.contact_title'),
      body,
      actions: [
        { label: t('js.crm_clients.cancel'), variant: 'btn--ghost', onClick: close => close() },
        { label: t('js.crm_clients.contact_add'), variant: 'btn--primary', onClick: close => submit(close) },
      ],
    });
    body.addEventListener('keydown', e => {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); submit(modal.close); }
    });
    setTimeout(() => inputs.name.focus(), 0);
  }
}

const announce = id => document.dispatchEvent(new CustomEvent('crm:client-updated', { detail: { id } }));

const drawer = createDrawer({
  param: 'client',
  url: id => '/crm/api/clients/' + id + '/panel',
  root: '[data-crm-client]',
  bind: bindFoot,
  init(host) {
    root = host.querySelector('[data-crm-client]');
    clientId = root.dataset.id;
    initDetails();
    initContacts();
    resetFoot(host);
  },
  returnTo: id => document.querySelector('.crm-table [data-open-client="' + id + '"]'),
  onClose(id) {
    if (!changed) return;
    changed = false;
    announce(id);
  },
});

document.addEventListener('click', e => {
  if (e.metaKey || e.ctrlKey || e.shiftKey || e.defaultPrevented) return; // a new tab stays a new tab
  const link = e.target.closest('[data-open-client]');
  const row = link || (e.target.closest('a, button') ? null : e.target.closest('[data-client-row]'));
  const id = Number(row && (row.dataset.openClient || row.dataset.clientRow));
  if (!id) return;
  e.preventDefault();
  drawer.open(id, link || row.querySelector('[data-open-client]'));
});
document.addEventListener('crm:open-client', e => drawer.open(Number(e.detail.id)));
