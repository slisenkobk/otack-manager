<?php
// /polls. Inputs: $polls, $counts (votes by poll id), $status, $query, $mode (cards|list).
use App\View\ListMode;
use App\View\ProjectListView;

$statusLabels = [
    ''       => t('polls.status.any'),
    'draft'  => t('polls.status.draft'),
    'active' => t('polls.status.active'),
    'closed' => t('polls.status.closed'),
];
?>
<div class="page-actions ll-top">
  <nav class="project-tabs project-tabs--inline project-tabs--scroll" aria-label="<?= e(t('projects.list.col_status')) ?>">
    <?php foreach ($statusLabels as $code => $label): ?>
      <a class="project-tab<?= $status === $code ? ' is-active' : '' ?>" href="<?= e(ListMode::url('/polls', ['status' => $code, 'q' => $query])) ?>"<?= $status === $code ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="page-actions__right">
    <a href="/polls/new" class="btn btn--secondary no-underline">+ <?= e(t('polls.new_poll')) ?></a>
  </div>
</div>
<div class="pl-bar ll-bar">
  <?php $search = ['action' => '/polls', 'placeholder' => t('polls.search_placeholder'), 'query' => $query ?? '', 'keep' => ['status' => $status], 'class' => 'pl-search']; require APP_ROOT . '/views/partials/search-field.php'; ?>
  <div class="pl-bar__end">
    <?php $viewUrl = fn(string $v): string => ListMode::url('/polls', ['status' => $status, 'q' => $query, 'view' => $v]); require APP_ROOT . '/views/partials/view-switch.php'; ?>
  </div>
</div>

<?php if (!$polls): ?>
  <div class="empty-state">
    <span class="empty-state__tag"><?= e(app_name()) ?></span>
    <?php if ($status !== '' || $query !== ''): ?>
      <p class="empty-state__text"><?= e(t('projects.list.empty_filtered')) ?></p>
      <a class="btn btn--secondary" href="/polls"><?= e(t('common.reset')) ?></a>
    <?php else: ?>
    <p class="empty-state__text"><?= t('polls.empty', ['link' => '<a href="/polls/new">' . e(t('polls.build_first')) . '</a>']) ?></p>
    <?php endif; ?>
  </div>
<?php elseif ($mode === 'list'):
  $cols = [[t('projects.list.col_status'), 'status'], [t('polls.col_votes'), 'num']];
  $rows = array_map(function (array $p) use ($counts): array {
      $url = \abs_url('/p/' . $p['hash']);
      $st = (string)$p['status'];
      $public = $st === 'draft' ? [] : [
          ['kind' => 'button', 'icon' => 'fa-solid fa-link', 'label' => t('polls.copy_link'), 'action' => 'copy-link', 'url' => $url],
          ['kind' => 'link', 'icon' => 'fa-solid fa-arrow-up-right-from-square', 'label' => t('polls.open_public'), 'href' => $url],
      ];
      return [
          'data' => ['poll-id' => (int)$p['id']], 'href' => '/polls/' . (int)$p['id'], 'code' => 'P-' . (int)$p['id'],
          'icon' => 'fa-square-poll-vertical', 'title' => (string)$p['title'],
          'sub' => ProjectListView::excerpt($p['description'] ?? null, 160),
          'cells' => ['<span class="poll-status poll-status--' . e($st) . '">' . e(t('polls.status.' . $st)) . '</span>', (string)(int)($counts[(int)$p['id']] ?? 0)],
          'date' => fmt_date($p['created_at']),
          'actions' => [...$public,
              ['kind' => 'button', 'icon' => 'fa-regular fa-clone', 'label' => t('polls.duplicate_title'), 'action' => 'duplicate-poll'],
              ['kind' => 'button', 'icon' => 'fa-solid fa-trash', 'label' => t('common.delete'), 'action' => 'delete-poll', 'danger' => true],
          ],
      ];
  }, $polls);
  require APP_ROOT . '/views/partials/list-table.php';
else: ?>
  <div class="cards-row">
    <?php foreach ($polls as $p):
      $publicUrl = \abs_url('/p/' . $p['hash']);
      $descPreview = trim(strip_tags((string)($p['description'] ?? '')));
      $voteCount   = (int)($counts[(int)$p['id']] ?? 0);
      $statusKey   = (string)$p['status'];
    ?>
      <div class="card card--clickable" data-href="/polls/<?= (int)$p['id'] ?>" data-poll-id="<?= (int)$p['id'] ?>">
        <span class="corner-tag">P-<?= (int)$p['id'] ?></span>
        <span class="corner-meta"><?= fmt_date($p['created_at']) ?></span>
        <div class="card-head">
          <div class="ini bg-accent"><i class="fa-solid fa-square-poll-vertical text-paper fz-16"></i></div>
          <div class="flex-1-min">
            <h3 class="name"><?= e($p['title']) ?></h3>
            <p class="muted card__meta-line">
              <span class="poll-status poll-status--<?= e($statusKey) ?>"><?= e(t('polls.status.' . $statusKey)) ?></span>
              · <?= e(t('polls.votes_count', ['n' => $voteCount])) ?>
            </p>
          </div>
        </div>
        <?php if ($descPreview !== ''): ?>
          <p class="card__desc"><?= e(mb_strimwidth($descPreview, 0, 140, '…')) ?></p>
        <?php endif; ?>
        <?php if ($statusKey !== 'draft'): ?>
          <div class="form-card__url" data-stop>
            <i class="fa-solid fa-link"></i>
            <span class="form-card__url-text"><?= e($publicUrl) ?></span>
            <button type="button" class="form-card__url-copy" data-action="copy-link" data-url="<?= e($publicUrl) ?>" data-stop title="<?= e(t('polls.copy_link')) ?>"><i class="fa-regular fa-copy"></i></button>
          </div>
        <?php endif; ?>
        <div class="card-row">
          <div class="flex-row-gap-6">
            <?php if ($statusKey !== 'draft'): ?>
              <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener" class="btn btn--ghost" data-stop title="<?= e(t('polls.open_public')) ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            <?php endif; ?>
            <button type="button" class="btn btn--ghost" data-action="duplicate-poll" data-stop title="<?= e(t('polls.duplicate_title')) ?>"><i class="fa-regular fa-clone"></i></button>
            <button type="button" class="btn btn--ghost text-accent" data-action="delete-poll" data-stop title="<?= e(t('common.delete')) ?>"><i class="fa-solid fa-trash"></i></button>
          </div>
          <span class="share-link"><?= e($statusKey === 'draft' ? t('common.edit') : t('polls.open_admin')) ?> <span class="arr">&#8594;</span></span>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php require APP_ROOT . '/views/partials/pagination.php'; ?>

<script type="module" src="<?= e(asset_url('/assets/js/polls-index.js')) ?>"></script>
