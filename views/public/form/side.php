<?php
// Left column (header on narrow screens). In scope: $form, $contact, $introOpen.
?>
<header class="pf-side">
  <p class="pf-brand"><?= e(app_name()) ?></p>
  <h1 class="pf-name"><?= linkify((string)$form['title']) ?></h1>
  <?php if (!empty($form['description'])): ?>
    <div class="pf-reveal pf-intro-box<?= $introOpen ? ' is-open' : '' ?>"><div>
      <?php // Sanitised here, at the render site, so the claim holds no matter which write path produced the row. ?>
      <div class="pf-intro rich-text"><?= \App\Service\HtmlSanitizer::clean((string)$form['description']) ?></div>
    </div></div>
  <?php endif; ?>
  <?php if ($contact): ?>
    <div class="pf-company" role="group" aria-label="<?= e(t('public_form.contact_info')) ?>"><?php require __DIR__ . '/company.php'; ?></div>
  <?php endif; ?>
</header>
