<?php
// Average won deal + outcome counts cards. Inputs: $d, $locale.
use App\Service\CrmMoney;
$o = $d['outcomes'];
?>
<section class="crm-an__card" aria-labelledby="crm-an-won">
  <h2 class="crm-an__h" id="crm-an-won"><?= e(t('crm.analytics.won_title')) ?></h2>
  <?php if (!$d['won']): ?>
    <p class="crm-an__empty"><?= e(t('crm.analytics.empty')) ?></p>
    <p class="crm-an__need"><?= e(t('crm.analytics.won_need')) ?></p>
  <?php else: ?>
    <ul class="crm-an__stats">
      <?php foreach ($d['won'] as $w): ?>
        <li class="crm-an__stat"><span class="crm-an__big mono"><?= e(CrmMoney::format($w['avg_minor'], $w['currency'], $locale)) ?></span>
          <span class="crm-an__note"><?= e(t('crm.analytics.won_count', ['n' => $w['count']])) ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<section class="crm-an__card" aria-labelledby="crm-an-out">
  <h2 class="crm-an__h" id="crm-an-out"><?= e(t('crm.analytics.out_title')) ?></h2>
  <?php if ($o['total'] === 0): ?>
    <p class="crm-an__empty"><?= e(t('crm.analytics.empty')) ?></p>
    <p class="crm-an__need"><?= e(t('crm.analytics.out_need')) ?></p>
  <?php else: ?>
    <ul class="crm-an__stats crm-an__stats--row">
      <?php foreach (['won' => t('crm.analytics.out_won'), 'lost' => t('crm.analytics.out_lost'), 'on_hold' => t('crm.analytics.out_hold')] as $k => $label): ?>
        <li class="crm-an__stat"><span class="crm-an__big mono"><?= (int)$o[$k] ?></span><span class="crm-an__note"><?= e($label) ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
