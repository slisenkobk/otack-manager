<?php
// Pipeline analytics page body (C7, admin only). Inputs: $d = CrmAnalytics::build() result, $locale, $extra (query params to keep).
$view = 'analytics';
$money = true;
$periods = ['month' => t('crm.analytics.period_month'), 'quarter' => t('crm.analytics.period_quarter'), 'year' => t('crm.analytics.period_year'), 'all' => t('crm.analytics.period_all')];
$barColor = fn(string $c): string => preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) ? $c : 'var(--accent)';
?>
<div class="crm-board-page crm-an" data-crm-analytics>
  <div class="crm-bar">
    <div class="crm-bar__actions">
      <a class="btn btn--secondary" href="/crm?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_board.new_project')) ?></a>
      <?php require __DIR__ . '/view-switch.php'; ?>
      <nav class="crm-viewsw crm-an__period" aria-label="<?= e(t('crm.analytics.period_aria')) ?>">
        <?php foreach ($periods as $key => $label): ?>
          <a class="crm-viewsw__opt<?= $d['period'] === $key ? ' is-active' : '' ?>" href="<?= e('/crm?' . http_build_query(['view' => 'analytics', 'period' => $key] + $extra)) ?>"<?= $d['period'] === $key ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
  </div>

  <div class="crm-an__grid">
    <?php require __DIR__ . '/analytics-awaiting.php'; ?>
    <?php require __DIR__ . '/analytics-funnel.php'; ?>
    <?php require __DIR__ . '/analytics-stages.php'; ?>
    <?php require __DIR__ . '/analytics-revenue.php'; ?>
    <?php require __DIR__ . '/analytics-deals.php'; ?>
  </div>
</div>
