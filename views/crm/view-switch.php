<?php
// Board / List segmented control. Inputs: $view ('board'|'list'), $extra (other query params to keep: project, …).
$keep = array_diff_key((array)($extra ?? []), array_flip(['view', 'page', 'new']));
$href = fn(string $v) => '/crm' . (($q = http_build_query($v === 'list' ? ['view' => 'list'] + $keep : $keep)) !== '' ? '?' . $q : '');
?>
<nav class="crm-viewsw" aria-label="<?= e(t('crm.list.view_aria')) ?>">
  <a class="crm-viewsw__opt<?= $view === 'board' ? ' is-active' : '' ?>" href="<?= e($href('board')) ?>"<?= $view === 'board' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-table-columns" aria-hidden="true"></i> <?= e(t('crm.list.view_board')) ?></a>
  <a class="crm-viewsw__opt<?= $view === 'list' ? ' is-active' : '' ?>" href="<?= e($href('list')) ?>"<?= $view === 'list' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-list" aria-hidden="true"></i> <?= e(t('crm.list.view_list')) ?></a>
</nav>
