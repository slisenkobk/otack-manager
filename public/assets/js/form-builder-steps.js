// Step cards of a staged form or a quiz.

import { UI } from './ui.js';
import { t } from './utils.js';
import { h, icon, iconButton, fieldCard, plainName } from './form-builder-fields.js';

export function stepCard(ctx, step, number) {
  const { state } = ctx;
  const id = 'fb-' + step.id;
  const focus = part => 's:' + step.id + ':' + part;
  const name = t('js.form_builder.step_title').replace(':n', number);

  const title = h('input', {
    id: id + '-title', className: 'input step-card__title', type: 'text', value: step.title,
    maxlength: 200, 'aria-label': name, 'data-focus': focus('title'),
  });
  title.addEventListener('input', () => { step.title = title.value; });

  const head = h('div', { className: 'step-card__head' },
    h('span', { className: 'step-card__num' }, t('js.form_builder.step_num').replace(':n', number)),
    title);
  const hint = h('p', { className: 'step-card__hint' });

  if (step.contact) {
    head.appendChild(h('span', { className: 'step-card__badge' }, t('js.form_builder.contact_badge')));
    hint.textContent = t('js.form_builder.contact_hint');
  } else {
    const box = h('input', { type: 'checkbox', checked: step.required, 'data-focus': focus('required') });
    const setHint = () => {
      // The mockups explain a required step on the quiz only.
      hint.textContent = !step.required ? t('js.form_builder.step_optional_hint')
        : state.kind === 'quiz' ? t('js.form_builder.step_required_hint') : '';
      hint.hidden = !hint.textContent;
    };
    box.addEventListener('change', () => { step.required = box.checked; setHint(); });
    setHint();
    const move = dir => { state.moveStep(step, dir); ctx.render(); };
    head.append(
      h('label', { className: 'switch-line' },
        h('span', { className: 'toggle' }, box, h('span', { className: 'toggle__track' })),
        h('span', { className: 'switch-line__text' }, t('js.form_builder.step_required'))),
      h('div', { className: 'step-card__ctrl' },
        iconButton('fa-arrow-up', t('js.form_builder.step_up'), focus('up'), () => move(-1), { disabled: !state.canMoveStep(step, -1) }),
        iconButton('fa-arrow-down', t('js.form_builder.step_down'), focus('down'), () => move(1), { disabled: !state.canMoveStep(step, 1) }),
        iconButton('fa-trash', t('js.form_builder.step_delete'), focus('delete'), () => removeStep(ctx, step), { danger: true })));
  }

  const list = h('div', { className: 'fields-list', 'data-step-id': step.id },
    ...state.stepFields(step.id).map((f, i) => fieldCard(ctx, f, i + 1)));

  const note = h('textarea', {
    id: id + '-note', className: 'textarea', rows: 2, maxlength: 1000, value: step.note,
    placeholder: t('js.form_builder.step_note_placeholder'), 'data-focus': focus('note'),
  });
  note.addEventListener('input', () => { step.note = note.value; });

  const card = h('div', { className: 'step-card' + (step.contact ? ' step-card--contact' : ''), 'data-step-card': step.id },
    head, hint, list,
    h('div', { className: 'field-card__options step-card__note' },
      h('label', { for: note.id }, t('js.form_builder.step_note')), note));

  if (!step.contact) {
    const add = h('button', { type: 'button', className: 'btn btn--secondary step-card__add', 'data-focus': focus('add') },
      icon('fa-plus'), ' ' + t('js.form_builder.add_field'));
    add.addEventListener('click', () => ctx.addField(step.id));
    card.appendChild(add);
  }
  return card;
}

async function removeStep(ctx, step) {
  const count = ctx.state.stepFields(step.id).length;
  if (count) {
    const message = t('js.form_builder.step_delete_confirm')
      .replace(':name', () => plainName(step.title) || step.id)
      .replace(':count', count);
    if (!await UI.confirm(message, { danger: true, confirmLabel: t('js.form_builder.step_delete') })) return;
  }
  ctx.state.removeStep(step);
  ctx.prune();
  ctx.render();
}
