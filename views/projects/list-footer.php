<?php
// Under the list: what is shown, rows per page, pages. Inputs: $rows, $total, $page, $pages, $f, $links.
use App\Repository\ProjectListQuery;

$from = ($page - 1) * $f['per_page'] + 1;
?>
<div class="pl-foot">
  <p class="pl-foot__count" role="status"><?= e(t('projects.list.shown', ['from' => $from, 'to' => $from + count($rows) - 1, 'total' => $total])) ?></p>
  <details class="custom-select pl-filter pl-filter--up" data-menu data-filter="per_page">
    <summary class="custom-select__btn">
      <span class="pl-filter__name"><?= e(t('projects.list.per_page')) ?>:</span>
      <span class="custom-select__label"><?= (int)$f['per_page'] ?></span>
      <i class="fa-solid fa-chevron-down custom-select__chevron" aria-hidden="true"></i>
    </summary>
    <div class="custom-select__pop">
      <?php foreach (ProjectListQuery::PER_PAGE as $n): $on = $n === $f['per_page']; ?>
        <a class="custom-select__opt<?= $on ? ' is-selected' : '' ?>" href="<?= e($links->url(['per_page' => $n])) ?>"<?= $on ? ' aria-current="true"' : '' ?>><span class="custom-select__opt-label"><?= $n ?></span></a>
      <?php endforeach; ?>
    </div>
  </details>
  <?php
    $hrefBuilder = fn(int $p): string => $links->url(['page' => $p]);
    require APP_ROOT . '/views/partials/pagination.php';
  ?>
</div>
