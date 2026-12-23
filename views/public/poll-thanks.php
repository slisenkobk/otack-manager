<?php
header('Content-Type: text/html; charset=utf-8');
$variant = $variant ?? 'voted';
$customMessage = isset($poll['success_message']) ? trim((string)$poll['success_message']) : '';
?><!doctype html>
<html lang="<?= e(user_locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(app_name()) ?> - <?= e(t('public_poll.thanks_title')) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= e(app_favicon_href()) ?>">
<?= app_brand_style_tag() ?>
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/base.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/layout.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/layout-content.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/form-builder.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/forms.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/kanban.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/briefs.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/buttons-sections.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/cards-panels.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/modal-toast.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/dialogs.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/utilities.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/polish.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/widgets.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/sweep.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/controls.css')) ?>">
<link rel="stylesheet" href="/assets/vendor/fontawesome/css/all.min.css">
<style nonce="<?= e(csp_nonce()) ?>">
  body { background:
    radial-gradient(circle at 1px 1px, rgba(26,22,18,.06) 1px, transparent 0) 0 0/16px 16px,
    var(--paper);
    min-height: 100vh; display: grid; place-items: center; padding: 40px;
  }
  .pf-thanks {
    max-width: 560px; background: var(--bg-elevated); border: 1px solid var(--rule);
    border-radius: var(--radius); padding: 48px 40px; text-align: center;
  }
  .pf-thanks i { font-size: 48px; color: var(--accent); margin-bottom: 18px; }
  .pf-thanks h1 { font-size: 24px; margin: 0 0 10px; font-weight: 700; }
  .pf-thanks p { color: var(--ink-3); line-height: 1.5; margin: 0; }
  .pf-thanks--solo p { font-size: 22px; line-height: 1.4; color: var(--ink); font-weight: 500; }
</style>
</head>
<body>
  <div class="pf-thanks<?= ($variant === 'voted' && $customMessage !== '') ? ' pf-thanks--solo' : '' ?>">
    <?php if ($variant === 'already-voted'): ?>
      <i class="fa-solid fa-circle-info"></i>
      <h1><?= e(t('public_poll.already_voted_title')) ?></h1>
      <p><?= e(t('public_poll.already_voted_body')) ?></p>
    <?php else: ?>
      <i class="fa-solid fa-circle-check"></i>
      <?php if ($customMessage !== ''): ?>
        <p class="whitespace-pre-line"><?= linkify($customMessage) ?></p>
      <?php else: ?>
        <h1><?= e(t('public_poll.thanks_title')) ?></h1>
        <p><?= e(t('public_poll.thanks_body')) ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
<?= \App\Http\FrameEmbed::scriptTag($poll, ($variant ?? '') === 'already-voted' || !($saved ?? true) ? null : 'nwl-poll-voted') ?>
</body>
</html>
