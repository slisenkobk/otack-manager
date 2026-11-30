<?php
// Board / List / Analytics (admin only: $money) segmented control. Inputs: $view ('board'|'list'|'analytics'), $money, $extra (other query params to keep: project, …).
$keep = array_diff_key((array)($extra ?? []), array_flip(['view', 'page', 'new', 'period']));
$href = fn(string $v) => '/crm' . (($q = http_build_query($v !== 'board' ? ['view' => $v] + $keep : $keep)) !== '' ? '?' . $q : '');
?>
<nav class="crm-viewsw" aria-label="<?= e(t('crm.list.view_aria')) ?>">
  <a class="crm-viewsw__opt<?= $view === 'board' ? ' is-active' : '' ?>" href="<?= e($href('board')) ?>"<?= $view === 'board' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-table-columns" aria-hidden="true"></i> <?= e(t('crm.list.view_board')) ?></a>
  <a class="crm-viewsw__opt<?= $view === 'list' ? ' is-active' : '' ?>" href="<?= e($href('list')) ?>"<?= $view === 'list' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-list" aria-hidden="true"></i> <?= e(t('crm.list.view_list')) ?></a>
  <?php if (!empty($money)): ?>
  <a class="crm-viewsw__opt<?= $view === 'analytics' ? ' is-active' : '' ?>" href="<?= e($href('analytics')) ?>"<?= $view === 'analytics' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-chart-column" aria-hidden="true"></i> <?= e(t('crm.analytics.view')) ?></a>
  <?php endif; ?>
</nav>
