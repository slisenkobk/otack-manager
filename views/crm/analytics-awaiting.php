<?php
// "Approved, awaiting payment" card: the state now, one amount per currency (never summed). Inputs: $d, $locale.
use App\Service\CrmMoney;
$lines = CrmMoney::formatMap($d['awaiting'], $locale);
?>
<section class="crm-an__card crm-an__card--wide" aria-labelledby="crm-an-wait" data-an-awaiting>
  <h2 class="crm-an__h" id="crm-an-wait"><?= e(t('crm.finance.awaiting')) ?></h2>
  <?php if ($lines): ?>
    <ul class="crm-an__stats crm-paywait">
      <?php foreach ($lines as $line): ?><li class="crm-an__big mono"><?= e($line) ?></li><?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p class="crm-an__big">—</p>
  <?php endif; ?>
  <p class="crm-an__need"><?= e(t('crm.finance.awaiting.hint')) ?> <?= e(t('crm.analytics.awaiting_now')) ?></p>
</section>
