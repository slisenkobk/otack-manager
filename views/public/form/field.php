<?php
// One question of the public form. In scope: $f, $values, $errors, $icon.
$k       = (string)$f['key'];
$type    = (string)$f['type'];
$val     = $values[$k] ?? '';
$err     = (string)($errors[$k] ?? '');
$req     = !empty($f['required']);
$options = (array)($f['options'] ?? []);
$when    = $f['show_if'] ?? null;
$optional = $req ? '' : ' <span class="pf-opt">' . e(t('public_form.optional')) . '</span>';
$invalid  = $err !== '' ? ' aria-invalid="true"' : '';
// The error box is always there: the script only fills it and opens it.
$errorBox = '<div class="pf-reveal pf-errbox' . ($err !== '' ? ' is-open' : '') . '"><div><p class="pf-err" id="e-' . e($k) . '">'
    . $icon('err') . '<span>' . e($err) . '</span></p></div></div>';
$attrs = 'class="pf-input" id="f-' . e($k) . '" name="' . e($k) . '" aria-describedby="e-' . e($k) . '"'
    . ($req ? ' aria-required="true"' : '') . $invalid;
?>
<?php if ($when): ?>
<div class="pf-reveal pf-when<?= in_array($when['option'], (array)($values[$when['field']] ?? []), true) ? ' is-open' : '' ?>" data-when="<?= e($when['field']) ?>" data-option="<?= e($when['option']) ?>"><div>
<?php endif; ?>
<?php if ($type === 'radio' || $type === 'checkbox'): ?>
  <fieldset class="pf-q<?= $err !== '' ? ' pf-bad' : '' ?>" data-k="<?= e($k) ?>" data-type="<?= e($type) ?>"<?= $req ? ' data-req' : '' ?><?= $type === 'checkbox' ? ' data-many' : '' ?> aria-describedby="e-<?= e($k) ?>">
    <legend class="pf-label"><?= linkify_named((string)$f['label']) ?><?= $optional ?></legend>
    <div class="pf-tiles" data-n="<?= count($options) ?>">
      <?php foreach ($options as $option): ?>
        <label class="pf-tile">
          <input type="<?= e($type) ?>" name="<?= e($k) ?><?= $type === 'checkbox' ? '[]' : '' ?>" value="<?= e($option) ?>"<?= in_array($option, (array)$val, true) ? ' checked' : '' ?><?= $invalid ?>>
          <span class="pf-mark"><?= $icon('ok') ?></span>
          <span><?= e($option) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <?= $errorBox ?>
  </fieldset>
<?php else: ?>
  <div class="pf-q<?= $err !== '' ? ' pf-bad' : '' ?>" data-k="<?= e($k) ?>" data-type="<?= e($type) ?>"<?= $req ? ' data-req' : '' ?>>
    <label class="pf-label" for="f-<?= e($k) ?>"><?= linkify_named((string)$f['label']) ?><?= $optional ?></label>
    <?php if ($type === 'textarea'): ?>
      <textarea <?= $attrs ?> rows="3"><?= e((string)$val) ?></textarea>
    <?php elseif ($type === 'select'): ?>
      <select <?= $attrs ?>>
        <option value=""><?= e(t('public_form.pick')) ?></option>
        <?php foreach ($options as $option): ?>
          <option value="<?= e($option) ?>"<?= $val === $option ? ' selected' : '' ?>><?= e($option) ?></option>
        <?php endforeach; ?>
      </select>
    <?php else:
      $inputType = match ($type) { 'email' => 'email', 'phone' => 'tel', 'number' => 'number', default => 'text' };
      $extra = match (true) {
          $type === 'email'  => ' autocomplete="email"',
          $type === 'phone'  => ' autocomplete="tel"',
          $type === 'number' => ' min="0" inputmode="numeric"',
          $k === 'name'      => ' autocomplete="name"',
          default            => '',
      };
    ?>
      <input <?= $attrs ?> type="<?= $inputType ?>" value="<?= e((string)$val) ?>"<?= $extra ?>>
    <?php endif; ?>
    <?= $errorBox ?>
  </div>
<?php endif; ?>
<?php if ($when): ?>
</div></div>
<?php endif; ?>
