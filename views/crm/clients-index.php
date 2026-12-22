<?php
// Inputs: $clients (one page: rows + primary + totals lines), $query, $finance (admin: totals column), $page, $pages, $hrefBuilder.
// A row opens the client card in a drawer (crm-client-drawer.js); the name is a real link for a new tab.
$kindLabels = ['company' => t('crm_clients.kind.company'), 'person' => t('crm_clients.kind.person')];
?>
<div class="page-actions head-with-actions" data-crm-clients>
  <?php $search = ['action' => '/crm/clients', 'placeholder' => t('crm_clients.search_placeholder'), 'query' => $query, 'class' => 'm-0', 'attrs' => 'maxlength="120"']; require APP_ROOT . '/views/partials/search-field.php'; ?>
  <button type="button" class="btn btn--secondary" data-action="new-client">
    <i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_clients.add')) ?>
  </button>
</div>

<div data-client-list>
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
          <tr data-client-row="<?= (int)$c['id'] ?>">
            <td class="crm-table__main">
              <a class="data-table__name crm-table__link" href="/crm/clients/<?= (int)$c['id'] ?>" data-open-client="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></a>
              <?php if (!empty($c['tax_id'])): ?><div class="data-table__sub"><?= e($c['tax_id']) ?></div><?php endif; ?>
            </td>
            <td data-label="<?= e(t('crm_clients.col.kind')) ?>"><?= e($kindLabels[$c['kind']] ?? $c['kind']) ?></td>
            <td class="crm-table__stack" data-label="<?= e(t('crm_clients.col.contact')) ?>">
              <?php if ($p): ?>
                <span class="crm-table__contact"><?= e($p['name']) ?></span>
                <?php if ((string)$p['role'] !== ''): ?><span class="crm-table__role"><?= e($p['role']) ?></span><?php endif; ?>
                <?php foreach (['phone', 'email'] as $k): if ((string)$p[$k] !== ''): ?>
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
                  <span class="crm-money"><?= e($line) ?></span>
                <?php endforeach; else: ?><span class="muted">&mdash;</span><?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php require APP_ROOT . '/views/partials/pagination.php'; ?>
<?php endif; ?>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/crm-clients.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/crm-client-drawer.js')) ?>"></script>
