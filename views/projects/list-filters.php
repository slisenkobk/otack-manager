<?php
// Search and filter row: every choice is a plain GET link (works without JS). Inputs: $f, $links, $tabs, $tags, $clients, $mode, $page, $resetUrl.
$dropdown = function (string $name, string $label, array $options, string $current, string $class = ''): void { ?>
  <details class="custom-select pl-filter<?= $class !== '' ? ' ' . e($class) : '' ?>" data-menu data-filter="<?= e($name) ?>">
    <summary class="custom-select__btn">
      <span class="pl-filter__name"><?= e($label) ?>:</span>
      <span class="custom-select__label"><?= e(isset($options[$current]) ? $options[$current][0] : '—') ?></span>
      <i class="fa-solid fa-chevron-down custom-select__chevron" aria-hidden="true"></i>
    </summary>
    <div class="custom-select__pop">
      <?php foreach ($options as $value => [$text, $href]): $on = (string)$value === $current; ?>
        <a class="custom-select__opt<?= $on ? ' is-selected' : '' ?>" href="<?= e($href) ?>"<?= $on ? ' aria-current="true"' : '' ?>><span class="custom-select__opt-label"><?= e($text) ?></span></a>
      <?php endforeach; ?>
    </div>
  </details>
<?php };

$choices = function (string $key, string $all, array $items) use ($links): array {
    $out = [0 => [$all, $links->url([$key => null])]];
    foreach ($items as $item) $out[(int)$item['id']] = [(string)$item['name'], $links->url([$key => (int)$item['id']])];
    return $out;
};
// Same `status` parameter as the tabs above: one state, two ways to change it.
$statuses = [];
foreach ($tabs as $code => $text) $statuses[$code] = [$text, $links->url(['status' => $code])];
$days = [];
foreach ([0 => t('projects.list.days_any'), 7 => t('projects.list.days_7'), 30 => t('projects.list.days_30'), 90 => t('projects.list.days_90')] as $n => $text) {
    $days[$n] = [$text, $links->url(['days' => $n])];
}
$sorts = [];
foreach ([
    'last_activity' => t('projects.list.sort_activity'), 'name' => t('projects.list.sort_name'), 'id' => t('projects.list.col_id'),
    'created' => t('projects.list.sort_created'), 'progress' => t('projects.list.sort_progress'),
] as $key => $text) $sorts[$key] = [$text, $links->url(['sort' => $key])];
if ($f['sort'] === 'status') $sorts['status'] = [t('projects.list.col_status'), $links->url(['sort' => 'status'])];
$flipped = $f['dir'] === 'asc' ? 'desc' : 'asc';
$selected = $f['q'] !== '' || $f['client'] > 0 || $f['tag'] > 0 || $f['days'] > 0
    || $f['sort'] !== \App\Repository\ProjectListQuery::DEFAULT_SORT || $f['dir'] !== 'desc';
?>
<?php $active = ($f['client'] > 0) + ($f['tag'] > 0) + ($f['days'] > 0); ?>
<div class="pl-bar" data-filter-bar>
  <form method="get" action="/projects" class="kanban-search kanban-search--with-submit pl-search" role="search">
    <?php $keep = $links->params(['q' => null]); foreach ($keep as $k => $v): ?>
      <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
    <?php endforeach; ?>
    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
    <input class="input input--inline" name="q" maxlength="100" placeholder="<?= e(t('projects.search_placeholder')) ?>" aria-label="<?= e(t('projects.search_placeholder')) ?>" value="<?= e($f['q']) ?>" data-project-search>
    <kbd class="pl-kbd" aria-hidden="true">/</kbd>
    <button type="submit" class="kanban-search__submit" aria-label="<?= e(t('common.search')) ?>"><i class="fa-solid fa-arrow-right"></i></button>
  </form>
  <div class="pl-fold">
  <button type="button" class="btn btn--secondary pl-toggle" data-action="toggle-filters" aria-expanded="false" aria-controls="pl-filters">
    <i class="fa-solid fa-sliders" aria-hidden="true"></i> <span class="pl-toggle__text"><?= e(t('projects.list.filters')) ?></span><?php if ($active): ?> <span class="pl-toggle__n"><?= $active ?></span><?php endif; ?>
  </button>
  <div class="pl-filters" id="pl-filters">
  <?php
  if ($clients !== null) $dropdown('client', t('projects.list.filter_client'), $choices('client', t('projects.list.any'), $clients), (string)$f['client']);
  $dropdown('tag', t('projects.list.filter_tag'), $choices('tag', t('projects.list.any'), $tags), (string)$f['tag']);
  $dropdown('status', t('projects.list.col_status'), $statuses, $f['status']);
  $dropdown('days', t('projects.list.filter_days'), $days, (string)$f['days']);
  ?>
  <?php if ($selected): ?><a class="btn btn--ghost pl-reset" href="<?= e($resetUrl) ?>" title="<?= e(t('common.reset')) ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i> <span><?= e(t('common.reset')) ?></span></a><?php endif; ?>
  </div>
  </div>
  <div class="pl-bar__end">
    <div class="pl-sort">
      <?php $dropdown('sort', t('projects.list.sort_label'), $sorts, $f['sort'], 'pl-filter--end'); ?>
      <a class="btn btn--secondary pl-dir" href="<?= e($links->url(['sort' => $f['sort'], 'dir' => $flipped])) ?>"
         aria-label="<?= e($f['dir'] === 'asc' ? t('projects.list.dir_asc') : t('projects.list.dir_desc')) ?>"
         title="<?= e($f['dir'] === 'asc' ? t('projects.list.dir_asc') : t('projects.list.dir_desc')) ?>">
        <i class="fa-solid <?= $f['dir'] === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down' ?>" aria-hidden="true"></i>
      </a>
    </div>
    <div class="pl-viewsw" role="group" aria-label="<?= e(t('projects.list.view_aria')) ?>">
      <?php foreach (['list' => ['fa-list', t('projects.list.view_list')], 'cards' => ['fa-table-cells-large', t('projects.list.view_cards')]] as $v => [$ico, $text]): ?>
        <a class="pl-viewsw__opt<?= $mode === $v ? ' is-active' : '' ?>" title="<?= e($text) ?>" href="<?= e($links->url(['view' => $v, 'page' => $page])) ?>"<?= $mode === $v ? ' aria-current="true"' : '' ?>>
          <i class="fa-solid <?= $ico ?>" aria-hidden="true"></i> <span><?= e($text) ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>
