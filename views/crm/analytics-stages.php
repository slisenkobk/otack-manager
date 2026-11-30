<?php
// Average time per stage card. Inputs: $d.
$rows = $d['stages'];
$max = $rows ? max(0.1, ...array_map(fn($r) => $r['days'], $rows)) : 0.1;
?>
<section class="crm-an__card" aria-labelledby="crm-an-stage">
  <h2 class="crm-an__h" id="crm-an-stage"><?= e(t('crm.analytics.stage_title')) ?></h2>
  <?php if (!$rows): ?>
    <p class="crm-an__empty"><?= e(t('crm.analytics.empty')) ?></p>
    <p class="crm-an__need"><?= e(t('crm.analytics.stage_need')) ?></p>
  <?php else: ?>
    <ul class="crm-an__bars">
      <?php foreach ($rows as $r): $txt = t('crm.analytics.stage_days', ['days' => number_format($r['days'], 1)]) . ' · ' . t('crm.analytics.stage_n', ['n' => $r['n']]); ?>
        <li class="crm-an__bar" aria-label="<?= e($r['name'] . ': ' . $txt) ?>">
          <span class="crm-an__bar-name"><?= e($r['name']) ?></span>
          <span class="crm-an__track" aria-hidden="true"><span class="crm-an__fill crm-an__fill--time" <?= inline_style('width:' . round($r['days'] / $max * 100, 2) . '%') ?>></span></span>
          <span class="crm-an__bar-val mono"><?= e($txt) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
