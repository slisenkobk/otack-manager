<?php
// Cards view. Inputs: $rows, $taskCounts.
?>
<div class="cards-row">
  <?php foreach ($rows as $p): ?>
    <a class="card<?= $p['pinned'] ? ' is-pinned' : '' ?> no-underline-inherit" href="/projects/<?= (int)$p['id'] ?>" data-project-id="<?= (int)$p['id'] ?>">
      <span class="corner-tag"><?= e(t('projects.label.id', ['id' => (int)$p['id']])) ?></span>
      <span class="corner-meta"><?= fmt_date($p['last_activity_at'] ?? $p['updated_at']) ?></span>
      <?php if ($p['can_pin']): ?>
      <button type="button" class="card-pin<?= $p['pinned'] ? ' is-on' : '' ?>" data-action="toggle-pin" aria-pressed="<?= $p['pinned'] ? 'true' : 'false' ?>" aria-label="<?= e(t('projects.pin_aria')) ?>">
        <i class="fa-solid fa-thumbtack"></i>
      </button>
      <?php endif; ?>
      <div class="card-head">
        <div class="ini" data-bg="<?= e($p['color'] ?? '#1A1612') ?>"><?= e(mb_strtoupper(mb_substr($p['name'], 0, 2))) ?></div>
        <div>
          <h3 class="name"><?= e($p['name']) ?></h3>
        </div>
      </div>
      <?php $desc = \App\View\ProjectListView::excerpt($p['description'] ?? null); ?>
      <?php if ($desc !== ''): ?>
        <p class="card__desc"><?= e($desc) ?></p>
      <?php endif; ?>
      <?php $tc = $taskCounts[(int)$p['id']] ?? ['open' => 0, 'total' => 0]; ?>
      <div class="card__tasks">
        <span class="card__tasks-caption"><?= e(t('projects.tasks_caption')) ?></span>
        <span class="card__tasks-num"><?= (int)$tc['open'] ?></span>
        <span class="card__tasks-label"><?= e(t('projects.tasks_open_label')) ?><?= $tc['total'] !== $tc['open'] ? e(t('projects.tasks_total_suffix', ['n' => (int)$tc['total']])) : '' ?></span>
      </div>
      <div class="card-row">
        <span class="status status--<?= e($p['status']) ?>"><?= e(project_status_label($p['status'])) ?></span>
        <span class="share-link"><?= e(t('common.open')) ?> <span class="arr">&#8594;</span></span>
      </div>
    </a>
  <?php endforeach; ?>
</div>
