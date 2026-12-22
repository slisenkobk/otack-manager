<?php
// Overview fields (blur-save, A9). Inputs from panel.php. One wrapper per field: data-panel-field="<name>"
// holding the control (data-panel-input) and an error slot (data-panel-error). Groups: project, client, money, reminders, links.
$f = fn(string $name) => \App\Service\CrmPanelRenderer::fieldLabel($name);
$none = t('crm.panel.none');
$opt = fn(array $rows, ?int $cur) => implode('', array_map(
    fn($r) => '<option value="' . (int)$r['id'] . '"' . ((int)$r['id'] === $cur ? ' selected' : '') . '>' . e((string)$r['name']) . '</option>', $rows));
$cid = isset($project['client_id']) ? (int)$project['client_id'] : null;
?>
<section class="crm-panel__group" data-panel-group="project">
  <h3 class="crm-panel__h"><?= e(t('crm.panel.group.project')) ?></h3>
  <div class="crm-panel__fields">
    <div class="crm-panel__field" data-panel-field="stage_id">
      <label class="crm-panel__label field__label" for="crm-pf-stage_id"><?= e(t('crm_board.form.stage')) ?></label>
      <select class="input" id="crm-pf-stage_id" name="stage_id" data-panel-input data-action="move">
        <?= $opt($stages, (int)$project['stage_id']) ?>
      </select>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
    <div class="crm-panel__field" data-panel-field="owner_id">
      <label class="crm-panel__label field__label" for="crm-pf-owner_id"><?= e($f('owner_id')) ?></label>
      <select class="input" id="crm-pf-owner_id" name="owner_id" data-panel-input>
        <option value=""><?= e($none) ?></option><?= $opt($owners, isset($project['owner_id']) ? (int)$project['owner_id'] : null) ?>
      </select>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
    <div class="crm-panel__field" data-panel-field="type_id">
      <label class="crm-panel__label field__label" for="crm-pf-type_id"><?= e($f('type_id')) ?></label>
      <select class="input" id="crm-pf-type_id" name="type_id" data-panel-input>
        <option value=""><?= e($none) ?></option><?= $opt($types, isset($project['type_id']) ? (int)$project['type_id'] : null) ?>
      </select>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
    <div class="crm-panel__field" data-panel-field="deadline">
      <label class="crm-panel__label field__label" for="crm-pf-deadline"><?= e($f('deadline')) ?></label>
      <input class="input" type="date" id="crm-pf-deadline" name="deadline" value="<?= e((string)($project['deadline'] ?? '')) ?>" data-panel-input>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
  </div>
</section>
<section class="crm-panel__group" data-panel-group="client">
  <h3 class="crm-panel__h"><?= e(t('crm.panel.group.client')) ?></h3>
  <div class="crm-panel__fields">
    <div class="crm-panel__field" data-panel-field="client_id">
      <label class="crm-panel__label field__label" for="crm-pf-client_id"><?= e($f('client_id')) ?></label>
      <select class="input" id="crm-pf-client_id" name="client_id" data-panel-input>
        <option value=""><?= e($none) ?></option><?= $opt($clients, $cid) ?>
      </select>
      <a class="crm-panel__open-link" href="/crm/clients/<?= (int)$cid ?>" data-open-client="<?= (int)$cid ?>"<?= $cid ? '' : ' hidden' ?>><?= e(t('crm.panel.open_client')) ?></a>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
    <div class="crm-panel__field" data-panel-field="contact_id">
      <label class="crm-panel__label field__label" for="crm-pf-contact_id"><?= e($f('contact_id')) ?></label>
      <select class="input" id="crm-pf-contact_id" name="contact_id" data-panel-input>
        <option value=""><?= e($none) ?></option><?= $opt($contacts, isset($project['contact_id']) ? (int)$project['contact_id'] : null) ?>
      </select>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
  </div>
</section>
<?php if ($money): ?>
<section class="crm-panel__group" data-panel-group="money">
  <h3 class="crm-panel__h"><?= e(t('crm.panel.group.money')) ?></h3>
  <div class="crm-panel__fields">
    <div class="crm-panel__field" data-panel-field="amount">
      <label class="crm-panel__label field__label" for="crm-pf-amount"><?= e($f('amount')) ?></label>
      <input class="input mono" type="text" inputmode="decimal" id="crm-pf-amount" name="amount" autocomplete="off"
             value="<?= (int)$project['amount_minor'] > 0 ? e(rtrim(rtrim(number_format((int)$project['amount_minor'] / 100, 2, '.', ''), '0'), '.')) : '' ?>" data-panel-input>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
    <div class="crm-panel__field" data-panel-field="currency">
      <label class="crm-panel__label field__label" for="crm-pf-currency"><?= e($f('currency')) ?></label>
      <select class="input" id="crm-pf-currency" name="currency" data-panel-input>
        <?php foreach ($currencies as $cur): ?><option value="<?= e($cur) ?>"<?= $cur === (string)$project['currency'] ? ' selected' : '' ?>><?= e($cur) ?></option><?php endforeach; ?>
      </select>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </div>
  </div>
  <div data-panel-section="payments"><?= $paymentsHtml ?></div>
</section>
<?php endif; ?>
<section class="crm-panel__group" data-panel-section="reminders"><?= $remindersHtml ?></section>
<section class="crm-panel__group" data-panel-group="links">
  <h3 class="crm-panel__h"><?= e(t('crm.panel.group.links')) ?></h3>
  <div class="crm-panel__fields">
    <?php foreach (\App\Repository\ProjectCrmRepository::URL_FIELDS as $k): ?>
      <div class="crm-panel__field crm-panel__field--url" data-panel-field="<?= e($k) ?>">
        <label class="crm-panel__label field__label" for="crm-pf-<?= e($k) ?>"><?= e($f($k)) ?></label>
        <input class="input" type="url" id="crm-pf-<?= e($k) ?>" name="<?= e($k) ?>" maxlength="500" placeholder="https://"
               value="<?= e((string)($project[$k] ?? '')) ?>" data-panel-input>
        <?php if (!empty($project[$k])): ?>
          <a class="crm-panel__open-link" href="<?= e((string)$project[$k]) ?>" target="_blank" rel="noopener" data-panel-link><?= e(t('crm.panel.open_link')) ?></a>
        <?php endif; ?>
        <span class="crm-panel__error" data-panel-error hidden></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>
