<div class="task-breadcrumb">
  <a class="task-breadcrumb__back" href="/projects/<?= (int)$project['id'] ?>?tab=board">
    <i class="fa-solid fa-arrow-left"></i> <?= e(t('tasks.back_to_board')) ?>
  </a>
</div>
<?php
  $currentTab     = 'board';
  $boardOpenCount = $tabCounts['board_open'] ?? 0;
  $backlogCount   = $tabCounts['backlog'] ?? 0;
  require APP_ROOT . '/views/partials/project-tabs.php';
?>

<div class="task-detail">
  <main>
    <p class="mono muted task-breadcrumb-line">
      <a href="/projects/<?= (int)$project['id'] ?>" class="task-breadcrumb-line__project"><?= e($project['name']) ?></a>
      <span class="task-breadcrumb-line__sep">/</span>
      <span class="task-header__id task-header__id--inline"><?= e(t('tasks.id_prefix', ['id' => (int)$task['id']])) ?></span>
    </p>

    <div class="task-header">
      <?php if (!empty($task['sub_status'])): ?>
        <div class="task-sub-status-row">
          <span class="sub-status sub-status--<?= e($task['sub_status']) ?>" data-task-sub-status>
            <?= e($task['sub_status'] === 'reopened' ? t('tasks.sub_status.reopened') : t('tasks.sub_status.returned')) ?>
          </span>
        </div>
      <?php else: ?>
        <span class="sub-status" data-task-sub-status hidden></span>
      <?php endif; ?>
      <?php if (!empty($task['agent_state'])): ?>
        <div class="task-agent-state-row">
          <span class="agent-state agent-state--<?= e($task['agent_state']) ?>" data-task-agent-state>
            <?= e(t('tasks.agent_state.' . $task['agent_state'])) ?>
          </span>
        </div>
      <?php else: ?>
        <span class="agent-state" data-task-agent-state hidden></span>
      <?php endif; ?>
      <h1 class="task-title<?= !empty($canEditTask) ? ' is-editable' : '' ?>" <?= !empty($canEditTask) ? 'contenteditable="true"' : '' ?> spellcheck="false"
          data-task-id="<?= (int)$task['id'] ?>"><?= e($task['title']) ?></h1>
    </div>

    <section class="overview-panel task-description-section">
      <header class="overview-panel__head">
        <h2 class="overview-panel__title"><?= e(t('tasks.description')) ?></h2>
        <?php if (!empty($canEditTask)): ?>
          <button class="btn btn--ghost fz-12" type="button" data-action="edit-description"><?= e(t('common.edit')) ?></button>
        <?php endif; ?>
      </header>
      <?php // Task descriptions use HtmlSanitizer::cleanRich() (the wider
            // allow-list), not clean(), at every site on this page — write
            // (TaskController::update()/TasksHandler) and all three render
            // sites below. A mismatch would silently drop headings/tables
            // between save and view; see HtmlSanitizer::cleanRich() for why
            // task descriptions in particular need the wider list. ?>
      <div class="overview-panel__body rich-text task-description-rendered">
        <?= $task['description'] ? \App\Service\LinkPreview::enhance(\App\Service\HtmlSanitizer::cleanRich((string)$task['description'])) : '<em class="overview-panel__empty">' . e(t('tasks.no_description')) . '</em>' ?>
      </div>
      <div class="overview-panel__body task-description-editor d-none">
        <div class="wysiwyg-host">
          <div class="wysiwyg-editor"
               data-quill
               data-quill-target="#task-description-hidden"
               data-placeholder="<?= e(t('projects.overview.description_placeholder')) ?>"><?= $task['description'] ? \App\Service\HtmlSanitizer::cleanRich((string)$task['description']) : '' ?></div>
        </div>
        <?php // Also the sanitisation boundary for wysiwyg.js, which seeds Quill with
              // `editor.root.innerHTML = hidden.value` — an attached-element innerHTML
              // write, so an <img onerror> in here would fire before Quill re-renders. ?>
        <input type="hidden" id="task-description-hidden" value="<?= e($task['description'] ? \App\Service\HtmlSanitizer::cleanRich((string)$task['description']) : '') ?>">
        <div class="flex-row-gap-8-mt-8">
          <button class="btn btn--primary submit" type="button" data-action="save-description"><?= e(t('common.save')) ?></button>
          <button class="btn btn--ghost" type="button" data-action="cancel-description"><?= e(t('common.cancel')) ?></button>
        </div>
      </div>
      <footer class="overview-panel__attach">
        <div class="overview-panel__attach-label"><?= e(t('tasks.attachments')) ?></div>
        <?php
          $entityType = 'task';
          $entityId = (int)$task['id'];
          require APP_ROOT . '/views/partials/attachment-list.php';
        ?>
        <?php
          $fromCommentsCount = count($commentAttachmentsFlat) + count($commentLinks);
          if ($fromCommentsCount > 0):
        ?>
          <details class="from-comments-block">
            <summary class="from-comments-block__summary">
              <i class="fa-solid fa-chevron-right from-comments-block__caret"></i>
              <?= e(t('tasks.from_comments')) ?>
              <span class="from-comments-block__count"><?= $fromCommentsCount ?></span>
            </summary>
            <div class="from-comments-block__body">
              <?php if (!empty($commentAttachmentsFlat)):
                $savedAttachments = $attachments; $savedCanEdit = $canEdit;
                $attachments = $commentAttachmentsFlat;
                $canEdit     = false;
                $readOnly    = true; // delete inside this grid would also drop from the comment
                require APP_ROOT . '/views/partials/attachment-list.php';
                $readOnly = false; $canEdit = $savedCanEdit; $attachments = $savedAttachments;
              endif; ?>
              <?php if (!empty($commentLinks)): ?>
                <div class="comment-links-list">
                  <?php foreach ($commentLinks as $cl):
                    $pretty = preg_replace('#^https?://#i', '', $cl['url']);
                    $pretty = rtrim($pretty, '/');
                    if (mb_strlen($pretty) > 56) $pretty = mb_substr($pretty, 0, 53) . '…';
                  ?>
                    <a class="link-card" href="<?= e($cl['url']) ?>" target="_blank" rel="noopener noreferrer" title="<?= e(t('tasks.from_comment_link', ['name' => $cl['author_name']])) ?>">
                      <span class="link-card__icon"><i class="fa-solid fa-link"></i></span>
                      <span class="link-card__body">
                        <span class="link-card__url"><?= e($pretty) ?></span>
                      </span>
                      <span class="link-card__cta"><?= e(t('common.open')) ?> <i class="fa-solid fa-arrow-up-right-from-square"></i></span>
                    </a>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          </details>
        <?php endif; ?>
      </footer>

      <div class="overview-panel__section overview-panel__section--cream overview-panel--links" data-linked-tasks data-task-id="<?= (int)$task['id'] ?>">
        <header class="overview-panel__head overview-panel__head--linked">
          <h2 class="overview-panel__title"><?= e(t('tasks.related')) ?></h2>
          <?php if ($canEdit): ?>
            <button class="btn btn--ghost fz-12" type="button" data-action="add-link">
              <i class="fa-solid fa-plus"></i> <?= e(t('tasks.add_link')) ?>
            </button>
          <?php endif; ?>
        </header>
        <div class="overview-panel__body p-0">
          <div class="linked-tasks__list" data-linked-list>
            <?php if (empty($linkedTasks)): ?>
              <em class="overview-panel__empty" data-linked-empty><?= e(t('tasks.no_related')) ?></em>
            <?php else: ?>
              <?php foreach ($linkedTasks as $lt): require APP_ROOT . '/views/partials/linked-task-row.php'; endforeach; ?>
            <?php endif; ?>
          </div>
          <?php if ($canEdit): ?>
            <div class="linked-tasks__picker" data-linked-picker hidden>
              <div class="linked-tasks__search">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" class="input input--inline" data-linked-search placeholder="<?= e(t('tasks.link_search')) ?>">
              </div>
              <div class="linked-tasks__results" data-linked-results></div>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="overview-panel__section">
        <?php
          $entityType = 'task';
          $entityId = (int)$task['id'];
          $canPost = $canEdit;
          require APP_ROOT . '/views/partials/comment-thread.php';
        ?>
      </div>
    </section>
  </main>

  <aside class="task-sidebar" data-task-id="<?= (int)$task['id'] ?>" data-project-id="<?= (int)$project['id'] ?>">
    <h3 class="section-strong-label"><?= e(t('projects.overview.details')) ?></h3>

    <div class="field mb-7">
      <label class="section-label"><?= e(t('projects.overview.status')) ?></label>
      <?php
        $currentCol = null;
        foreach ($columns as $c) { if ((int)$c['id'] === (int)$task['column_id']) { $currentCol = $c; break; } }
      ?>
      <div class="custom-select" data-custom-select>
        <button type="button" class="custom-select__btn">
          <span class="custom-select__icon"><span class="dot col-dot" data-bg="<?= e($currentCol['color'] ?? '#8B7C68') ?>"></span></span>
          <span class="custom-select__label"><?= e($currentCol['name'] ?? '—') ?></span>
          <i class="fa-solid fa-chevron-down custom-select__chevron"></i>
        </button>
        <div class="custom-select__pop" hidden>
          <?php foreach ($columns as $c): ?>
            <div class="custom-select__opt<?= (int)$c['id'] === (int)$task['column_id'] ? ' is-selected' : '' ?>" data-value="<?= (int)$c['id'] ?>">
              <span class="custom-select__icon"><span class="dot col-dot" data-bg="<?= e($c['color']) ?>"></span></span>
              <span class="custom-select__opt-label"><?= e($c['name']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <input type="hidden" data-field="column_id" value="<?= (int)$task['column_id'] ?>">
      </div>
    </div>

    <div class="field mb-7">
      <label class="section-label"><?= e(t('tasks.assignee')) ?></label>
      <?php
        $currentAssignee = null;
        foreach ($members as $m) {
          if ((int)$m['id'] === (int)($task['assignee_id'] ?? 0)) { $currentAssignee = $m; break; }
        }
      ?>
      <div class="assignee-picker" data-assignee-picker>
        <input type="hidden" data-field="assignee_id" value="<?= (int)($task['assignee_id'] ?? 0) ?: '' ?>">
        <button type="button" class="assignee-picker__btn" data-toggle>
          <?php if ($currentAssignee): ?>
            <?= user_avatar_html((int)$currentAssignee['id'], $currentAssignee['name'], $currentAssignee['avatar'] ?? null, 'sm') ?>
            <span class="assignee-picker__name"><?= e($currentAssignee['name']) ?></span>
          <?php else: ?>
            <span class="user-avatar user-avatar--sm user-avatar--empty"><i class="fa-regular fa-circle"></i></span>
            <span class="assignee-picker__name assignee-picker__name--muted"><?= e(t('tasks.unassigned')) ?></span>
          <?php endif; ?>
          <i class="fa-solid fa-chevron-down assignee-picker__chevron"></i>
        </button>
        <div class="assignee-picker__pop" hidden>
          <div class="assignee-dropdown__row" data-assignee-id="">
            <span class="user-avatar user-avatar--sm user-avatar--empty"><i class="fa-regular fa-circle"></i></span>
            <span><?= e(t('tasks.unassigned')) ?></span>
          </div>
          <?php foreach ($members as $m): ?>
            <div class="assignee-dropdown__row" data-assignee-id="<?= (int)$m['id'] ?>">
              <?= user_avatar_html((int)$m['id'], $m['name'], $m['avatar'] ?? null, 'sm') ?>
              <span><?= e($m['name']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="field mb-7">
      <label class="section-label" id="participants-label"><?= e(t('tasks.participants')) ?></label>
      <?php
        $partIds = array_map('intval', array_column($participants ?? [], 'user_id'));
        $assigneeIdNow = (int)($task['assignee_id'] ?? 0);
      ?>
      <div class="assignee-picker participants-picker" data-participants-picker data-assignee-id="<?= $assigneeIdNow ?>"
           data-empty-text="<?= e(t('tasks.participants.none')) ?>">
        <button type="button" class="assignee-picker__btn" data-toggle aria-haspopup="true" aria-expanded="false" aria-labelledby="participants-label">
          <span class="participants-picker__summary" data-summary></span>
          <i class="fa-solid fa-chevron-down assignee-picker__chevron"></i>
        </button>
        <div class="assignee-picker__pop participants-picker__pop" role="group" aria-labelledby="participants-label" hidden>
          <?php foreach ($members as $m):
            $mid = (int)$m['id'];
            $isResp = $mid === $assigneeIdNow;
          ?>
            <label class="assignee-dropdown__row participants-picker__row" data-user-id="<?= $mid ?>" data-name="<?= e($m['name']) ?>">
              <input type="checkbox" value="<?= $mid ?>"<?= in_array($mid, $partIds, true) ? ' checked' : '' ?><?= $isResp ? ' disabled' : '' ?>>
              <?= user_avatar_html($mid, $m['name'], $m['avatar'] ?? null, 'sm', ['title' => '']) ?>
              <span class="participants-picker__name"><?= e($m['name']) ?></span>
              <span class="participants-picker__hint" data-hint<?= $isResp ? '' : ' hidden' ?>><?= e(t('tasks.participants.responsible')) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="field mb-7">
      <label for="f-task-due-date" class="section-label"><?= e(t('tasks.due_date')) ?></label>
      <input id="f-task-due-date" class="input" type="date" data-field="due_date" value="<?= e($task['due_date'] ?? '') ?>">
    </div>

    <div class="field mb-7">
      <label class="section-label"><?= e(t('tasks.priority')) ?></label>
      <?php
        $prioOpts = [
            'none'   => t('tasks.priority.none'),
            'low'    => t('tasks.priority.low'),
            'medium' => t('tasks.priority.medium'),
            'high'   => t('tasks.priority.high'),
            'urgent' => t('tasks.priority.urgent'),
        ];
        $curPrio  = $task['priority'] ?? 'none';
      ?>
      <div class="custom-select" data-custom-select data-update-attr="priority" data-priority="<?= e($curPrio) ?>">
        <button type="button" class="custom-select__btn">
          <span class="custom-select__icon"><span class="priority-dot"></span></span>
          <span class="custom-select__label"><?= e($prioOpts[$curPrio]) ?></span>
          <i class="fa-solid fa-chevron-down custom-select__chevron"></i>
        </button>
        <div class="custom-select__pop" hidden>
          <?php foreach ($prioOpts as $pVal => $pLabel): ?>
            <div class="custom-select__opt<?= $curPrio === $pVal ? ' is-selected' : '' ?>" data-value="<?= e($pVal) ?>" data-priority="<?= e($pVal) ?>">
              <span class="custom-select__icon"><span class="priority-dot"></span></span>
              <span class="custom-select__opt-label"><?= e($pLabel) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <input type="hidden" data-field="priority" value="<?= e($curPrio) ?>">
      </div>
    </div>

    <div class="field mb-7">
      <label class="section-label"><?= e(t('tasks.tags')) ?></label>
      <?php
        $scope      = 'task';
        $entityType = 'task';
        $entityId   = (int)$task['id'];
        $current    = $taskTags ?? [];
        $all        = $allTaskTags ?? [];
        require APP_ROOT . '/views/partials/tag-picker.php';
      ?>
    </div>

    <div class="entity-meta-block">
      <div><?= e(t('tasks.created_by')) ?> <strong><?= e($createdBy['name'] ?? t('tasks.unknown_user')) ?></strong></div>
      <div class="entity-meta-block__time"><?= fmt_datetime($task['created_at']) ?></div>
    </div>

    <?php if (!empty($promotedProject)): ?>
      <div class="entity-meta-block" data-promoted-project>
        <div><?= e(t('tasks.promoted.project')) ?></div>
        <?php if (!empty($canOpenPromoted)): ?>
          <a href="/projects/<?= (int)$promotedProject['id'] ?>?tab=overview"><strong><?= e($promotedProject['name']) ?></strong></a>
        <?php else: ?>
          <strong><?= e(t('tasks.promoted.no_access')) ?></strong>
        <?php endif; ?>
      </div>
    <?php elseif (!empty($canCreateProject)): ?>
      <button class="btn btn--ghost btn--block-cta btn--block-cta--icon" type="button" data-action="promote-to-project">
        <i class="fa-solid fa-up-right-from-square"></i> <?= e(t('tasks.promote_to_project')) ?>
      </button>
    <?php endif; ?>

    <?php if (!empty($canEditTask)): ?>
      <button class="btn btn--danger btn--block-cta btn--block-cta--tight" type="button" data-action="delete-task">
        <?= e(t('tasks.delete_btn')) ?>
      </button>
    <?php endif; ?>
  </aside>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/task-page.js')) ?>"></script>
