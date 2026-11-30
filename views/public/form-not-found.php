<?php
header('Content-Type: text/html; charset=utf-8');
http_response_code(404);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(app_name()) ?> - Form not found</title>
<link rel="stylesheet" href="/assets/css/tokens.css">
<link rel="stylesheet" href="/assets/css/base.css">
<link rel="stylesheet" href="/assets/css/layout.css">
<link rel="stylesheet" href="/assets/css/layout-content.css">
<link rel="stylesheet" href="/assets/css/forms.css">
<link rel="stylesheet" href="/assets/css/kanban.css">
<link rel="stylesheet" href="/assets/css/briefs.css">
<link rel="stylesheet" href="/assets/css/buttons-sections.css">
<link rel="stylesheet" href="/assets/css/cards-panels.css">
<link rel="stylesheet" href="/assets/css/modal-toast.css">
<link rel="stylesheet" href="/assets/css/utilities.css">
<link rel="stylesheet" href="/assets/css/polish.css">
<link rel="stylesheet" href="/assets/css/widgets.css">
<link rel="stylesheet" href="/assets/css/sweep.css">
<style nonce="<?= e(csp_nonce()) ?>">
  body { background: var(--paper); min-height: 100vh; display: grid; place-items: center; padding: 40px; }
  .pf-404 { max-width: 480px; text-align: center; color: var(--ink-3); }
  .pf-404 h1 { font-size: 22px; color: var(--ink-2); margin: 0 0 10px; }
</style>
</head>
<body>
  <div class="pf-404">
    <h1>This form is not available</h1>
    <p>The link may be wrong, or the form has been archived. Please contact the person who shared the link.</p>
  </div>
</body>
</html>
