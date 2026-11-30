<?php
// Revenue by month card, one chart per currency (D1: never summed). Inputs: $d, $locale.
use App\Service\CrmAnalytics;
use App\Service\CrmMoney;
$rev = $d['revenue'];
?>
<section class="crm-an__card crm-an__card--wide" aria-labelledby="crm-an-rev">
  <h2 class="crm-an__h" id="crm-an-rev"><?= e(t('crm.analytics.rev_title')) ?></h2>
  <?php if (!$rev): ?>
    <p class="crm-an__empty"><?= e(t('crm.analytics.empty')) ?></p>
    <p class="crm-an__need"><?= e(t('crm.analytics.rev_need')) ?></p>
  <?php else: ?>
    <p class="crm-an__legend">
      <span class="crm-an__key"><span class="crm-an__swatch crm-an__swatch--received" aria-hidden="true"></span><?= e(t('crm.analytics.rev_received')) ?></span>
      <span class="crm-an__key"><span class="crm-an__swatch crm-an__swatch--expected" aria-hidden="true"></span><?= e(t('crm.analytics.rev_expected')) ?></span>
    </p>
    <div class="crm-an__rev-set">
    <?php foreach ($rev as $cur => $rows):
        $max = max(1, ...array_map(fn($r) => max($r['received'], $r['expected']), $rows)); ?>
      <div class="crm-an__rev">
        <h3 class="crm-an__sub"><?= e($cur) ?> <span class="crm-an__scale"><?= e(t('crm.analytics.rev_scale', ['max' => CrmMoney::format($max, $cur, $locale)])) ?></span></h3>
        <div class="crm-an__mhead" aria-hidden="true"><span></span><span class="crm-an__mv"><?= e(t('crm.analytics.rev_received')) ?></span><span class="crm-an__mv"><?= e(t('crm.analytics.rev_expected')) ?></span></div>
        <ul class="crm-an__months">
          <?php foreach ($rows as $r):
              $rf = CrmMoney::format($r['received'], $cur, $locale); $ef = CrmMoney::format($r['expected'], $cur, $locale);
              $lbl = CrmAnalytics::monthLabel($r['month'], $locale); ?>
            <li class="crm-an__month" tabindex="0" title="<?= e($lbl . ' · ' . $rf . ' / ' . $ef) ?>"
                aria-label="<?= e(t('crm.analytics.rev_row_aria', ['month' => $lbl, 'received' => $rf, 'expected' => $ef])) ?>">
              <span class="crm-an__mo"><?= e($lbl) ?></span>
              <span class="crm-an__mv mono<?= $r['received'] === 0 ? ' is-none' : '' ?>" aria-hidden="true"><?= $r['received'] === 0 ? '—' : e($rf) ?></span>
              <span class="crm-an__mv mono<?= $r['expected'] === 0 ? ' is-none' : '' ?>" aria-hidden="true"><?= $r['expected'] === 0 ? '—' : e($ef) ?></span>
              <span class="crm-an__duo" aria-hidden="true">
                <?php if ($r['received'] !== 0): ?><span class="crm-an__fill crm-an__fill--received" <?= inline_style('width:' . round($r['received'] / $max * 100, 2) . '%') ?>></span><?php endif; ?>
                <?php if ($r['expected'] !== 0): ?><span class="crm-an__fill crm-an__fill--expected" <?= inline_style('width:' . round($r['expected'] / $max * 100, 2) . '%') ?>></span><?php endif; ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
        <details class="crm-an__details">
          <summary><?= e(t('crm.analytics.show_table')) ?></summary>
          <table class="crm-an__table">
            <thead><tr><th scope="col"><?= e(t('crm.analytics.col_month')) ?></th><th scope="col"><?= e(t('crm.analytics.rev_received')) ?></th><th scope="col"><?= e(t('crm.analytics.rev_expected')) ?></th></tr></thead>
            <tbody>
              <?php foreach ($rows as $r): ?>
                <tr><th scope="row"><?= e(CrmAnalytics::monthLabel($r['month'], $locale)) ?></th><td class="mono"><?= e(CrmMoney::format($r['received'], $cur, $locale)) ?></td><td class="mono"><?= e(CrmMoney::format($r['expected'], $cur, $locale)) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </details>
      </div>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
