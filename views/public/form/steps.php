<?php
// Every step with its questions. Without JS they all show one under another.
// In scope: $fields, $steps ([] = one page), $values, $errors, $openStep, $icon.
$groups = $steps
    ? \App\Service\FormDefinition::fieldsByStep($fields, $steps)
    : ['' => $fields];
$heads = $steps ? array_column($steps, null, 'id') : ['' => ['title' => t('public_form.your_answers')]];
$open  = $steps ? (string)($openStep ?? $steps[0]['id']) : '';
// Email and phone that follow each other share a row.
$small = fn(?array $f): bool => $f !== null && in_array($f['type'], ['email', 'phone'], true) && empty($f['show_if']);

foreach ($groups as $id => $group):
  $head = $heads[$id];
?>
  <section class="pf-step<?= (string)$id === $open ? ' is-on' : '' ?>"<?= !empty($head['required']) ? ' data-must' : '' ?>>
    <h2 tabindex="-1"><?= linkify_named((string)($head['title'] ?? '')) ?></h2>
    <?php for ($i = 0, $n = count($group); $i < $n; $i++):
      $f = $group[$i];
      $next = $group[$i + 1] ?? null;
      if ($small($f) && $small($next) && $f['type'] !== $next['type']): ?>
        <div class="pf-pair">
          <?php require __DIR__ . '/field.php'; $f = $next; require __DIR__ . '/field.php'; $i++; ?>
        </div>
      <?php else: require __DIR__ . '/field.php'; endif; ?>
    <?php endfor; ?>
    <?php if (($head['note'] ?? '') !== ''): ?><p class="pf-note"><?= linkify_named((string)$head['note']) ?></p><?php endif; ?>
  </section>
<?php endforeach; ?>
