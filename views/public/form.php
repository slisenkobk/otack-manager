<?php
// Self-contained public form page. The server draws every step; public-form.js
// turns them into one-at-a-time steps.
$errors  = $errors ?? [];
$values  = $values ?? [];
$contact = $contact ?? [];
$steps   = $steps ?? [];
$notice  = $notice ?? null;
$title   = app_name() . ' - ' . $form['title'];
$icon    = require __DIR__ . '/form/icon.php';
$openIndex = max(0, (int)array_search($openStep ?? null, array_column($steps, 'id'), true));
$introOpen = $openIndex === 0;
$submitText = !empty($hasPromo) ? t('public_form.submit_promo') : t('public_form.submit');
require __DIR__ . '/form/head.php';
?>
<body class="pf-body">
<div class="pf">
  <div class="pf-page"<?= $steps ? '' : ' data-plain' ?>>
    <?php require __DIR__ . '/form/side.php'; ?>
    <main class="pf-main">
      <form class="pf-form" method="post" action="/f/<?= e($form['hash']) ?>" novalidate<?= $steps ? ' data-staged' : '' ?>
        data-next="<?= e(t('public_form.step.next')) ?>"
        data-submit="<?= e($submitText) ?>"
        data-count="<?= e(t('public_form.step.count')) ?>"
        data-msg-required="<?= e(t('public_form.error.required')) ?>"
        data-msg-choice="<?= e(t('public_form.error.choice')) ?>"
        data-msg-choices="<?= e(t('public_form.error.choices')) ?>"
        data-msg-email-required="<?= e(t('public_form.error.email_required')) ?>"
        data-msg-email-invalid="<?= e(t('public_form.error.email_invalid')) ?>"
        data-msg-step="<?= e(t('public_form.error.step')) ?>">
        <?php // Anti-bot honeypot — hidden from sighted users + screen readers. ?>
        <div class="pf-honeypot" aria-hidden="true">
          <label><?= e(t('public_form.honeypot')) ?>
            <input type="text" name="<?= e($honeypot) ?>" tabindex="-1" autocomplete="off">
          </label>
        </div>
        <?php // Anti-bot time-trap — signed timestamp, rejected if too fast. ?>
        <input type="hidden" name="ts"     value="<?= e((string)($trap['ts'] ?? '')) ?>">
        <input type="hidden" name="ts_sig" value="<?= e((string)($trap['sig'] ?? '')) ?>">

        <?php if ($steps): ?>
          <div class="pf-progress" hidden>
            <span class="pf-count"></span>
            <div class="pf-bar" role="progressbar" aria-label="<?= e(t('public_form.step.progress')) ?>" aria-valuemin="1" aria-valuemax="<?= count($steps) ?>"><i></i></div>
          </div>
        <?php endif; ?>

        <?php if ($notice !== null): ?><div class="pf-notice" role="alert"><?= e($notice) ?></div><?php endif; ?>

        <?php require __DIR__ . '/form/steps.php'; ?>

        <div class="pf-go">
          <?php if ($steps): ?>
            <button type="button" class="pf-btn pf-back" data-back aria-label="<?= e(t('public_form.step.back')) ?>" hidden><?= $icon('back') ?><span><?= e(t('public_form.step.back')) ?></span></button>
            <button type="button" class="pf-btn pf-skip" data-skip hidden><?= e(t('public_form.step.skip')) ?></button>
          <?php endif; ?>
          <button type="submit" class="pf-btn pf-next is-last"><span><?= e($submitText) ?></span><?= $icon('next') ?></button>
        </div>
      </form>
    </main>
    <?php if ($contact): ?>
      <footer class="pf-foot pf-company" role="group" aria-label="<?= e(t('public_form.contact_info')) ?>"><?php require __DIR__ . '/form/company.php'; ?></footer>
    <?php endif; ?>
  </div>
</div>
<?= \App\Http\FrameEmbed::scriptTag($form) ?>
</body>
</html>
