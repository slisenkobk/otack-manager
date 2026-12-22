<?php
// Reminders section (admin + manager; re-rendered after every reminder write).
// Inputs: $project, $open (earliest first, each with ['urgency' => CrmProjectQuery::urgency()]), $done (latest 10), $assignees, $meId, $today.
$d = fn(?string $iso) => $iso ? date('d.m.Y', strtotime($iso)) : '';
?>
<div class="crm-panel__block crm-panel__reminders" data-panel-reminders>
  <h3 class="crm-panel__h"><?= e(t('crm.panel.reminders.title')) ?></h3>
  <ul class="crm-panel__list" data-reminder-list>
    <?php foreach ($open as $r): $u = $r['urgency']; ?>
      <li class="crm-panel__reminder crm-urgency crm-urgency--<?= e($u['urgency']) ?>" data-reminder-id="<?= (int)$r['id'] ?>" data-urgency="<?= e($u['urgency']) ?>">
        <span class="crm-urgency__when"><?= e(match ($u['urgency']) {
            'overdue' => t('crm_board.overdue', ['n' => (string)$u['days']]),
            'today'   => t('crm_board.today'),
            default   => $d((string)$r['due_date']),
        }) ?></span>
        <span class="crm-urgency__text"><?= e((string)$r['text']) ?></span>
        <span class="crm-panel__reminder-who"><?= e((string)($r['user_name'] ?? '')) ?></span>
        <button type="button" class="btn btn--secondary btn--sm" data-action="reminder-done"><?= e(t('crm.panel.reminders.done')) ?></button>
        <button type="button" class="btn btn--ghost btn--sm" data-action="reminder-delete" data-confirm="<?= e(t('crm.panel.reminders.confirm_delete')) ?>" aria-label="<?= e(t('common.delete')) ?>">
          <i class="fa-solid fa-trash" aria-hidden="true"></i>
        </button>
      </li>
    <?php endforeach; ?>
    <?php if (!$open): ?><li class="crm-panel__empty" data-empty><?= e(t('crm.panel.reminders.empty')) ?></li><?php endif; ?>
  </ul>
  <?php if ($done): ?>
    <details class="crm-panel__done" data-reminders-done>
      <summary><?= e(t('crm.panel.reminders.done_title', ['n' => (string)count($done)])) ?></summary>
      <ul class="crm-panel__list">
        <?php foreach ($done as $r): ?>
          <li class="crm-panel__reminder is-done" data-reminder-id="<?= (int)$r['id'] ?>">
            <span class="crm-urgency__when"><?= e($d((string)$r['due_date'])) ?></span>
            <span class="crm-urgency__text"><?= e((string)$r['text']) ?></span>
            <button type="button" class="btn btn--ghost btn--sm" data-action="reminder-undo"><?= e(t('crm.panel.reminders.undo')) ?></button>
            <button type="button" class="btn btn--ghost btn--sm" data-action="reminder-delete" data-confirm="<?= e(t('crm.panel.reminders.confirm_delete')) ?>" aria-label="<?= e(t('common.delete')) ?>">
              <i class="fa-solid fa-trash" aria-hidden="true"></i>
            </button>
          </li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
  <details class="crm-panel__add">
    <summary class="btn btn--secondary btn--sm"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm.panel.reminders.add')) ?></summary>
    <form class="crm-panel__form" data-panel-form="reminder-add" novalidate>
      <label class="crm-panel__fl crm-panel__fl--wide"><span class="crm-panel__label field__label"><?= e(t('crm.panel.reminders.text')) ?></span>
        <input class="input" type="text" name="text" maxlength="500"></label>
      <label class="crm-panel__fl"><span class="crm-panel__label field__label"><?= e(t('crm.panel.reminders.due')) ?></span>
        <input class="input" type="date" name="due_date" value="<?= e($today) ?>"></label>
      <label class="crm-panel__fl"><span class="crm-panel__label field__label"><?= e(t('crm.panel.reminders.assignee')) ?></span>
        <select class="input" name="user_id">
          <?php foreach ($assignees as $a): ?><option value="<?= (int)$a['id'] ?>"<?= (int)$a['id'] === (int)$meId ? ' selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
        </select></label>
      <button type="submit" class="btn btn--secondary"><?= e(t('crm.panel.reminders.add')) ?></button>
      <span class="crm-panel__error" data-panel-error hidden></span>
    </form>
  </details>
</div>
