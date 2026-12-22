<?php
// The company's contact lines. In scope: $contact (FormContactBlock rows).
foreach ($contact as $row): ?>
  <?php if ($row['kind'] === 'company'): ?>
    <b><?= e($row['value']) ?></b>
  <?php elseif ($row['kind'] === 'email'): ?>
    <a href="mailto:<?= e($row['value']) ?>"><?= e($row['value']) ?></a>
  <?php elseif ($row['kind'] === 'phone'): ?>
    <a href="tel:<?= e(preg_replace('/[^\d+]/', '', $row['value'])) ?>"><?= e($row['value']) ?></a>
  <?php elseif ($row['kind'] === 'note'): ?>
    <div class="pf-company__note rich-text"><?= $row['value'] /* server-sanitised HTML */ ?></div>
  <?php else: ?>
    <p><?= nl2br(e($row['value'])) ?></p>
  <?php endif; ?>
<?php endforeach; ?>
