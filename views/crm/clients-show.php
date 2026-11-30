<?php
// Inputs: $client, $contacts, $projects, $finance (admin: amounts + totals), $totals (formatted lines).
$cid = (int)$client['id'];
$blank = ['id' => 0, 'name' => '', 'role' => '', 'phone' => '', 'email' => '', 'is_primary' => 0];
$kinds = ['company' => t('crm_clients.kind.company'), 'person' => t('crm_clients.kind.person')];
$locale = user_locale();
?>
<div class="crm-client" data-crm-client data-id="<?= $cid ?>">
  <a class="crm-back" href="/crm/clients"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> <?= e(t('crm_clients.back')) ?></a>

  <section class="brief brief--wide crm-section" data-section="details">
    <div class="crm-section__head">
      <h2 class="crm-section__title"><?= e(t('crm_clients.details')) ?></h2>
      <span class="crm-saved" data-saved role="status" aria-live="polite"></span>
    </div>
    <div class="crm-fields">
      <label class="crm-field crm-field--name">
        <span class="crm-label"><?= e(t('crm_clients.field.name')) ?></span>
        <input class="input" type="text" maxlength="200" value="<?= e($client['name']) ?>" data-field="name" data-original="<?= e($client['name']) ?>">
      </label>
      <label class="crm-field">
        <span class="crm-label"><?= e(t('crm_clients.field.kind')) ?></span>
        <select class="input" data-field="kind" data-original="<?= e($client['kind']) ?>">
          <?php foreach ($kinds as $code => $label): ?>
            <option value="<?= e($code) ?>"<?= $client['kind'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="crm-field">
        <span class="crm-label"><?= e(t('crm_clients.field.tax_id')) ?></span>
        <input class="input" type="text" maxlength="64" value="<?= e((string)$client['tax_id']) ?>" data-field="tax_id" data-original="<?= e((string)$client['tax_id']) ?>">
      </label>
      <label class="crm-field">
        <span class="crm-label"><?= e(t('crm_clients.field.website')) ?></span>
        <input class="input" type="url" inputmode="url" maxlength="255" placeholder="https://" value="<?= e((string)$client['website']) ?>" data-field="website" data-original="<?= e((string)$client['website']) ?>">
      </label>
      <label class="crm-field crm-field--wide">
        <span class="crm-label"><?= e(t('crm_clients.field.address')) ?></span>
        <textarea class="input crm-textarea" rows="2" maxlength="2000" data-field="address" data-original="<?= e((string)$client['address']) ?>"><?= e((string)$client['address']) ?></textarea>
      </label>
      <label class="crm-field crm-field--wide">
        <span class="crm-label"><?= e(t('crm_clients.field.notes')) ?></span>
        <textarea class="input crm-textarea" rows="4" maxlength="10000" data-field="notes" data-original="<?= e((string)$client['notes']) ?>"><?= e((string)$client['notes']) ?></textarea>
      </label>
    </div>
  </section>

  <section class="brief brief--wide crm-section" data-section="contacts">
    <div class="crm-section__head">
      <h2 class="crm-section__title"><?= e(t('crm_clients.contacts')) ?></h2>
      <span class="crm-saved" data-saved role="status" aria-live="polite"></span>
      <button type="button" class="btn btn--secondary btn--sm" data-add-contact><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_clients.contact.add')) ?></button>
    </div>
    <ul class="crm-contacts" data-contacts<?= $contacts ? '' : ' hidden' ?>
        data-label-primary="<?= e(t('crm_clients.contact.is_primary')) ?>" data-label-make="<?= e(t('crm_clients.contact.make_primary')) ?>">
      <li class="crm-contacts__head" aria-hidden="true">
        <span class="crm-label"><?= e(t('crm_clients.contact.name')) ?></span>
        <span class="crm-label"><?= e(t('crm_clients.contact.role')) ?></span>
        <span class="crm-label"><?= e(t('crm_clients.contact.phone')) ?></span>
        <span class="crm-label"><?= e(t('crm_clients.contact.email')) ?></span>
        <span></span>
      </li>
      <?php foreach ($contacts as $contact) { require __DIR__ . '/clients-contact-row.php'; } ?>
    </ul>
    <p class="muted crm-clients__empty" data-contacts-empty<?= $contacts ? ' hidden' : '' ?>><?= e(t('crm_clients.contacts.empty')) ?></p>
    <template data-tpl="contact"><?php $contact = $blank; require __DIR__ . '/clients-contact-row.php'; ?></template>
  </section>

  <section class="brief brief--wide crm-section" data-section="projects">
    <div class="crm-section__head">
      <h2 class="crm-section__title"><?= e(t('crm_clients.projects')) ?></h2>
    </div>
    <?php if ($finance): ?>
      <div class="crm-totals">
        <span class="crm-label"><?= e(t('crm_clients.totals')) ?></span>
        <?php if ($totals): foreach ($totals as $line): ?>
          <span class="crm-money crm-money--lg"><?= e($line) ?></span>
        <?php endforeach; else: ?><span class="muted">&mdash;</span><?php endif; ?>
        <span class="muted crm-totals__hint"><?= e(t('crm_clients.totals.hint')) ?></span>
      </div>
    <?php endif; ?>
    <?php if (!$projects): ?>
      <p class="muted crm-clients__empty"><?= e(t('crm_clients.projects.empty')) ?></p>
    <?php else: ?>
      <div class="data-table-wrap crm-table-wrap">
        <table class="data-table crm-table">
          <thead>
            <tr>
              <th><?= e(t('crm_clients.col.project')) ?></th>
              <th><?= e(t('crm_clients.col.stage')) ?></th>
              <?php if ($finance): ?><th class="crm-table__num"><?= e(t('crm_clients.col.amount')) ?></th><?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($projects as $p): ?>
              <tr>
                <td class="crm-table__main">
                  <a class="data-table__name crm-table__link" href="/projects/<?= (int)$p['project_id'] ?>"><?= e($p['project_name']) ?></a>
                  <?php if (($p['project_status'] ?? '') === 'archived'): ?>
                    <span class="badge badge--muted"><?= e(project_status_label('archived')) ?></span>
                  <?php endif; ?>
                </td>
                <td data-label="<?= e(t('crm_clients.col.stage')) ?>">
                  <span class="crm-stage"><span class="crm-dot" data-bg="<?= e($p['stage_color']) ?>" aria-hidden="true"></span><?= e($p['stage_name']) ?></span>
                </td>
                <?php if ($finance): ?>
                  <td class="crm-table__num" data-label="<?= e(t('crm_clients.col.amount')) ?>">
                    <span class="crm-money"><?= e(\App\Service\CrmMoney::format((int)$p['amount_minor'], (string)$p['currency'], $locale)) ?></span>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/crm-client-page.js')) ?>"></script>
