<?php
// Tasks tab. Inputs: $tasks (CrmPanelQuery::tasks(): open first, up to 100), $openTasks, $allTasks, $pid.
?>
<ul class="crm-panel__list crm-panel__tasks" data-panel-tasks data-open-count="<?= (int)$openTasks ?>">
  <?php foreach ($tasks as $tk): ?>
    <li class="crm-panel__task is-<?= e($tk['state']) ?>" data-task-id="<?= (int)$tk['id'] ?>" data-task-state="<?= e($tk['state']) ?>">
      <a class="crm-panel__task-title" href="/tasks/<?= (int)$tk['id'] ?>"><?= e((string)$tk['title']) ?></a>
      <span class="crm-chip"><?= e((string)$tk['column_name']) ?></span>
      <span class="crm-panel__task-who"><?= e((string)($tk['assignee_name'] ?? '') !== '' ? (string)$tk['assignee_name'] : t('tasks.unassigned')) ?></span>
    </li>
  <?php endforeach; ?>
  <?php if (!$tasks): ?><li class="crm-panel__empty" data-empty><?= e(t('crm.panel.tasks.empty')) ?></li><?php endif; ?>
</ul>
<?php if ($allTasks > count($tasks)): ?>
  <a class="btn btn--secondary btn--sm crm-panel__more" href="/projects/<?= $pid ?>?tab=board" data-tasks-more><?= e(t('crm.panel.tasks.all', ['n' => (string)$allTasks])) ?></a>
<?php endif; ?>
