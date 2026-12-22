<?php
// Pipeline board page body. Inputs: $strip (finance summary, admin only), $extra (query params to keep), $columns, $stages, $money, $focus, $locale, $types, $clients, $owners, $currencies.
$activeId = (int)($stages[0]['id'] ?? 0);
foreach ($columns as $c) { if ($c['total'] > 0 && $c['stage']['phase'] !== 'lost' && $c['stage']['phase'] !== 'on_hold') { $activeId = (int)$c['stage']['id']; break; } }
?>
<div class="crm-board-page" data-crm-board data-focus="<?= (int)$focus ?>" data-money="<?= $money ? '1' : '0' ?>"
     data-count-forms="<?= e(json_encode(i18n_catalog()['crm_board.count_label'] ?? [], JSON_UNESCAPED_UNICODE)) ?>">
  <div class="crm-bar">
    <div class="crm-bar__actions">
      <button type="button" class="btn btn--secondary" data-new-project><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_board.new_project')) ?></button>
      <button type="button" class="btn btn--secondary" data-add-existing><?= e(t('crm_board.add_existing')) ?></button>
      <?php $view = 'board'; require __DIR__ . '/view-switch.php'; ?>
    </div>
    <label class="crm-switcher">
      <span class="crm-switcher__label"><?= e(t('crm_board.stage')) ?></span>
      <select class="input crm-switcher__select" data-switcher>
        <?php foreach ($columns as $c): ?>
          <option value="<?= (int)$c['stage']['id'] ?>"<?= (int)$c['stage']['id'] === $activeId ? ' selected' : '' ?>><?= e($c['stage']['name']) ?> (<?= (int)$c['total'] ?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>

  <?php if (!empty($strip)) { require __DIR__ . '/finance-strip.php'; } ?>

  <div class="crm-board" data-board>
    <?php $anyCards = array_sum(array_column($columns, 'total')) > 0; // all empty → no strips
    foreach ($columns as $col) { $active = (int)$col['stage']['id'] === $activeId; require __DIR__ . '/board-column.php'; } ?>
  </div>

  <?php require __DIR__ . '/board-modals.php'; ?>
</div>
<script type="module" src="<?= e(asset_url('/assets/js/crm-panel.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/crm-board.js')) ?>"></script>
