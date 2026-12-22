<?php
// History tab. Inputs: $history (list of {at (ISO), actor, text}, newest first), $historyNext (rows to ask for next, 0 = all shown).
?>
<ol class="crm-panel__history crm-panel__list" data-panel-history>
  <?php foreach ($history as $h): ?>
    <li class="crm-panel__history-item">
      <time class="crm-panel__history-at" datetime="<?= e($h['at']) ?>"><?= e(fmt_datetime($h['at'])) ?></time>
      <span class="crm-panel__history-actor"><?= e($h['actor']) ?></span>
      <span class="crm-panel__history-text"><?= e($h['text']) ?></span>
    </li>
  <?php endforeach; ?>
  <?php if (!$history): ?><li class="crm-panel__empty" data-empty><?= e(t('crm.panel.history.empty')) ?></li><?php endif; ?>
</ol>
<?php if ($historyNext > 0): ?>
  <button type="button" class="btn btn--secondary btn--sm crm-panel__more" data-history-more="<?= (int)$historyNext ?>"><?= e(t('common.load_more')) ?></button>
<?php endif; ?>
