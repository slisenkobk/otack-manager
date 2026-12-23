// Field cards of the form builder, the «when to show» row, error messages and
// drag-and-drop. `ctx` is the FormBuilder: state, render(), prune(), notes.

import { UI } from './ui.js';
import { t, logSilent, loadSortable } from './utils.js';
import { OPTION_TYPES, optionList } from './form-builder-state.js';

const TYPES = [
  ['text',     t('js.form_builder.type_text')],
  ['textarea', t('js.form_builder.type_textarea')],
  ['email',    t('js.form_builder.type_email')],
  ['phone',    t('js.form_builder.type_phone')],
  ['number',   t('js.form_builder.type_number')],
  ['select',   t('js.form_builder.type_select')],
  ['radio',    t('js.form_builder.type_radio')],
  ['checkbox', t('js.form_builder.type_checkbox')],
];

/** Element builder; strings become text nodes, so data never turns into markup. */
export function h(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k.startsWith('data-') || k.startsWith('aria-') || k === 'for' || k === 'maxlength' || k === 'rows') node.setAttribute(k, v);
    else node[k] = v;
  }
  node.append(...children.filter(c => c !== null && c !== false));
  return node;
}

export const icon = name => h('i', { className: 'fa-solid ' + name, 'aria-hidden': 'true' });

export function iconButton(iconName, label, focusKey, onClick, { danger = false, disabled = false } = {}) {
  const b = h('button', {
    type: 'button', title: label, disabled, 'aria-label': label, 'data-focus': focusKey,
    className: 'field-card__btn' + (danger ? ' field-card__btn--danger' : ''),
  }, icon(iconName));
  b.addEventListener('click', onClick);
  return b;
}

export function showError(input, message) {
  clearError(input);
  input.classList.add('input--invalid');
  input.setAttribute('aria-invalid', 'true');
  const note = h('p', { className: 'field__error', role: 'alert' }, message);
  input.after(note);
  input.addEventListener('input', () => clearError(input), { once: true });
}

function clearError(input) {
  input.classList.remove('input--invalid');
  input.removeAttribute('aria-invalid');
  if (input.nextElementSibling?.classList.contains('field__error')) input.nextElementSibling.remove();
}

function select(focusKey, options, value, props = {}) {
  const sel = h('select', { className: 'input', 'data-focus': focusKey, ...props },
    ...options.map(([v, label]) => h('option', { value: v }, label)));
  sel.value = value;
  return sel;
}

/** A question or step name without link markup: `[text](https://…)` → `text`. */
export const plainName = text => text.replace(/\[(?=[^\S\r\n]*[^\[\]\s])([^\[\]\r\n]+)\]\(https?:\/\/[^\s<>"'()]+\)/gi, '$1').trim();

function cell(labelText, control) {
  return h('div', { className: 'field-card__cell' }, h('label', { for: control.id }, labelText), control);
}

export function fieldCard(ctx, f, number) {
  const { state } = ctx;
  const contact = state.isContact(f);
  const id = 'fb-' + f.uid;
  const focus = part => 'f:' + f.uid + ':' + part;

  const move = dir => { state.moveField(f, dir); ctx.prune(); ctx.render(); };
  const ctrl = h('div', { className: 'field-card__ctrl' },
    iconButton('fa-arrow-up', t('js.form_builder.field_up'), focus('up'), () => move(-1), { disabled: !state.canMove(f, -1) }),
    iconButton('fa-arrow-down', t('js.form_builder.field_down'), focus('down'), () => move(1), { disabled: !state.canMove(f, 1) }),
    contact ? null : iconButton('fa-trash', t('js.form_builder.field_delete'), focus('delete'), () => removeField(ctx, f), { danger: true }));
  const drag = h('span', { className: 'field-card__drag', title: t('js.form_builder.field_drag'), 'data-drag-handle': '' }, icon('fa-grip-vertical'));
  const head = h('div', { className: 'field-card__head' },
    h('div', { className: 'switch-line' }, drag, h('span', { className: 'field-card__tag' }, '#' + number)),
    ctrl);

  const label = h('input', { id: id + '-label', className: 'input', type: 'text', value: f.label, 'data-focus': focus('label'), 'data-field-label': '' });
  label.addEventListener('input', () => { f.label = label.value; ctx.refreshWhens(); });
  const key = h('input', { id: id + '-key', className: 'input', type: 'text', value: f.key, readOnly: contact, 'data-focus': focus('key') });
  key.addEventListener('change', () => { key.value = state.setKey(f, key.value); ctx.refreshWhens(); });
  const type = select(focus('type'), TYPES, f.type, { id: id + '-type', disabled: contact });
  type.addEventListener('change', () => { f.type = type.value; ctx.prune(); ctx.render(); });

  const locked = contact && f.key === 'email';
  const required = h('input', { type: 'checkbox', checked: f.required || locked, disabled: locked, 'data-focus': focus('required') });
  required.addEventListener('change', () => { f.required = required.checked; });

  const card = h('div', { className: 'field-card', 'data-uid': f.uid }, head,
    h('div', { className: 'field-card__body' },
      cell(t('js.form_builder.field_label'), label),
      cell(t('js.form_builder.field_key'), key),
      cell(t('js.form_builder.field_type'), type),
      h('label', { className: 'field-card__required' }, required, t('js.form_builder.field_required'))));

  if (OPTION_TYPES.includes(f.type)) {
    const ta = h('textarea', {
      id: id + '-options', className: 'textarea', rows: Math.max(3, f.options.length),
      value: f.options.join('\n'), 'data-focus': focus('options'),
    });
    // Renames are judged against the committed list, not against every keystroke.
    let committed = f.options;
    ta.addEventListener('input', () => { f.options = optionList(ta.value); });
    ta.addEventListener('change', () => {
      state.renameOptions(f, committed);
      committed = f.options;
      ctx.prune();
      ctx.refreshWhens();
    });
    card.appendChild(h('div', { className: 'field-card__options' },
      h('label', { for: ta.id }, t('js.form_builder.field_options')), ta));
  }

  const when = h('div', { 'data-when': f.uid });
  fillWhen(ctx, f, when);
  card.appendChild(when);
  return card;
}

/** Rebuilds a «when to show» row only if what it offers has changed. */
export function fillWhen(ctx, f, slot) {
  const sources = ctx.state.conditionSources(f);
  const note = ctx.notes.has(f.uid);
  const signature = JSON.stringify([sources.map(s => [s.key, s.label, s.options]), f.show_if || null, note, f.label]);
  if (slot.dataset.sig === signature) return;
  const active = slot.contains(document.activeElement) ? document.activeElement.dataset.focus : null;
  slot.dataset.sig = signature;
  slot.replaceChildren();
  if (!sources.length && !note) return;

  const box = h('div', { className: 'field-card__options field-when' });
  if (sources.length) {
    const id = 'fb-' + f.uid + '-when';
    const from = select('f:' + f.uid + ':when', [
      ['', t('js.form_builder.when_always')],
      ...sources.map(s => [s.key, t('js.form_builder.when_if').replace(':name', () => plainName(s.label) || s.key)]),
    ], f.show_if?.field || '', { id });
    const row = h('div', { className: 'field-when__row' }, from);
    const apply = option => {
      ctx.state.setCondition(f, from.value, option);
      ctx.notes.delete(f.uid);
      ctx.prune(); // a field with its own condition can no longer be a source
      ctx.refreshWhens();
    };
    from.addEventListener('change', () => apply(''));
    const source = sources.find(s => s.key === f.show_if?.field);
    if (source) {
      const option = select('f:' + f.uid + ':option', source.options.map(o => [o, o]), f.show_if.option,
        { 'aria-label': t('js.form_builder.when_option') });
      option.addEventListener('change', () => apply(option.value));
      row.appendChild(option);
    }
    box.append(h('label', { for: id }, t('js.form_builder.when_label')), row);
  }
  if (note) {
    box.appendChild(h('p', { className: 'field-when__note', role: 'status' },
      t('js.form_builder.when_reset').replace(':name', () => plainName(f.label) || f.key)));
  }
  slot.appendChild(box);
  if (active) slot.querySelector('[data-focus="' + active + '"]')?.focus({ preventScroll: true });
}

async function removeField(ctx, f) {
  const name = plainName(f.label);
  const message = name
    ? t('js.form_builder.field_delete_confirm').replace(':name', () => name)
    : t('js.form_builder.field_delete_empty');
  if (!await UI.confirm(message, { danger: true, confirmLabel: t('js.form_builder.field_delete') })) return;
  ctx.state.removeField(f);
  ctx.notes.delete(f.uid);
  ctx.prune();
  ctx.render();
}

/**
 * Drag-and-drop over every field list on the page. The contact step keeps its
 * fields and takes no others.
 */
export function makeSortable(ctx) {
  ctx.sortables.forEach(s => s.destroy());
  ctx.sortables = [];
  const generation = ++ctx.generation;
  loadSortable().then(Sortable => {
    if (generation !== ctx.generation) return; // a newer render attaches its own
    // One page: the container itself is the list. Staged: one list per step.
    const lists = ctx.state.staged ? [...ctx.list.querySelectorAll('.fields-list')] : [ctx.list];
    ctx.sortables = lists.map(list => {
      const closed = !!list.closest('.step-card--contact');
      return Sortable.create(list, {
        group: { name: 'form-fields', pull: !closed, put: !closed },
        handle: '[data-drag-handle]',
        animation: 150,
        ghostClass: 'field-card--ghost',
        chosenClass: 'field-card--dragging',
        onEnd: e => {
          const f = ctx.state.field(Number(e.item.dataset.uid));
          if (e.from === e.to && e.oldIndex === e.newIndex) return;
          ctx.state.placeField(f, e.to.dataset.stepId, e.newIndex);
          ctx.prune();
          ctx.render();
        },
      });
    });
  }).catch(e => logSilent(e, 'form-builder.loadSortable'));
}
