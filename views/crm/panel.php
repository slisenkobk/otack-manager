<?php
// Pipeline side panel (C5), server-rendered. Inputs: $project (ProjectCrmRepository row, money keys for admins only),
// $money, $locale, $stages, $types, $clients, $contacts, $owners, $currencies, $tasks, $openTasks, $attachments,
// $history, $meId, $isAdmin, $paymentsHtml, $remindersHtml. Tab switching and saving are JS (C5b).
$pid = (int)$project['project_id'];
$tabs = [
    'overview' => t('crm.panel.tab.overview'),
    'tasks'    => t('crm.panel.tab.tasks') . ' (' . (int)$openTasks . ')',
    'files'    => t('crm.panel.tab.files'),
    'history'  => t('crm.panel.tab.history'),
];
?>
<div class="crm-panel" data-crm-panel data-project-id="<?= $pid ?>" data-stage-id="<?= (int)$project['stage_id'] ?>">
  <header class="crm-panel__head">
    <a class="crm-panel__title" href="/projects/<?= $pid ?>" tabindex="-1" data-panel-title><?= e((string)$project['project_name']) ?></a>
    <span class="crm-panel__stage" data-panel-stage-badge>
      <span class="crm-col__dot" data-bg="<?= e((string)$project['stage_color']) ?>" aria-hidden="true"></span>
      <span data-panel-stage-name><?= e((string)$project['stage_name']) ?></span>
    </span>
    <button type="button" class="crm-panel__close" data-panel-close aria-label="<?= e(t('crm.panel.close')) ?>">
      <i class="fa-solid fa-xmark" aria-hidden="true"></i>
    </button>
  </header>

  <div class="crm-panel__tabs" role="tablist" aria-label="<?= e(t('crm.panel.tabs_aria')) ?>">
    <?php foreach ($tabs as $key => $label): ?>
      <button type="button" class="crm-panel__tab<?= $key === 'overview' ? ' is-active' : '' ?>" role="tab"
              id="crm-panel-tab-<?= e($key) ?>" aria-controls="crm-panel-pane-<?= e($key) ?>"
              aria-selected="<?= $key === 'overview' ? 'true' : 'false' ?>" data-panel-tab="<?= e($key) ?>"
              <?= $key === 'tasks' ? 'data-open-count="' . (int)$openTasks . '"' : '' ?>><?= e($label) ?></button>
    <?php endforeach; ?>
  </div>

  <section class="crm-panel__pane" role="tabpanel" id="crm-panel-pane-overview" aria-labelledby="crm-panel-tab-overview" data-panel-pane="overview">
    <?php require __DIR__ . '/panel-overview.php'; ?>
    <?php if ($money): ?><div data-panel-section="payments"><?= $paymentsHtml ?></div><?php endif; ?>
    <div data-panel-section="reminders"><?= $remindersHtml ?></div>
  </section>

  <section class="crm-panel__pane" role="tabpanel" id="crm-panel-pane-tasks" aria-labelledby="crm-panel-tab-tasks" data-panel-pane="tasks" hidden>
    <?php require __DIR__ . '/panel-tasks.php'; ?>
  </section>

  <section class="crm-panel__pane" role="tabpanel" id="crm-panel-pane-files" aria-labelledby="crm-panel-tab-files" data-panel-pane="files" hidden>
    <?php
      $entityType = 'project'; $entityId = $pid; $canEdit = true; $currentUserId = $meId;
      require APP_ROOT . '/views/partials/attachment-list.php';
    ?>
    <p class="crm-panel__empty crm-panel__files-empty"><?= e(t('crm.panel.files.empty')) ?></p>
  </section>

  <section class="crm-panel__pane" role="tabpanel" id="crm-panel-pane-history" aria-labelledby="crm-panel-tab-history" data-panel-pane="history" hidden>
    <?php require __DIR__ . '/panel-history.php'; ?>
  </section>
</div>
