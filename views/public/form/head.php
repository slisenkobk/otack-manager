<?php
// <head> shared by the public form pages. In scope: $title (plain text).
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="<?= e(user_locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= e(app_favicon_href()) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/base.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/public-form.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('/assets/css/public-form-thanks.css')) ?>">
<?= app_brand_style_tag() ?>
<?php // Not deferred on purpose: it marks <html> before the first paint, so the no-JS layout never flashes. ?>
<script src="<?= e(asset_url('/assets/js/public-form.js')) ?>"></script>
</head>
