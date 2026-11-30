<?php
// Next action (A3) cell, same urgency anatomy as the board card. Input: $na (CrmProjectQuery::urgency() shape) or null.
if (!$na): ?>
  <span class="crm-card__none"><?= e(t('crm_board.next_none')) ?></span>
<?php else:
  $due = (string)$na['due_date'];
  $when = match ($na['urgency']) {
      'overdue' => t('crm_board.overdue', ['n' => (string)$na['days']]),
      'today'   => t('crm_board.today'),
      default   => substr($due, 0, 4) === date('Y') ? date('d.m', strtotime($due)) : date('d.m.Y', strtotime($due)),
  };
  $icon = ['overdue' => 'fa-triangle-exclamation', 'today' => 'fa-clock', 'upcoming' => 'fa-calendar'][$na['urgency']]; ?>
  <span class="crm-urgency crm-urgency--<?= e($na['urgency']) ?>" title="<?= e((string)$na['text']) ?>">
    <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i>
    <span class="crm-urgency__when"><?= e($when) ?></span>
    <span class="crm-urgency__text"><?= e((string)$na['text']) ?></span>
  </span>
<?php endif; ?>
