// CRM → Clients list: "Add client" modal. openClientModal() is also the hook
// for other screens (new-project modal, project form): it creates the client
// through POST /crm/api/clients and hands {id, name} to onCreated.
import { api, UI } from './ui.js';
import { t } from './utils.js';

export function post(url, body) {
  return api(url, { method: 'POST', body: JSON.stringify(body || {}) });
}

/** Label + control wrapped for the CRM modals. */
export function crmField(labelText, control) {
  const wrap = document.createElement('label');
  wrap.className = 'crm-modal__field';
  const span = document.createElement('span');
  span.className = 'crm-label';
  span.textContent = labelText;
  wrap.append(span, control);
  return wrap;
}

export function crmInput(name, type, maxLength) {
  const input = document.createElement('input');
  input.className = 'input';
  input.type = type || 'text';
  input.name = name;
  input.maxLength = maxLength;
  return input;
}

export function openClientModal({ onCreated } = {}) {
  const body = document.createElement('div');
  body.className = 'crm-modal';
  const name = crmInput('name', 'text', 200);
  name.required = true;
  const kind = document.createElement('select');
  kind.className = 'input';
  [['company', 'js.crm_clients.kind_company'], ['person', 'js.crm_clients.kind_person']].forEach(([value, key]) => {
    const opt = document.createElement('option');
    opt.value = value;
    opt.textContent = t(key);
    kind.appendChild(opt);
  });
  const taxId = crmInput('tax_id', 'text', 64);
  body.append(
    crmField(t('js.crm_clients.name'), name),
    crmField(t('js.crm_clients.kind'), kind),
    crmField(t('js.crm_clients.tax_id'), taxId),
  );

  let busy = false;
  async function submit(close) {
    if (busy) return;
    if (!name.value.trim()) { name.focus(); return; }
    busy = true;
    try {
      const res = await post('/crm/api/clients', { name: name.value, kind: kind.value, tax_id: taxId.value });
      close();
      if (onCreated) onCreated({ id: res.id, name: res.name });
      else {
        document.dispatchEvent(new CustomEvent('crm:client-updated', { detail: { id: res.id } }));
        document.dispatchEvent(new CustomEvent('crm:open-client', { detail: { id: res.id } }));
      }
    } catch { busy = false; /* api() already toasted the reason */ }
  }

  const modal = UI.modal({
    title: t('js.crm_clients.new_title'),
    body,
    actions: [
      { label: t('js.crm_clients.cancel'), variant: 'btn--ghost', onClick: close => close() },
      { label: t('js.crm_clients.create'), variant: 'btn--primary', onClick: close => submit(close) },
    ],
  });
  body.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); submit(modal.close); }
  });
  setTimeout(() => name.focus(), 0);
  return modal;
}

document.querySelectorAll('[data-crm-clients]').forEach(() => {
  document.addEventListener('click', e => {
    if (!e.target.closest('[data-action="new-client"]')) return;
    e.preventDefault();
    openClientModal();
  });
});

// The list follows the card: a changed or new client re-reads the same page of the list.
const listRoot = document.querySelector('[data-client-list]');
if (listRoot) {
  document.addEventListener('crm:client-updated', async e => {
    try {
      const res = await fetch(location.pathname + location.search, { headers: { Accept: 'text/html' } });
      const fresh = new DOMParser().parseFromString(await res.text(), 'text/html').querySelector('[data-client-list]');
      if (!res.ok || !fresh) return;
      listRoot.replaceChildren(...Array.from(fresh.childNodes, n => document.importNode(n, true)));
      if (document.activeElement === document.body) listRoot.querySelector('[data-open-client="' + e.detail.id + '"]')?.focus();
    } catch { /* the next page load shows it */ }
  });
}
