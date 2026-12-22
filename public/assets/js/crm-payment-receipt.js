// "Confirm receipt" dialog of the pipeline side panel: names the project, the
// payment and the amount with its currency, then asks for the date received.
// The expected date of the payment is never offered as the received one: the
// field starts at today (app timezone, from the server) and can't go past it.
// Texts come from the server-rendered section and are set via textContent only.
import { UI } from './ui.js';
import { t } from './utils.js';

function factRow(label, value, mono) {
  const row = document.createElement('div');
  const dt = document.createElement('dt');
  dt.textContent = label;
  const dd = document.createElement('dd');
  dd.textContent = value;
  if (mono) dd.className = 'mono';
  row.append(dt, dd);
  return row;
}

/**
 * @param {HTMLElement} row a [data-payment-id] row inside [data-panel-payments]
 * @returns {Promise<string|null>} 'YYYY-MM-DD', null when cancelled
 */
export function askReceivedDate(row) {
  const section = row.closest('[data-panel-payments]');
  const today = section.dataset.today;
  const textOf = sel => (row.querySelector(sel)?.textContent || '').trim();

  const form = document.createElement('form');
  form.className = 'crm-receipt';
  form.noValidate = true;
  const facts = document.createElement('dl');
  facts.className = 'crm-receipt__facts';
  facts.append(
    factRow(t('js.crm_panel.receipt_amount'), textOf('[data-payment-amount]'), true),
    factRow(t('js.crm_panel.receipt_project'), section.dataset.projectName),
    factRow(t('js.crm_panel.receipt_payment'), textOf('[data-payment-label]')),
  );
  const field = document.createElement('label');
  field.className = 'crm-receipt__field';
  const caption = document.createElement('span');
  caption.className = 'field__label';
  caption.textContent = t('js.crm_panel.receipt_date');
  const input = document.createElement('input');
  input.className = 'input';
  input.type = 'date';
  input.required = true;
  input.max = today;
  input.value = today;
  input.setAttribute('aria-describedby', 'crm-receipt-error');
  field.append(caption, input);
  const error = document.createElement('p');
  error.className = 'crm-receipt__error';
  error.id = 'crm-receipt-error';
  error.setAttribute('role', 'alert');
  error.hidden = true;
  const note = document.createElement('p');
  note.className = 'crm-receipt__note';
  note.textContent = t('js.crm_panel.receipt_text');
  form.append(facts, field, error, note);

  return new Promise(resolve => {
    const submit = close => {
      const problem = !input.value ? 'js.crm_panel.receipt_date_invalid'
        : input.value > today ? 'js.crm_panel.receipt_date_future' : '';
      error.textContent = problem ? t(problem) : '';
      error.hidden = !problem;
      input.setAttribute('aria-invalid', problem ? 'true' : 'false');
      if (problem) { input.focus(); return; }
      close();
      resolve(input.value);
    };
    const modal = UI.modal({
      title: t('js.crm_panel.receipt_title'),
      body: form,
      actions: [
        { label: t('js.crm_panel.receipt_cancel'), variant: 'btn--ghost', onClick: close => { close(); resolve(null); } },
        { label: t('js.crm_panel.receipt_confirm'), variant: 'btn--primary', onClick: submit },
      ],
    });
    form.addEventListener('submit', e => { e.preventDefault(); submit(modal.close); });
    setTimeout(() => input.focus(), 0); // after UI.modal's own focus on the close button
  });
}
