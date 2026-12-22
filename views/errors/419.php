<?php // Inputs: backUrl — same-host path of the page the form was on. ?>
<div class="empty-state--simple">
  <div class="metric-display">419</div>
  <h1 class="fz-24 fw-600 page-section-title"><?= e(t('errors.419.title')) ?></h1>
  <p class="text-ink-2 fz-15"><?= e(t('errors.419.body')) ?></p>
  <a href="/login" class="cta-underline"><?= e(t('auth.sign_in')) ?></a>
  &nbsp;
  <a href="<?= e($backUrl) ?>" class="cta-underline"><?= e(t('errors.419.back')) ?></a>
</div>
