<?php
http_response_code(404);
$title = app_name() . ' - ' . t('public_form.not_found_title');
require __DIR__ . '/form/head.php';
?>
<body class="pf-body">
<div class="pf">
  <main class="pf-lost">
    <p class="pf-brand"><?= e(app_name()) ?></p>
    <h1><?= e(t('public_form.not_found_title')) ?></h1>
    <p><?= e(t('public_form.not_found_body')) ?></p>
  </main>
</div>
</body>
</html>
