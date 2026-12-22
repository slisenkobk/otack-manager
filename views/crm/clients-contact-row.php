<?php
// Inputs: $contact (id, name, role, phone, email, is_primary). Also rendered blank inside <template>.
// One line to read and call; the pencil unfolds the fields (crm-client-drawer.js keeps the line in step).
$cid = (int)($contact['id'] ?? 0);
$primary = (int)($contact['is_primary'] ?? 0) === 1;
$fields = ['name' => t('crm_clients.contact.name'), 'role' => t('crm_clients.contact.role'),
           'phone' => t('crm_clients.contact.phone'), 'email' => t('crm_clients.contact.email')];
$phone = (string)($contact['phone'] ?? ''); $email = (string)($contact['email'] ?? '');
$primaryLabel = $primary ? t('crm_clients.contact.is_primary') : t('crm_clients.contact.make_primary');
?>
<li class="crm-contact<?= $primary ? ' is-primary' : '' ?>" data-contact data-id="<?= $cid ?>">
  <div class="crm-contact__line">
    <div class="crm-contact__who">
      <div><strong data-show="name"><?= e((string)($contact['name'] ?? '')) ?></strong>
      <span class="muted" data-show="role"><?= e((string)($contact['role'] ?? '')) ?></span></div>
      <div><a data-show="phone" href="tel:<?= e(preg_replace('/[^+0-9]/', '', $phone)) ?>"><?= e($phone) ?></a>
      <a data-show="email" href="mailto:<?= e($email) ?>"><?= e($email) ?></a></div>
    </div>
    <div class="crm-contact__actions">
      <button type="button" class="btn btn--ghost btn--sm crm-contact__btn crm-contact__primary" data-primary
              aria-pressed="<?= $primary ? 'true' : 'false' ?>" aria-label="<?= e($primaryLabel) ?>" title="<?= e($primaryLabel) ?>">
        <i class="<?= $primary ? 'fa-solid' : 'fa-regular' ?> fa-star" aria-hidden="true"></i>
      </button>
      <button type="button" class="btn btn--ghost btn--sm crm-contact__btn" data-edit aria-expanded="false"
              aria-label="<?= e(t('common.edit')) ?>" title="<?= e(t('common.edit')) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
      <button type="button" class="btn btn--ghost btn--sm crm-contact__btn crm-contact__delete" data-delete
              aria-label="<?= e(t('crm_clients.contact.delete')) ?>" title="<?= e(t('crm_clients.contact.delete')) ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
    </div>
  </div>
  <div class="crm-panel__fields crm-contact__fields" data-edit-fields hidden>
    <?php foreach ($fields as $key => $label): $val = (string)($contact[$key] ?? ''); ?>
      <label class="crm-panel__field">
        <span class="crm-label"><?= e($label) ?></span>
        <input class="input" type="<?= $key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text') ?>"
               maxlength="<?= ['name' => 200, 'role' => 120, 'phone' => 64, 'email' => 190][$key] ?>"
               value="<?= e($val) ?>" data-field="<?= $key ?>" data-original="<?= e($val) ?>">
      </label>
    <?php endforeach; ?>
  </div>
</li>
