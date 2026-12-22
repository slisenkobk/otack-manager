<?php
// /forms. Inputs: $forms (already filtered), $query, $kind (''|form|quiz), $counts (by kind), $mode (cards|list).
use App\View\ListMode;
use App\View\ProjectListView;

$kind ??= ''; $mode ??= 'cards'; $query ??= '';
$tabs = ['' => t('forms.kind.all'), 'form' => t('forms.kind.forms'), 'quiz' => t('forms.kind.quizzes')];
?>
<div class="page-actions ll-top">
  <nav class="project-tabs project-tabs--inline project-tabs--scroll" aria-label="<?= e(t('forms.kind.label')) ?>">
    <?php foreach ($tabs as $code => $label): ?>
      <a class="project-tab<?= $kind === $code ? ' is-active' : '' ?>" href="<?= e(ListMode::url('/forms', ['kind' => $code, 'q' => $query])) ?>"<?= $kind === $code ? ' aria-current="page"' : '' ?>>
        <?= e($label) ?> <span class="project-tab__count" data-count="<?= e($code) ?>"><?= (int)($counts[$code] ?? 0) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="page-actions__right">
    <a href="/forms/new" class="btn btn--secondary no-underline">+ <?= e(t('forms.new_form')) ?></a>
    <a href="/forms/new?kind=quiz" class="btn btn--secondary no-underline">+ <?= e(t('forms.kind.quiz')) ?></a>
  </div>
</div>
<div class="pl-bar ll-bar">
  <?php $search = ['action' => '/forms', 'placeholder' => t('forms.search_placeholder'), 'query' => $query ?? '', 'keep' => ['kind' => $kind], 'class' => 'pl-search']; require APP_ROOT . '/views/partials/search-field.php'; ?>
  <div class="pl-bar__end">
    <?php $viewUrl = fn(string $v): string => ListMode::url('/forms', ['kind' => $kind, 'q' => $query, 'view' => $v]); require APP_ROOT . '/views/partials/view-switch.php'; ?>
  </div>
</div>

<?php if (!$forms): ?>
  <div class="empty-state">
    <span class="empty-state__tag"><?= e(app_name()) ?></span>
    <?php if ($kind !== '' || $query !== ''): ?>
      <p class="empty-state__text"><?= e(t('projects.list.empty_filtered')) ?></p>
      <a class="btn btn--secondary" href="/forms"><?= e(t('common.reset')) ?></a>
    <?php else: ?>
    <p class="empty-state__text"><?= t('forms.empty', ['link' => '<a href="/forms/new">' . e(t('forms.build_first')) . '</a>']) ?></p>
    <?php endif; ?>
  </div>
<?php elseif ($mode === 'list'):
  $cols = [[t('forms.kind.label'), 'type']];
  $rows = array_map(function (array $f): array {
      $url = \abs_url('/f/' . $f['hash']);
      $isQuiz = ($f['kind'] ?? '') === 'quiz';
      return [
          'data' => ['form-id' => (int)$f['id'], 'kind' => $isQuiz ? 'quiz' : 'form'], 'href' => '/forms/' . (int)$f['id'], 'code' => 'F-' . (int)$f['id'],
          'icon' => $isQuiz ? 'fa-list-check' : 'fa-clipboard-list', 'title' => (string)$f['title'],
          'sub' => ProjectListView::excerpt($f['description'] ?? null, 160),
          'cells' => [e(t($isQuiz ? 'forms.kind.quiz' : 'forms.kind.form'))],
          'date' => fmt_date($f['created_at']),
          'actions' => [
              ['kind' => 'button', 'icon' => 'fa-solid fa-link', 'label' => t('forms.copy_link'), 'action' => 'copy-link', 'url' => $url],
              ['kind' => 'link', 'icon' => 'fa-solid fa-arrow-up-right-from-square', 'label' => t('forms.open_public'), 'href' => $url],
              ['kind' => 'button', 'icon' => 'fa-regular fa-clone', 'label' => t('forms.duplicate_title'), 'action' => 'duplicate-form'],
              ['kind' => 'button', 'icon' => 'fa-solid fa-trash', 'label' => t('common.delete'), 'action' => 'delete-form', 'danger' => true],
          ],
      ];
  }, $forms);
  require APP_ROOT . '/views/partials/list-table.php';
else: ?>
  <div class="cards-row">
    <?php foreach ($forms as $f):
      $publicUrl = \abs_url('/f/' . $f['hash']);
      $descPreview = trim(strip_tags((string)$f['description']));
      $isQuiz = ($f['kind'] ?? '') === 'quiz';
    ?>
      <div class="card card--clickable" data-href="/forms/<?= (int)$f['id'] ?>" data-form-id="<?= (int)$f['id'] ?>" data-kind="<?= $isQuiz ? 'quiz' : 'form' ?>">
        <span class="corner-tag">F-<?= (int)$f['id'] ?></span>
        <span class="corner-meta"><?= fmt_date($f['created_at']) ?></span>
        <div class="card-head">
          <div class="ini bg-accent"><i class="fa-solid <?= $isQuiz ? 'fa-list-check' : 'fa-clipboard-list' ?> text-paper fz-16"></i></div>
          <div class="flex-1-min">
            <h3 class="name"><?= e($f['title']) ?></h3>
            <?php if ($isQuiz): ?><span class="badge--muted"><?= e(t('forms.kind.quiz')) ?></span><?php endif; ?>
          </div>
        </div>
        <?php if ($descPreview !== ''): ?>
          <p class="card__desc"><?= e(mb_strimwidth($descPreview, 0, 140, '…')) ?></p>
        <?php endif; ?>
        <div class="form-card__url" data-stop>
          <i class="fa-solid fa-link"></i>
          <span class="form-card__url-text"><?= e($publicUrl) ?></span>
          <button type="button" class="form-card__url-copy" data-action="copy-link" data-url="<?= e($publicUrl) ?>" data-stop title="<?= e(t('forms.copy_link')) ?>"><i class="fa-regular fa-copy"></i></button>
        </div>
        <div class="card-row">
          <div class="flex-row-gap-6">
            <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener" class="btn btn--ghost" data-stop title="<?= e(t('forms.open_public')) ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            <button type="button" class="btn btn--ghost" data-action="duplicate-form" data-stop title="<?= e(t('forms.duplicate_title')) ?>"><i class="fa-regular fa-clone"></i></button>
            <button type="button" class="btn btn--ghost text-accent" data-action="delete-form" data-stop title="<?= e(t('common.delete')) ?>"><i class="fa-solid fa-trash"></i></button>
          </div>
          <span class="share-link"><?= e(t('common.edit')) ?> <span class="arr">&#8594;</span></span>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php require APP_ROOT . '/views/partials/pagination.php'; ?>

<script type="module" src="<?= e(asset_url('/assets/js/forms-index.js')) ?>"></script>
