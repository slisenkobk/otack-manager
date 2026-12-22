<?php
/** Reminder rows by group: the widget and "show more" share it. @var array $reminders */
$groupLabels = [
    'overdue' => t('crm.dashboard.group.overdue'),
    'today'   => t('crm.dashboard.group.today'),
    'week'    => t('crm.dashboard.group.week'),
];
$icons = ['overdue' => 'fa-triangle-exclamation', 'today' => 'fa-clock', 'upcoming' => 'fa-calendar'];
?>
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
