<?php
// Cards / List switch. Inputs: $mode ('cards'|'list'), $viewUrl (callable: mode → url).
?>
<div class="pl-viewsw" role="group" aria-label="<?= e(t('projects.list.view_aria')) ?>">
  <?php foreach (['list' => ['fa-list', t('projects.list.view_list')], 'cards' => ['fa-table-cells-large', t('projects.list.view_cards')]] as $v => [$ico, $text]): ?>
    <a class="pl-viewsw__opt<?= $mode === $v ? ' is-active' : '' ?>" title="<?= e($text) ?>" href="<?= e($viewUrl($v)) ?>"<?= $mode === $v ? ' aria-current="true"' : '' ?>>
      <i class="fa-solid <?= $ico ?>" aria-hidden="true"></i> <span><?= e($text) ?></span>
    </a>
  <?php endforeach; ?>
</div>
