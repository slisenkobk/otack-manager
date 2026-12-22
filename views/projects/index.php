<?php
// /projects (#93). Inputs: $mode (list|cards), $rows, $total, $page, $pages, $f (normalized filters), $counts,
// $links (ProjectListView), $taskCounts (cards), $tags, $clients (null without CRM access), $canCreateProject.
$hasFilters = $f['q'] !== '' || $f['client'] > 0 || $f['tag'] > 0 || $f['days'] > 0;
$resetUrl = $links->url(['q' => null, 'client' => null, 'tag' => null, 'days' => null, 'sort' => null, 'dir' => null]);
$tabs = [
    'all'          => t('projects.list.tab.all'),
    'active'       => t('projects.list.tab.active'),
    'planning'     => t('projects.list.tab.planning'),
    'under_review' => t('projects.list.tab.under_review'),
    'on_hold'      => t('projects.list.tab.on_hold'),
    'archived'     => t('projects.list.tab.archived'),
];
?>
<div class="page-actions">
  <nav class="project-tabs project-tabs--inline project-tabs--scroll" aria-label="<?= e(t('projects.list.tabs_aria')) ?>">
    <?php foreach ($tabs as $code => $label): ?>
      <a class="project-tab<?= $f['status'] === $code ? ' is-active' : '' ?>" href="<?= e($links->url(['status' => $code])) ?>"<?= $f['status'] === $code ? ' aria-current="page"' : '' ?>>
        <?= e($label) ?> <span class="project-tab__count"><?= (int)($counts[$code] ?? 0) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="page-actions__right">
    <form method="get" action="/projects" class="kanban-search kanban-search--with-submit m-0" role="search">
      <?php $keep = $links->params(['q' => null]); foreach ($keep as $k => $v): ?>
        <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
      <?php endforeach; ?>
      <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
      <input class="input input--inline" name="q" maxlength="100" placeholder="<?= e(t('projects.search_placeholder')) ?>" aria-label="<?= e(t('projects.search_placeholder')) ?>" value="<?= e($f['q']) ?>" data-project-search>
      <kbd class="pl-kbd" aria-hidden="true">/</kbd>
      <button type="submit" class="kanban-search__submit" aria-label="<?= e(t('common.search')) ?>"><i class="fa-solid fa-arrow-right"></i></button>
    </form>
    <?php if (!empty($canCreateProject)): ?>
      <button type="button" class="btn btn--secondary" data-action="new-project"
        data-label-title="<?= e(t('projects.new_project')) ?>"
        data-label-name="<?= e(t('projects.form.name')) ?>"
        data-label-description="<?= e(t('projects.form.description')) ?>"
        data-label-color="<?= e(t('projects.form.color')) ?>"
        data-label-submit="<?= e(t('projects.form.save')) ?>"
        data-label-cancel="<?= e(t('common.cancel')) ?>"><?= e(t('projects.new_project_short')) ?></button>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/list-filters.php'; ?>

<?php if ($total === 0): ?>
  <div class="empty-state">
    <span class="empty-state__tag"><?= e(app_name()) ?></span>
    <?php if ($hasFilters): ?>
      <p class="empty-state__text"><?= e(t('projects.list.empty_filtered')) ?></p>
      <a class="btn btn--secondary" href="<?= e($resetUrl) ?>"><?= e(t('common.reset')) ?></a>
    <?php elseif (($counts['all'] ?? 0) === 0): ?>
      <p class="empty-state__text"><?= e(t('projects.list.empty_none')) ?></p>
      <?php if (!empty($canCreateProject)): ?>
        <button type="button" class="btn btn--secondary" data-action="new-project"
          data-label-title="<?= e(t('projects.new_project')) ?>"
          data-label-name="<?= e(t('projects.form.name')) ?>"
          data-label-description="<?= e(t('projects.form.description')) ?>"
          data-label-color="<?= e(t('projects.form.color')) ?>"
          data-label-submit="<?= e(t('projects.form.save')) ?>"
          data-label-cancel="<?= e(t('common.cancel')) ?>"><?= e(t('projects.empty.create_first')) ?></button>
      <?php endif; ?>
    <?php else: ?>
      <p class="empty-state__text"><?= e(t('projects.empty.status', ['label' => project_status_label($f['status'])])) ?></p>
    <?php endif; ?>
  </div>
<?php else: ?>
  <?php require __DIR__ . ($mode === 'cards' ? '/list-cards.php' : '/list-table.php'); ?>
  <?php require __DIR__ . '/list-footer.php'; ?>
<?php endif; ?>

<script type="module" src="<?= e(asset_url('/assets/js/projects.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/projects-list.js')) ?>"></script>
