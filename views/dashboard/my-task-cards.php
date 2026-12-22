<?php
/** "My tasks" cards: the dashboard and "show more" share it. @var list<array<string,mixed>> $myTasks */
?>
<?php foreach ($myTasks as $tk): ?>
  <a class="card card--link" href="/tasks/<?= (int)$tk['id'] ?>">
    <span class="corner-tag"><?= e(t('tasks.id_prefix', ['id' => (int)$tk['id']])) ?></span>
    <span class="corner-meta"><?= e($tk['column_name']) ?></span>
    <div class="mt-24">
      <div class="my-task-card__title"><?= e($tk['title']) ?></div>
      <div class="mono my-task-card__project"><?= e($tk['project_name']) ?></div>
    </div>
    <div class="card-row">
      <?php if (!empty($tk['due_date'])): ?>
        <span class="mono fz-10 text-ink-3"><?= fmt_date($tk['due_date']) ?></span>
      <?php else: ?>
        <span></span>
      <?php endif; ?>
      <span class="share-link"><?= e(t('common.open')) ?> <span class="arr">&#8594;</span></span>
    </div>
  </a>
<?php endforeach; ?>
