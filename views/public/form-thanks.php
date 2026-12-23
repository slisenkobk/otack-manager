<?php
$saved   = $saved ?? true;
$contact = $contact ?? [];
$answers = $answers ?? [];
$code    = $saved ? (string)($promo_code ?? '') : '';
$label   = (string)($promo_label ?? '') !== '' ? (string)$promo_label : t('public_form.promo.label');
// The author's own message replaces the line under the heading.
$custom  = trim((string)($form['success_message'] ?? ''));
$title   = app_name() . ' - ' . t('public_form.thanks_title');
$icon    = require __DIR__ . '/form/icon.php';
$introOpen = false;
require __DIR__ . '/form/head.php';
?>
<body class="pf-body">
<div class="pf">
  <div class="pf-page" data-done>
    <?php require __DIR__ . '/form/side.php'; ?>
    <main class="pf-main">
      <div class="pf-form">
        <section class="pf-step" data-pf-thanks>
          <div class="pf-seal" aria-hidden="true"><?= str_repeat('<i></i>', 14) ?><span><svg viewBox="0 0 48 48"><path d="m13 25 8 8 15-17"/></svg></span></div>
          <h2 tabindex="-1"><?= e(t('public_form.thanks_title')) ?></h2>
          <p class="pf-lead"><?= e($custom !== '' ? $custom : t('public_form.thanks_body')) ?></p>
          <?php if ($code !== ''): ?>
            <div class="pf-q">
              <p class="pf-label"><?= e($label) ?></p>
              <button type="button" class="pf-code" data-copy data-copied="<?= e(t('public_form.promo.copied')) ?>" data-selected="<?= e(t('public_form.promo.selected')) ?>">
                <strong><?= e($code) ?></strong>
                <span class="pf-btn" aria-live="polite"><?= $icon('copy') ?><?= $icon('ok') ?><span><?= e(t('public_form.promo.copy')) ?></span></span>
              </button>
            </div>
          <?php elseif ($answers): ?>
            <section class="pf-sent">
              <h3><?= e(t('public_form.sent_title')) ?></h3>
              <dl>
                <?php foreach ($answers as $a): ?>
                  <div><dt><?= e((string)$a['label']) ?></dt><dd><?= e((string)$a['value']) ?></dd></div>
                <?php endforeach; ?>
              </dl>
            </section>
          <?php endif; ?>
        </section>
      </div>
    </main>
    <?php if ($contact): ?>
      <footer class="pf-foot pf-company" role="group" aria-label="<?= e(t('public_form.contact_info')) ?>"><?php require __DIR__ . '/form/company.php'; ?></footer>
    <?php endif; ?>
  </div>
</div>
<?= \App\Http\FrameEmbed::scriptTag($form, ($saved ?? true) ? 'nwl-brief-submitted' : null) ?>
</body>
</html>
