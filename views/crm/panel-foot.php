<?php // Bottom bar of the CRM side drawers: how the changes are saved + "Done" (panel-foot.js). ?>
<footer class="crm-panel__foot">
  <p class="crm-panel__status" data-panel-status="auto">
    <span class="crm-panel__status-dot" aria-hidden="true"></span>
    <span role="status" data-panel-status-text><?= e(t('js.panel_foot.auto')) ?></span>
  </p>
  <button type="button" class="btn btn--primary" data-panel-done><?= e(t('crm.panel.done')) ?></button>
</footer>
