<?php
// Inputs: $contact (id, name, role, phone, email, is_primary). Also rendered blank inside <template>.
$cid = (int)($contact['id'] ?? 0);
$primary = (int)($contact['is_primary'] ?? 0) === 1;
$fields = ['name' => t('crm_clients.contact.name'), 'role' => t('crm_clients.contact.role'),
           'phone' => t('crm_clients.contact.phone'), 'email' => t('crm_clients.contact.email')];
?>
<li class="crm-contact<?= $primary ? ' is-primary' : '' ?>" data-contact data-id="<?= $cid ?>">
  <?php foreach ($fields as $key => $label): $val = (string)($contact[$key] ?? ''); ?>
    <label class="crm-contact__field crm-contact__field--<?= $key ?>">
      <span class="crm-label"><?= e($label) ?></span>
      <input class="input" type="<?= $key === 'email' ? 'email' : ($key === 'phone' ? 'tel' : 'text') ?>"
             maxlength="<?= ['name' => 200, 'role' => 120, 'phone' => 64, 'email' => 190][$key] ?>"
             value="<?= e($val) ?>" data-field="<?= $key ?>" data-original="<?= e($val) ?>">
    </label>
  <?php endforeach; ?>
  <div class="crm-contact__actions">
    <button type="button" class="btn btn--ghost crm-contact__primary" data-primary
            aria-pressed="<?= $primary ? 'true' : 'false' ?>"
            aria-label="<?= e(t($primary ? 'crm_clients.contact.is_primary' : 'crm_clients.contact.make_primary')) ?>"
            title="<?= e(t($primary ? 'crm_clients.contact.is_primary' : 'crm_clients.contact.make_primary')) ?>">
      <i class="<?= $primary ? 'fa-solid' : 'fa-regular' ?> fa-star" aria-hidden="true"></i>
      <span class="crm-contact__primary-text"><?= e(t('crm_clients.contact.primary')) ?></span>
    </button>
    <button type="button" class="btn btn--danger crm-contact__delete" data-delete
            aria-label="<?= e(t('crm_clients.contact.delete')) ?>" title="<?= e(t('crm_clients.contact.delete')) ?>">
      <i class="fa-solid fa-xmark" aria-hidden="true"></i>
    </button>
  </div>
</li>
