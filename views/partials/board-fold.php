<?php
// Folds a manually opened empty column back into a strip (board-strips.js). Input: $stripName.
?>
<button type="button" class="board-fold" data-fold aria-expanded="true" hidden
        aria-label="<?= e(t('board_strips.fold', ['name' => $stripName])) ?>">
  <i class="fa-solid fa-angles-left" aria-hidden="true"></i>
</button>
