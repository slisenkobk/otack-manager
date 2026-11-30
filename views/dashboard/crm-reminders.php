<?php
/** @var array $reminders  CrmDashboardReminders::forViewer() result */
$groupLabels = [
    'overdue' => t('crm.dashboard.group.overdue'),
    'today'   => t('crm.dashboard.group.today'),
    'week'    => t('crm.dashboard.group.week'),
];
$icons = ['overdue' => 'fa-triangle-exclamation', 'today' => 'fa-clock', 'upcoming' => 'fa-calendar'];
?>
<section class="mb-16 crm-dash" data-crm-dashboard
         data-msg-done="<?= e(t('crm.dashboard.done_toast')) ?>"
         data-msg-empty="<?= e(t('crm.dashboard.empty')) ?>">
  <div class="section-head">
    <div class="title"><?= e(t('crm.dashboard.title')) ?></div>
    <div class="rule"></div>
    <div class="section-head__actions">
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
      <?php foreach ($reminders['groups'] as $key => $rows): if (!$rows) continue; ?>
        <div class="crm-dash__group" data-crm-dash-group="<?= e($key) ?>">
          <div class="crm-dash__group-title sr-only"><?= e($groupLabels[$key]) ?></div>
          <ul class="crm-dash__list">
            <?php foreach ($rows as $r):
                $due = (string)$r['due_date'];
                $when = match ($r['urgency']) {
                    'overdue' => t('crm_board.overdue', ['n' => (string)$r['days']]),
                    'today'   => t('crm_board.today'),
                    default   => substr($due, 0, 4) === date('Y') ? date('d.m', strtotime($due)) : date('d.m.Y', strtotime($due)),
                };
            ?>
              <li class="crm-dash__row crm-urgency crm-urgency--<?= e($r['urgency']) ?>" data-reminder-id="<?= (int)$r['id'] ?>">
                <i class="fa-solid <?= e($icons[$r['urgency']]) ?>" aria-hidden="true"></i>
                <span class="crm-urgency__when"><?= e($when) ?></span>
                <span class="crm-dash__body">
                  <span class="crm-dash__text"><?= e((string)$r['text']) ?></span>
                  <span class="crm-dash__meta">
                    <a class="crm-dash__project" href="/crm?project=<?= (int)$r['project_id'] ?>"><?= e((string)$r['project_name']) ?></a>
                    <?php if (($r['client_name'] ?? '') !== ''): ?><span class="crm-dash__client"><?= e((string)$r['client_name']) ?></span><?php endif; ?>
                  </span>
                </span>
                <button type="button" class="btn btn--secondary crm-dash__done" data-crm-dash-done><?= e(t('crm.dashboard.done')) ?></button>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
    </div>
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
