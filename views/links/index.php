<?php
// /links. Inputs: $links, $stats (visits by link id), $query, $mode (cards|list).
use App\View\ListMode;
?>
<div class="pl-bar ll-bar">
  <?php $search = ['action' => '/links', 'placeholder' => t('links.search_placeholder'), 'query' => $query ?? '', 'class' => 'pl-search']; require APP_ROOT . '/views/partials/search-field.php'; ?>
  <div class="pl-bar__end">
    <?php $viewUrl = fn(string $v): string => ListMode::url('/links', ['q' => $query, 'view' => $v]); require APP_ROOT . '/views/partials/view-switch.php'; ?>
    <button type="button" class="btn btn--secondary" data-action="new-link">+ <?= e(t('links.new_link')) ?></button>
  </div>
</div>

<?php if (!$links): ?>
  <div class="empty-state">
    <span class="empty-state__tag"><?= e(app_name()) ?></span>
    <?php if ($query !== ''): ?>
      <p class="empty-state__text"><?= e(t('projects.list.empty_filtered')) ?></p>
      <a class="btn btn--secondary" href="/links"><?= e(t('common.reset')) ?></a>
    <?php else: ?>
    <p class="empty-state__text"><?= t('links.empty', ['link' => '<a href="#" data-action="new-link">' . e(t('links.build_first')) . '</a>']) ?></p>
    <?php endif; ?>
  </div>
<?php elseif ($mode === 'list'):
  $cols = [[t('projects.list.col_status'), 'status'], [t('links.col_total'), 'num'], [t('links.col_unique'), 'num']];
  $rows = array_map(function (array $l) use ($stats): array {
      $url = \abs_url('/s/' . $l['slug']);
      $off = (int)$l['is_disabled'] === 1;
      $s = $stats[(int)$l['id']] ?? ['total' => 0, 'unique' => 0];
      return [
          'data' => ['link-id' => (int)$l['id']], 'href' => '/links/' . (int)$l['id'], 'code' => 'L-' . (int)$l['id'],
          'icon' => 'fa-link', 'title' => (string)($l['title'] ?: $l['slug']), 'sub' => (string)$l['target_url'], 'muted' => $off,
          'cells' => [e($off ? t('links.status.disabled') : t('links.status.enabled')), (string)(int)$s['total'], (string)(int)$s['unique']],
          'date' => fmt_date($l['created_at']),
          'actions' => [
              ['kind' => 'button', 'icon' => 'fa-solid fa-link', 'label' => t('links.copy_link'), 'action' => 'copy-link', 'url' => $url],
              ['kind' => 'link', 'icon' => 'fa-solid fa-arrow-up-right-from-square', 'label' => t('links.open_public'), 'href' => $url],
              ['kind' => 'button', 'icon' => 'fa-solid ' . ($off ? 'fa-toggle-off' : 'fa-toggle-on'), 'label' => t($off ? 'links.action.enable' : 'links.action.disable'), 'action' => 'toggle-link'],
              ['kind' => 'button', 'icon' => 'fa-solid fa-trash', 'label' => t('common.delete'), 'action' => 'delete-link', 'danger' => true],
          ],
      ];
  }, $links);
  require APP_ROOT . '/views/partials/list-table.php';
else: ?>
  <div class="cards-row">
    <?php foreach ($links as $l):
      $publicUrl = \abs_url('/s/' . $l['slug']);
      $isDisabled = (int)$l['is_disabled'] === 1;
      $s = $stats[(int)$l['id']] ?? ['total' => 0, 'unique' => 0];
    ?>
      <div class="card card--clickable<?= $isDisabled ? ' card--muted' : '' ?>" data-href="/links/<?= (int)$l['id'] ?>" data-link-id="<?= (int)$l['id'] ?>">
        <span class="corner-tag">L-<?= (int)$l['id'] ?></span>
        <span class="corner-meta"><?= fmt_date($l['created_at']) ?></span>
        <div class="card-head">
          <div class="ini bg-accent"><i class="fa-solid fa-link text-paper fz-16"></i></div>
          <div class="flex-1-min">
            <h3 class="name"><?= e($l['title'] ?: $l['slug']) ?></h3>
          </div>
        </div>
        <p class="card__desc link-card__target"><?= e($l['target_url']) ?></p>
        <div class="form-card__url" data-stop>
          <i class="fa-solid fa-link"></i>
          <span class="form-card__url-text"><?= e($publicUrl) ?></span>
          <button type="button" class="form-card__url-copy" data-action="copy-link" data-url="<?= e($publicUrl) ?>" data-stop title="<?= e(t('links.copy_link')) ?>"><i class="fa-regular fa-copy"></i></button>
        </div>
        <div class="link-card__stats">
          <span><strong class="text-ink"><?= (int)$s['total'] ?></strong> <?= e(t('links.stat.total')) ?></span>
          <span><strong class="text-ink"><?= (int)$s['unique'] ?></strong> <?= e(t('links.stat.unique')) ?></span>
          <?php if ($isDisabled): ?>
            <span class="badge badge--muted link-card__disabled-badge"><?= e(t('links.status.disabled')) ?></span>
          <?php endif; ?>
        </div>
        <div class="card-row">
          <div class="flex-row-gap-6">
            <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener" class="btn btn--ghost" data-stop title="<?= e(t('links.open_public')) ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            <button type="button" class="btn btn--ghost" data-action="toggle-link" data-stop title="<?= e($isDisabled ? t('links.action.enable') : t('links.action.disable')) ?>"><i class="fa-solid <?= $isDisabled ? 'fa-toggle-off' : 'fa-toggle-on' ?>"></i></button>
            <button type="button" class="btn btn--ghost text-accent" data-action="delete-link" data-stop title="<?= e(t('common.delete')) ?>"><i class="fa-solid fa-trash"></i></button>
          </div>
          <span class="share-link"><?= e(t('common.edit')) ?> <span class="arr">&#8594;</span></span>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php require APP_ROOT . '/views/partials/pagination.php'; ?>

<script type="module" src="<?= e(asset_url('/assets/js/links-index.js')) ?>"></script>
