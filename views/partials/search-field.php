<?php
// The search field of every page. Input: $search = [placeholder, query, ?action, ?keep (hidden params: name → value),
// ?class, ?attrs (literal attributes of the input), ?kbd, ?button (literal attributes, makes the button type="button")].
// Without 'action' it is a plain block: for a field inside a bigger form or one searched by JS.
$tag = isset($search['action']) ? 'form' : 'div';
?>
<<?= $tag ?> class="search-field<?= !empty($search['class']) ? ' ' . e($search['class']) : '' ?>"<?php if ($tag === 'form'): ?> method="get" action="<?= e($search['action']) ?>" role="search"<?php endif; ?>>
  <?php foreach ($search['keep'] ?? [] as $k => $v): if ((string)$v === '') continue; ?>
    <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
  <?php endforeach; ?>
  <i class="fa-solid fa-magnifying-glass search-field__icon" aria-hidden="true"></i>
  <input class="input input--inline" name="q" <?= $search['attrs'] ?? '' ?> placeholder="<?= e($search['placeholder']) ?>" aria-label="<?= e($search['placeholder']) ?>" value="<?= e($search['query'] ?? '') ?>">
  <?php if (!empty($search['kbd'])): ?><kbd class="search-field__kbd" aria-hidden="true"><?= e($search['kbd']) ?></kbd><?php endif; ?>
  <button <?= isset($search['button']) ? 'type="button" ' . $search['button'] : 'type="submit"' ?> class="search-field__submit" aria-label="<?= e(t('common.search')) ?>"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
</<?= $tag ?>>
