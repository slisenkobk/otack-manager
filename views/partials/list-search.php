<?php
// Search field of a list page. Inputs: $action, $placeholder, $query, $keep (hidden params: name → value).
?>
<form method="get" action="<?= e($action) ?>" class="search-field search-field--with-submit pl-search" role="search">
  <?php foreach ($keep ?? [] as $k => $v): if ((string)$v === '') continue; ?>
    <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
  <?php endforeach; ?>
  <i class="fa-solid fa-magnifying-glass muted fz-12" aria-hidden="true"></i>
  <input class="input input--inline" name="q" placeholder="<?= e($placeholder) ?>" aria-label="<?= e($placeholder) ?>" value="<?= e($query ?? '') ?>">
  <button type="submit" class="search-field__submit" aria-label="<?= e(t('common.search')) ?>"><i class="fa-solid fa-arrow-right"></i></button>
</form>
