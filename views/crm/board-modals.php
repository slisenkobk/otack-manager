<?php
// Modal bodies cloned by crm-board.js (UI.modal). Inputs: $stages, $types, $clients, $owners, $currencies, $money.
$defaultStageId = (int)($stages[0]['id'] ?? 0);
foreach ($stages as $s) { if ($s['phase'] === 'lead') { $defaultStageId = (int)$s['id']; break; } }
?>
<template data-tpl="new-project">
  <form class="crm-form" novalidate>
    <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>
    <label class="crm-form__field crm-form__field--wide"><span class="field__label"><?= e(t('crm_board.form.name')) ?></span>
      <input class="input" type="text" name="name" maxlength="200" required autocomplete="off"></label>
    <div class="crm-form__field crm-form__field--wide">
      <label class="field__label" for="crm-f-client"><?= e(t('crm_board.form.client')) ?></label>
      <select class="input" id="crm-f-client" name="client_id" data-client-select>
        <option value=""><?= e(t('crm_board.form.client_none')) ?></option>
        <?php foreach ($clients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
        <option value="__new__"><?= e(t('crm_board.form.client_new')) ?></option>
      </select>
      <div class="crm-form__inline" data-client-new hidden>
        <input class="input" type="text" data-client-new-name maxlength="200" placeholder="<?= e(t('crm_board.form.client_new_name')) ?>" aria-label="<?= e(t('crm_board.form.client_new_name')) ?>">
        <button type="button" class="btn btn--secondary" data-client-create><?= e(t('crm_board.form.client_create')) ?></button>
      </div>
    </div>
    <label class="crm-form__field"><span class="field__label"><?= e(t('crm_board.form.type')) ?></span>
      <select class="input" name="type_id">
        <option value=""><?= e(t('crm_board.form.type_none')) ?></option>
        <?php foreach ($types as $ty): ?><option value="<?= (int)$ty['id'] ?>"><?= e($ty['name']) ?></option><?php endforeach; ?>
      </select></label>
    <label class="crm-form__field"><span class="field__label"><?= e(t('crm_board.form.stage')) ?></span>
      <select class="input" name="stage_id" data-stage-select>
        <?php foreach ($stages as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $defaultStageId ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select></label>
    <?php if ($money): ?>
      <label class="crm-form__field"><span class="field__label"><?= e(t('crm_board.form.amount')) ?></span>
        <input class="input" type="text" name="amount" inputmode="decimal" autocomplete="off"></label>
      <label class="crm-form__field"><span class="field__label"><?= e(t('crm_board.form.currency')) ?></span>
        <select class="input" name="currency">
          <?php foreach ($currencies as $cur): ?><option value="<?= e($cur) ?>"><?= e($cur) ?></option><?php endforeach; ?>
        </select></label>
    <?php endif; ?>
    <label class="crm-form__field crm-form__field--wide"><span class="field__label"><?= e(t('crm_board.form.owner')) ?></span>
      <select class="input" name="owner_id">
        <?php foreach ($owners as $o): ?><option value="<?= (int)$o['id'] ?>"<?= (int)$o['id'] === (int)($meId ?? 0) ? ' selected' : '' ?>><?= e($o['name']) ?></option><?php endforeach; ?>
      </select></label>
  </form>
</template>

<template data-tpl="existing">
  <form class="crm-form" novalidate>
    <button type="submit" hidden tabindex="-1" aria-hidden="true"></button>
    <label class="crm-form__field crm-form__field--wide"><span class="field__label"><?= e(t('crm_board.existing.search')) ?></span>
      <input class="input" type="search" data-candidate-search autocomplete="off"></label>
    <div class="crm-form__field crm-form__field--wide">
      <span><?= e(t('crm_board.existing.project')) ?></span>
      <div class="crm-pick" data-candidates role="radiogroup" aria-label="<?= e(t('crm_board.existing.project')) ?>"></div>
      <p class="crm-form__empty" data-candidates-empty hidden><?= e(t('crm_board.existing.empty')) ?></p>
    </div>
    <label class="crm-form__field crm-form__field--wide"><span class="field__label"><?= e(t('crm_board.form.stage')) ?></span>
      <select class="input" name="stage_id" data-stage-select>
        <?php foreach ($stages as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $defaultStageId ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select></label>
  </form>
</template>
