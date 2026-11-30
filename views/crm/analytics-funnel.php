<?php
// Conversion funnel card. Inputs: $d, $barColor.
$f = $d['funnel'];
?>
<section class="crm-an__card" aria-labelledby="crm-an-funnel">
  <h2 class="crm-an__h" id="crm-an-funnel"><?= e(t('crm.analytics.funnel_title')) ?></h2>
  <?php if ($f['entered'] === 0): ?>
    <p class="crm-an__empty"><?= e(t('crm.analytics.empty')) ?></p>
    <p class="crm-an__need"><?= e(t('crm.analytics.funnel_need')) ?></p>
  <?php else: ?>
    <p class="crm-an__need"><?= e(t('crm.analytics.funnel_hint')) ?> <?= e(t('crm.analytics.funnel_entered', ['n' => $f['entered']])) ?></p>
    <ol class="crm-an__bars">
      <?php foreach ($f['steps'] as $s): ?>
        <li class="crm-an__bar" aria-label="<?= e($s['name'] . ': ' . $s['count'] . ' (' . number_format($s['pct'], 1) . '%)') ?>">
          <span class="crm-an__bar-name"><?= e($s['name']) ?></span>
          <span class="crm-an__track" aria-hidden="true"><span class="crm-an__fill" <?= inline_style('width:' . $s['pct'] . '%;background:' . $barColor($s['color'])) ?>></span></span>
          <span class="crm-an__bar-val mono"><?= (int)$s['count'] ?> · <?= e(number_format($s['pct'], 1)) ?>%</span>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</section>
