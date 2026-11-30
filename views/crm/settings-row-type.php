<?php
// Inputs: $type (id, name). Also rendered blank inside <template> for new types.
$tid = (int)($type['id'] ?? 0);
?>
<li class="crm-row crm-row--type" data-row data-id="<?= $tid ?>">
  <button type="button" class="crm-row__handle" data-handle tabindex="-1" aria-label="<?= e(t('crm_settings.drag')) ?>">
    <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
  </button>
  <input class="input crm-row__name" type="text" maxlength="120" value="<?= e($type['name'] ?? '') ?>"
         data-name data-original="<?= e($type['name'] ?? '') ?>" aria-label="<?= e(t('crm_settings.type_name')) ?>">
  <span class="crm-row__move">
    <button type="button" class="btn btn--ghost crm-row__btn" data-move="-1" aria-label="<?= e(t('crm_settings.move_up')) ?>">
      <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
    </button>
    <button type="button" class="btn btn--ghost crm-row__btn" data-move="1" aria-label="<?= e(t('crm_settings.move_down')) ?>">
      <i class="fa-solid fa-arrow-down" aria-hidden="true"></i>
    </button>
  </span>
  <button type="button" class="btn btn--danger crm-row__btn crm-row__delete" data-delete aria-label="<?= e(t('crm_settings.delete_type')) ?>">
    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
  </button>
</li>
