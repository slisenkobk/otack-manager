<?php
// Inputs: $clients (rows + primary + totals lines), $query, $finance (admin: totals column).
$kindLabels = ['company' => t('crm_clients.kind.company'), 'person' => t('crm_clients.kind.person')];
?>
<div class="page-actions head-with-actions" data-crm-clients>
  <form method="get" action="/crm/clients" class="search-field search-field--with-submit m-0">
    <i class="fa-solid fa-magnifying-glass muted fz-12" aria-hidden="true"></i>
    <input class="input input--inline" name="q" value="<?= e($query) ?>" maxlength="120"
           placeholder="<?= e(t('crm_clients.search_placeholder')) ?>" aria-label="<?= e(t('crm_clients.search_placeholder')) ?>">
    <button type="submit" class="search-field__submit" aria-label="<?= e(t('common.search')) ?>"><i class="fa-solid fa-arrow-right"></i></button>
  </form>
  <button type="button" class="btn btn--secondary" data-action="new-client">
    <i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_clients.add')) ?>
  </button>
</div>

<?php if (!$clients): ?>
  <div class="empty-state">
    <span class="empty-state__tag"><?= e(app_name()) ?></span>
    <?php if ($query !== ''): ?>
      <p class="empty-state__text"><?= e(t('crm_clients.empty.match', ['q' => $query])) ?></p>
      <a class="btn btn--secondary btn--sm" href="/crm/clients"><?= e(t('crm_clients.reset_search')) ?></a>
    <?php else: ?>
      <p class="empty-state__text"><?= e(t('crm_clients.empty.none')) ?></p>
      <button type="button" class="btn btn--secondary btn--sm" data-action="new-client"><?= e(t('crm_clients.add')) ?></button>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="data-table-wrap crm-table-wrap">
    <table class="data-table crm-table">
      <thead>
        <tr>
          <th><?= e(t('crm_clients.col.name')) ?></th>
          <th><?= e(t('crm_clients.col.kind')) ?></th>
          <th><?= e(t('crm_clients.col.contact')) ?></th>
          <th class="crm-table__num"><?= e(t('crm_clients.col.projects')) ?></th>
          <?php if ($finance): ?><th class="crm-table__num"><?= e(t('crm_clients.col.totals')) ?></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($clients as $c): $p = $c['primary']; ?>
          <tr>
            <td class="crm-table__main">
              <a class="data-table__name crm-table__link" href="/crm/clients/<?= (int)$c['id'] ?>"><?= e($c['name']) ?></a>
              <?php if (!empty($c['tax_id'])): ?><div class="data-table__sub"><?= e($c['tax_id']) ?></div><?php endif; ?>
            </td>
            <td data-label="<?= e(t('crm_clients.col.kind')) ?>"><?= e($kindLabels[$c['kind']] ?? $c['kind']) ?></td>
            <td class="crm-table__stack" data-label="<?= e(t('crm_clients.col.contact')) ?>">
              <?php if ($p): ?>
                <span class="crm-table__contact"><?= e($p['name']) ?></span>
                <?php foreach (['role', 'phone', 'email'] as $k): if ((string)$p[$k] !== ''): ?>
                  <div class="data-table__sub crm-table__sub crm-table__sub--<?= $k ?>"><?= e($p[$k]) ?></div>
                <?php endif; endforeach; ?>
              <?php else: ?>
                <span class="muted">&mdash;</span>
              <?php endif; ?>
            </td>
            <td class="crm-table__num" data-label="<?= e(t('crm_clients.col.projects')) ?>"><?= (int)$c['project_count'] ?></td>
            <?php if ($finance): ?>
              <td class="crm-table__num" data-label="<?= e(t('crm_clients.col.totals')) ?>">
                <?php if ($c['totals']): foreach ($c['totals'] as $line): ?>
                  <span class="crm-money mono"><?= e($line) ?></span>
                <?php endforeach; else: ?><span class="muted">&mdash;</span><?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<script type="module" src="<?= e(asset_url('/assets/js/crm-clients.js')) ?>"></script>
