<?php
// Client card in a side drawer (crm-client-drawer.js). Inputs: $client, $contacts, $projects,
// $finance (admin: amounts + totals), $totals (formatted lines).
// Fields save on blur: [data-field] with [data-original]; sections flash [data-saved].
$cid = (int)$client['id'];
$blank = ['id' => 0, 'name' => '', 'role' => '', 'phone' => '', 'email' => '', 'is_primary' => 0];
$kinds = ['company' => t('crm_clients.kind.company'), 'person' => t('crm_clients.kind.person')];
$locale = user_locale();
$main = $contacts[0] ?? $blank; // the primary contact comes first
$website = (string)$client['website'];
$saved = '<span class="crm-saved" data-saved role="status" aria-live="polite"></span>';
?>
<div class="crm-panel crm-client" data-crm-client data-id="<?= $cid ?>">
  <header class="crm-panel__head">
    <h2 class="crm-panel__title" tabindex="-1" data-panel-title><?= e((string)$client['name']) ?></h2>
    <span class="crm-chip" data-client-kind><?= e($kinds[$client['kind']] ?? (string)$client['kind']) ?></span>
    <button type="button" class="crm-panel__close" data-panel-close aria-label="<?= e(t('crm.panel.close')) ?>">
      <i class="fa-solid fa-xmark" aria-hidden="true"></i>
    </button>
  </header>

  <div class="crm-panel__pane">
    <div class="crm-client__quick" data-client-quick>
      <a class="btn btn--secondary" data-quick="phone" href="tel:<?= e(preg_replace('/[^+0-9]/', '', (string)$main['phone'])) ?>"<?= (string)$main['phone'] === '' ? ' hidden' : '' ?>><i class="fa-solid fa-phone" aria-hidden="true"></i> <?= e(t('crm_clients.quick.call')) ?></a>
      <a class="btn btn--secondary" data-quick="email" href="mailto:<?= e((string)$main['email']) ?>"<?= (string)$main['email'] === '' ? ' hidden' : '' ?>><i class="fa-solid fa-envelope" aria-hidden="true"></i> <?= e(t('crm_clients.quick.write')) ?></a>
      <a class="btn btn--secondary" data-quick="website" href="<?= e($website) ?>" target="_blank" rel="noopener"<?= $website === '' ? ' hidden' : '' ?>><i class="fa-solid fa-globe" aria-hidden="true"></i> <?= e(t('crm_clients.field.website')) ?></a>
    </div>

    <section class="crm-panel__group" data-section="contacts">
      <div class="crm-panel__group-head">
        <h3 class="crm-panel__h"><?= e(t('crm_clients.contacts')) ?></h3>
        <?= $saved ?>
        <button type="button" class="btn btn--secondary btn--sm" data-add-contact><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_clients.contact.add')) ?></button>
      </div>
      <ul class="crm-contacts" data-contacts<?= $contacts ? '' : ' hidden' ?>
          data-label-primary="<?= e(t('crm_clients.contact.is_primary')) ?>" data-label-make="<?= e(t('crm_clients.contact.make_primary')) ?>">
        <?php foreach ($contacts as $contact) { require __DIR__ . '/clients-contact-row.php'; } ?>
      </ul>
      <p class="muted crm-clients__empty" data-contacts-empty<?= $contacts ? ' hidden' : '' ?>><?= e(t('crm_clients.contacts.empty')) ?></p>
      <template data-tpl="contact"><?php $contact = $blank; require __DIR__ . '/clients-contact-row.php'; ?></template>
    </section>

    <section class="crm-panel__group" data-section="projects">
      <div class="crm-panel__group-head">
        <h3 class="crm-panel__h"><?= e(t('crm_clients.projects')) ?></h3>
        <?php if ($finance && $totals): ?>
          <span class="crm-client__totals" title="<?= e(t('crm_clients.totals.hint')) ?>">
            <span class="muted"><?= e(t('crm_clients.totals')) ?></span>
            <?php foreach ($totals as $line): ?><strong><?= e($line) ?></strong><?php endforeach; ?>
          </span>
        <?php endif; ?>
      </div>
      <?php if (!$projects): ?>
        <p class="muted crm-clients__empty"><?= e(t('crm_clients.projects.empty')) ?></p>
      <?php else: ?>
        <ul class="crm-client__projects">
          <?php foreach ($projects as $p): ?>
            <li>
              <a class="crm-client__project" href="/projects/<?= (int)$p['project_id'] ?>"><?= e((string)$p['project_name']) ?></a>
              <?php if (($p['project_status'] ?? '') === 'archived'): ?><span class="badge badge--muted"><?= e(project_status_label('archived')) ?></span><?php endif; ?>
              <span class="crm-stage"><span class="crm-dot" data-bg="<?= e((string)$p['stage_color']) ?>" aria-hidden="true"></span><?= e((string)$p['stage_name']) ?></span>
              <?php if ($finance): ?><span class="crm-money"><?= (int)$p['amount_minor'] > 0 ? e(\App\Service\CrmMoney::format((int)$p['amount_minor'], (string)$p['currency'], $locale)) : '&mdash;' ?></span><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="crm-panel__group" data-section="details">
      <div class="crm-panel__group-head">
        <h3 class="crm-panel__h"><?= e(t('crm_clients.details')) ?></h3>
        <?= $saved ?>
      </div>
      <div class="crm-panel__fields">
        <label class="crm-panel__field crm-panel__field--wide">
          <span class="crm-label"><?= e(t('crm_clients.field.name')) ?></span>
          <input class="input" type="text" maxlength="200" value="<?= e((string)$client['name']) ?>" data-field="name" data-original="<?= e((string)$client['name']) ?>">
        </label>
        <label class="crm-panel__field">
          <span class="crm-label"><?= e(t('crm_clients.field.kind')) ?></span>
          <select class="input" data-field="kind" data-original="<?= e((string)$client['kind']) ?>">
            <?php foreach ($kinds as $code => $label): ?>
              <option value="<?= e($code) ?>"<?= $client['kind'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="crm-panel__field">
          <span class="crm-label"><?= e(t('crm_clients.field.tax_id')) ?></span>
          <input class="input" type="text" maxlength="64" value="<?= e((string)$client['tax_id']) ?>" data-field="tax_id" data-original="<?= e((string)$client['tax_id']) ?>">
        </label>
        <label class="crm-panel__field crm-panel__field--wide">
          <span class="crm-label"><?= e(t('crm_clients.field.website')) ?></span>
          <input class="input" type="url" inputmode="url" maxlength="255" placeholder="https://" value="<?= e($website) ?>" data-field="website" data-original="<?= e($website) ?>">
        </label>
        <label class="crm-panel__field crm-panel__field--wide">
          <span class="crm-label"><?= e(t('crm_clients.field.address')) ?></span>
          <textarea class="input crm-textarea" rows="2" maxlength="2000" data-field="address" data-original="<?= e((string)$client['address']) ?>"><?= e((string)$client['address']) ?></textarea>
        </label>
        <label class="crm-panel__field crm-panel__field--wide">
          <span class="crm-label"><?= e(t('crm_clients.field.notes')) ?></span>
          <textarea class="input crm-textarea" rows="4" maxlength="10000" data-field="notes" data-original="<?= e((string)$client['notes']) ?>"><?= e((string)$client['notes']) ?></textarea>
        </label>
      </div>
    </section>
  </div>

  <?php require __DIR__ . '/panel-foot.php'; ?>
</div>
