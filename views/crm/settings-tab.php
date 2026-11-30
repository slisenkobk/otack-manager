<?php
// Settings → Pipeline tab. Inputs: $stages (rows + project_count), $types, $phases.
$blankStage = ['id' => 0, 'name' => '', 'color' => '#8B7C68', 'phase' => 'lead', 'project_count' => 0];
$blankType  = ['id' => 0, 'name' => ''];
?>
<div class="crm-settings" data-crm-settings data-count-label="<?= e(t('crm_settings.projects_count', ['n' => ':n'])) ?>">

  <section class="brief brief--wide crm-section" data-section="stages">
    <h2 class="crm-section__title"><?= e(t('crm_settings.stages_title')) ?></h2>
    <p class="muted crm-section__hint"><?= e(t('crm_settings.stages_hint')) ?></p>

    <ul class="crm-list" data-list data-endpoint="/api/admin/crm/stages"<?= $stages ? '' : ' hidden' ?>>
      <?php foreach ($stages as $stage) { require __DIR__ . '/settings-row-stage.php'; } ?>
    </ul>
    <div class="empty-state crm-settings__empty" data-empty<?= $stages ? ' hidden' : '' ?>>
      <p class="empty-state__text"><?= e(t('crm_settings.empty_stages')) ?></p>
      <button type="button" class="btn btn--secondary btn--sm" data-focus-add><?= e(t('crm_settings.empty_stages_action')) ?></button>
    </div>

    <form class="crm-add" data-add novalidate>
      <input class="input crm-add__name" type="text" name="name" maxlength="120" required
             placeholder="<?= e(t('crm_settings.new_stage_placeholder')) ?>" aria-label="<?= e(t('crm_settings.new_stage_placeholder')) ?>">
      <select class="input crm-add__phase" name="phase" aria-label="<?= e(t('crm_settings.stage_phase')) ?>">
        <?php foreach ($phases as $code => $label): ?>
          <option value="<?= e($code) ?>"><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn--primary crm-add__btn"><?= e(t('crm_settings.add_stage')) ?></button>
    </form>
  </section>

  <section class="brief brief--wide crm-section" data-section="types">
    <h2 class="crm-section__title"><?= e(t('crm_settings.types_title')) ?></h2>

    <ul class="crm-list" data-list data-endpoint="/api/admin/crm/types"<?= $types ? '' : ' hidden' ?>>
      <?php foreach ($types as $type) { require __DIR__ . '/settings-row-type.php'; } ?>
    </ul>
    <div class="empty-state crm-settings__empty" data-empty<?= $types ? ' hidden' : '' ?>>
      <p class="empty-state__text"><?= e(t('crm_settings.empty_types')) ?></p>
      <button type="button" class="btn btn--secondary btn--sm" data-focus-add><?= e(t('crm_settings.empty_types_action')) ?></button>
    </div>

    <form class="crm-add" data-add novalidate>
      <input class="input crm-add__name" type="text" name="name" maxlength="120" required
             placeholder="<?= e(t('crm_settings.new_type_placeholder')) ?>" aria-label="<?= e(t('crm_settings.new_type_placeholder')) ?>">
      <button type="submit" class="btn btn--primary crm-add__btn"><?= e(t('crm_settings.add_type')) ?></button>
    </form>
  </section>

  <template data-tpl="stages"><?php $stage = $blankStage; require __DIR__ . '/settings-row-stage.php'; ?></template>
  <template data-tpl="types"><?php $type = $blankType; require __DIR__ . '/settings-row-type.php'; ?></template>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/crm-settings.js')) ?>"></script>
