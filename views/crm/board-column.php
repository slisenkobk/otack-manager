<?php
// One stage column. Inputs: $col (CrmProjectQuery::board() entry), $money, $locale, $active (bool: shown on phones).
$st = $col['stage'];
$parked = in_array($st['phase'], ['lost', 'on_hold'], true);
$sid = (int)$st['id'];
?>
<section class="crm-col<?= $parked ? ' crm-col--parked' : '' ?><?= $active ? ' is-active' : '' ?>" data-col
         data-stage-id="<?= $sid ?>" data-phase="<?= e($st['phase']) ?>" aria-labelledby="crm-col-<?= $sid ?>">
  <header class="crm-col__head">
    <span class="crm-col__dot" data-bg="<?= e($st['color']) ?>" aria-hidden="true"></span>
    <h2 class="crm-col__name" id="crm-col-<?= $sid ?>" data-name><?= e($st['name']) ?></h2>
    <span class="crm-col__meta">
      <span class="crm-col__n mono" data-count aria-label="<?= e(t('crm_board.count_label', ['n' => (string)$col['total']])) ?>"><?= (int)$col['total'] ?></span>
      <?php if ($money): ?><span class="crm-col__sums mono" data-sums><?php
        foreach (\App\Service\CrmMoney::formatMap($col['sums'] ?? [], $locale) as $line): ?><span class="crm-col__sum"><?= e($line) ?></span><?php endforeach;
      ?></span><?php endif; ?>
    </span>
  </header>
  <ul class="crm-col__list" data-list>
    <?php foreach ($col['cards'] as $card) { require __DIR__ . '/board-card.php'; } ?>
    <li class="crm-col__empty" data-empty<?= $col['cards'] ? ' hidden' : '' ?>>
      <p class="crm-col__empty-text"><?= e(t('crm_board.empty_column')) ?></p>
      <button type="button" class="btn btn--secondary btn--sm crm-col__add" data-add-here><?= e(t('crm_board.add_here')) ?></button>
    </li>
  </ul>
  <button type="button" class="btn btn--ghost crm-col__more" data-more data-offset="<?= count($col['cards']) ?>"<?= $col['has_more'] ? '' : ' hidden' ?>><?= e(t('crm_board.show_more')) ?></button>
</section>
