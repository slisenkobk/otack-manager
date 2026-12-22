<?php
// Theme preference: user profile (users.theme) -> cookie 'theme' -> auto,
// see theme_resolve(). Explicit choices
// (light/dark) get rendered as `data-theme="…"` here; 'auto' (or unset)
// leaves the attribute off so theme-init.js (loaded synchronously in
// <head> below) can stamp it from `prefers-color-scheme` before CSS
// evaluates. CSS-6 dropped the `@media` block that used to handle this
// purely in CSS, so JS is now the single source of truth.
// data-theme-pref carries the resolved choice (incl. 'auto') so theme-init.js
// does not fall back to a stale cookie when the profile says otherwise.
$themePref = theme_resolve();
$themeAttr = ($themePref === 'auto' ? '' : ' data-theme="' . $themePref . '"') . ' data-theme-pref="' . $themePref . '"';
?>
<!doctype html>
<html lang="<?= e(user_locale()) ?>"<?= $themeAttr ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(app_name() . (!empty($title) ? ' - ' . $title : '')) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= e(app_favicon_href()) ?>">
<link rel="preload" as="font" type="font/woff2" href="/assets/fonts/manrope-latin.woff2" crossorigin>
<link rel="preload" as="font" type="font/woff2" href="/assets/fonts/manrope-cyrillic.woff2" crossorigin>
<link rel="preload" as="font" type="font/woff2" href="/assets/fonts/jetbrainsmono-latin.woff2" crossorigin>
<?php // Synchronous in <head> so data-theme is stamped on <html> BEFORE the CSS below evaluates — prevents a light/dark flash for users with cookie=auto. See public/assets/js/theme-init.js. ?>
<script src="<?= e(asset_url('/assets/js/theme-init.js')) ?>"></script>
<?= js_import_map() ?>
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/base.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/layout.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/layout-content.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/form-builder.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/forms.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/kanban.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/kanban-board.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/kanban-badges.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/kanban-task.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/briefs.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/buttons-sections.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/cards-panels.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/modal-toast.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/dialogs.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/utilities.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/polish.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/widgets.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/tables.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/sidebar-touch.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/sweep.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/compass.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/knowledge.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/knowledge-editor.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/participants.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-settings.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-clients.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-board.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/board-strips.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-panel.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-finance.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-payments.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-list.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-analytics.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/crm-dashboard.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/projects-list.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/list-table.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/admin-ux.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/admin-look.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/controls.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/skeleton.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/sticky-aside.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/motion.css')) ?>">
<?= app_brand_style_tag() ?>
<link rel="stylesheet" href="/assets/vendor/fontawesome/css/all.min.css">
<meta name="csrf-token" content="<?= e($csrfToken ?? '') ?>">
<meta name="upload-max-image" content="<?= e(\App\App::env('UPLOAD_MAX_IMAGE', '5242880')) ?>">
<meta name="upload-max-file"  content="<?= e(\App\App::env('UPLOAD_MAX_FILE',  '52428800')) ?>">
<?php
  // Locale list for JS modals (user create/edit dropdown, etc.).
  $localeMeta = [];
  foreach (available_locales() as $code) {
      $localeMeta[] = ['code' => $code, 'name' => locale_display_names()[$code] ?? $code];
  }
?>
<meta name="i18n-locales" content="<?= e(json_encode($localeMeta)) ?>">
<meta name="i18n-locale"  content="<?= e(user_locale()) ?>">
</head>
<body>
<div class="shell" data-shell>
  <div class="mobile-nav-backdrop" data-mobile-nav-backdrop hidden></div>
  <?= $sidebar ?? '' ?>
  <main class="main">
    <?= $topbar ?? '' ?>
    <div class="body-wrap is-entering"><?= $content ?></div>
  </main>
</div>
<?php require APP_ROOT . '/views/partials/modal-root.php'; ?>
<?php require APP_ROOT . '/views/partials/toast-root.php'; ?>
<?php require APP_ROOT . '/views/partials/lightbox-root.php'; ?>
<script type="module" src="<?= e(asset_url('/assets/js/theme.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/page-enter.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/sticky-aside.js')) ?>"></script>
<?php // Dynamic style bridge — copies `data-bg` / `data-tag-color` / `data-width-pct`
      // / `data-height-pct` / `data-color` onto inline CSS properties via
      // `el.style.setProperty(...)`. CSP `style-src` does not govern these JS
      // writes, so it's the carrier for per-row colour/width values that used
      // to be emitted as `style=""`. See Wave 9.1e Task 3 / S-6 prep. ?>
<script type="module" src="<?= e(asset_url('/assets/js/dynamic-style.js')) ?>"></script>
<?php
  // JS i18n channel: emit only the js.* slice of the current catalog onto
  // window.__t so client modules call t('js.toast.saved') instead of
  // hard-coding EN literals. JSON_HEX_* flags neutralise any `</script>`,
  // `&`, quote, or apostrophe inside a translation so it can't break out
  // of the inline script tag.
  $__jsLocale = [];
  foreach (i18n_catalog() as $__k => $__v) {
      if (is_string($__v) && str_starts_with($__k, 'js.')) $__jsLocale[$__k] = $__v;
  }
?>
<script type="application/json" id="i18n-js"><?= json_encode($__jsLocale, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php // Three site-wide modules: load without the asset_version query so the URL
      // matches what page-level modules use when they `import './ui.js'`. ES
      // modules dedup by URL — keeping them on the same canonical path is what
      // lets us drop the old `window.__otack*Init` guards. These files change
      // rarely; production deploys that touch them should bust browser cache
      // via the HTTP layer (nginx ETag / Cache-Control) rather than `?v=`. ?>
<script type="module" src="<?= e(asset_url('/assets/js/ui.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/wysiwyg.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/sidebar-groups.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/tabs-scroll.js')) ?>"></script>
</body>
</html>
