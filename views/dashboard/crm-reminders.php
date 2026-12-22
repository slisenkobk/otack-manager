<?php
/** @var array $reminders  CrmDashboardReminders::forViewer() result */
$groupLabels = [
    'overdue' => t('crm.dashboard.group.overdue'),
    'today'   => t('crm.dashboard.group.today'),
    'week'    => t('crm.dashboard.group.week'),
];
?>
<section class="mb-16 crm-dash" data-crm-dashboard
         data-msg-done="<?= e(t('crm.dashboard.done_toast')) ?>"
         data-msg-empty="<?= e(t('crm.dashboard.empty')) ?>">
  <div class="section-head">
    <div class="title"><?= e(t('crm.dashboard.title')) ?></div>
    <div class="rule"></div>
    <div class="section-head__actions">
      <?php foreach ($reminders['counts'] as $key => $count): if (!$count) continue; ?>
        <div class="meta" data-crm-dash-count="<?= e($key) ?>"><?= e($groupLabels[$key]) ?> <span><?= (int)$count ?></span></div>
      <?php endforeach; ?>
      <a class="meta" href="/crm"><?= e(t('crm.dashboard.open_pipeline')) ?> <span class="arr">&#8594;</span></a>
    </div>
  </div>
  <?php if ($reminders['shown'] === 0): ?>
    <div class="empty-state" data-crm-dash-empty>
      <span class="empty-state__tag"><?= e(app_name()) ?></span>
      <p class="empty-state__text"><?= e(t('crm.dashboard.empty')) ?> <a href="/crm"><?= e(t('crm.dashboard.open_pipeline')) ?></a></p>
    </div>
  <?php else: ?>
    <div class="crm-dash__groups">
      <?php require __DIR__ . '/crm-reminder-groups.php'; ?>
    </div>
    <?php if (($more = array_sum($reminders['counts']) - $reminders['shown']) > 0): ?>
      <div class="activity-load-more" data-crm-dash-more>
        <button type="button" class="btn btn--secondary"><?= e(t('common.show_more', ['n' => (int)$more])) ?></button>
      </div>
    <?php endif; ?>
    <?php if ($reminders['later'] > 0): ?>
      <p class="crm-dash__later"><?= e(t('crm.dashboard.later', ['n' => (int)$reminders['later']])) ?></p>
    <?php endif; ?>
    <div class="empty-state" data-crm-dash-empty hidden>
      <span class="empty-state__tag"><?= e(app_name()) ?></span>
      <p class="empty-state__text"><?= e(t('crm.dashboard.empty')) ?> <a href="/crm"><?= e(t('crm.dashboard.open_pipeline')) ?></a></p>
    </div>
  <?php endif; ?>
</section>
<script type="module" src="<?= e(asset_url('/assets/js/crm-dashboard.js')) ?>"></script>
