<?php
// Finance strip (A4, D1, D9). Input: $strip = CrmFinance::summary() (admin only — callers never render it otherwise),
// $locale. One line per currency, never summed across currencies.
use App\Service\CrmMoney;
$tiles = [
    ['active',              $strip['active'],              t('crm.finance.active'),          t('crm.finance.active.hint'), false],
    ['potential',           $strip['potential'],           t('crm.finance.potential'),       t('crm.finance.potential.hint'), false],
    ['awaiting_payment',    $strip['awaiting_payment'],    t('crm.finance.awaiting'),        t('crm.finance.awaiting.hint'), false],
    ['expected_this_month', $strip['expected_this_month'], t('crm.finance.expected_month'),  t('crm.finance.expected_month.hint'), false],
    ['expected_next_month', $strip['expected_next_month'], t('crm.finance.expected_next'),   t('crm.finance.expected_next.hint'), false],
    ['overdue',             $strip['overdue'],             t('crm.finance.overdue'),         t('crm.finance.overdue.hint'), true],
    ['received_this_month', $strip['received_this_month'], t('crm.finance.received'),        t('crm.finance.received.hint'), false],
];
$hold = $strip['on_hold'];
$holdSums = CrmMoney::formatMap($hold['sums'], $locale); // empty when no held project has a budget: no separator then
?>
<section class="crm-fin" aria-label="<?= e(t('crm.finance.title')) ?>" data-crm-finance>
  <div class="crm-fin__grid">
    <?php foreach ($tiles as [$key, $map, $label, $hint, $danger]): $lines = CrmMoney::formatMap($map, $locale); ?>
      <div class="crm-fin__tile<?= $danger && $lines ? ' crm-fin__tile--danger' : '' ?>" data-fin-tile="<?= e($key) ?>">
        <div class="crm-fin__head">
          <span class="crm-fin__label"><?= e($label) ?></span>
          <div class="crm-fin__hint">
          <button type="button" class="crm-fin__tip" data-tip aria-expanded="false" aria-controls="crm-fin-tip-<?= e($key) ?>"
                  aria-label="<?= e(t('crm.finance.tip_aria', ['name' => $label])) ?>">i</button>
          <p class="crm-fin__tiptext" id="crm-fin-tip-<?= e($key) ?>" role="status" hidden><?= e($hint) ?></p>
          </div>
        </div>
        <div class="crm-fin__vals mono">
          <?php if ($lines): foreach ($lines as $line): ?><span class="crm-fin__val"><?= e($line) ?></span><?php endforeach;
          else: ?><span class="crm-fin__val crm-fin__val--none">—</span><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ((int)$hold['count'] > 0): ?>
    <p class="crm-fin__hold"><?= e(tn('crm.finance.on_hold', (int)$hold['count']) . ($holdSums ? ' · ' . implode(', ', $holdSums) : '')) ?></p>
  <?php endif; ?>
</section>
<script type="module" src="<?= e(asset_url('/assets/js/crm-finance.js')) ?>"></script>
