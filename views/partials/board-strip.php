<?php
// Narrow form of an empty board column (board-strips.js). Inputs: $stripName, $stripColor, $stripTotal.
?>
<button type="button" class="board-strip" data-strip aria-expanded="false"
        aria-label="<?= e(t('board_strips.expand', ['name' => $stripName])) ?>">
  <span class="board-strip__dot" data-bg="<?= e($stripColor) ?>" aria-hidden="true"></span>
  <span class="board-strip__n" data-strip-count><?= (int)$stripTotal ?></span>
  <span class="board-strip__name"><?= e($stripName) ?></span>
</button>
