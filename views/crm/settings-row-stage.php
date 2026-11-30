<?php
// Inputs: $stage (row + project_count), $phases (code => label). Also rendered
// with a blank row inside <template> — JS clones it for new stages.
$sid = (int)($stage['id'] ?? 0);
$phase = (string)($stage['phase'] ?? 'lead');
$count = (int)($stage['project_count'] ?? 0);
?>
<li class="crm-row" data-row data-id="<?= $sid ?>">
  <button type="button" class="crm-row__handle" data-handle tabindex="-1" aria-label="<?= e(t('crm_settings.drag')) ?>">
    <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
  </button>
  <label class="color-swatch crm-row__swatch" data-bg="<?= e($stage['color'] ?? '#8B7C68') ?>">
    <input type="color" value="<?= e($stage['color'] ?? '#8B7C68') ?>" data-color aria-label="<?= e(t('crm_settings.stage_color')) ?>">
  </label>
  <input class="input crm-row__name" type="text" maxlength="120" value="<?= e($stage['name'] ?? '') ?>"
         data-name data-original="<?= e($stage['name'] ?? '') ?>" aria-label="<?= e(t('crm_settings.stage_name')) ?>">
  <select class="input crm-row__phase" data-phase aria-label="<?= e(t('crm_settings.stage_phase')) ?>">
    <?php foreach ($phases as $code => $label): ?>
      <option value="<?= e($code) ?>"<?= $code === $phase ? ' selected' : '' ?>><?= e($label) ?></option>
    <?php endforeach; ?>
  </select>
  <span class="crm-row__count mono" data-count aria-label="<?= e(t('crm_settings.projects_count', ['n' => (string)$count])) ?>">
    <i class="fa-solid fa-folder" aria-hidden="true"></i> <span data-count-n><?= $count ?></span>
  </span>
  <span class="crm-row__move">
    <button type="button" class="btn btn--ghost crm-row__btn" data-move="-1" aria-label="<?= e(t('crm_settings.move_up')) ?>">
      <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
    </button>
    <button type="button" class="btn btn--ghost crm-row__btn" data-move="1" aria-label="<?= e(t('crm_settings.move_down')) ?>">
      <i class="fa-solid fa-arrow-down" aria-hidden="true"></i>
    </button>
  </span>
  <button type="button" class="btn btn--danger crm-row__btn crm-row__delete" data-delete aria-label="<?= e(t('crm_settings.delete_stage')) ?>">
    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
  </button>
</li>
