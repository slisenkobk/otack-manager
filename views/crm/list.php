<?php
// Pipeline list view body (C6). Inputs: $rows, $total, $f (normalized filters/sort/page), $pages, $active (filter count),
// $money, $strip (admin only), $locale, $stages, $types, $owners, $extra (other query params to keep).
use App\Service\CrmMoney;
$view = 'list';
$url = function (array $over = []) use ($f, $extra): string {
    $p = ['view' => 'list'] + $extra;
    foreach (['q', 'owner', 'type', 'stage', 'pay', 'deadline', 'sort'] as $k) if ($f[$k] !== '' && $f[$k] !== 0) $p[$k] = $f[$k];
    if ($f['sort'] !== '') $p['dir'] = $f['dir'];
    foreach ($over as $k => $v) { if ($v === null) unset($p[$k]); else $p[$k] = $v; }
    return '/crm?' . http_build_query($p);
};
$cols = [['project', 'crm.list.col_project'], ['client', 'crm.list.col_client'], ['type', 'crm.list.col_type'], ['stage', 'crm.list.col_stage']];
if ($money) { $cols[] = ['amount', 'crm.list.col_amount']; $cols[] = [null, 'crm.list.col_payment']; }
$cols[] = [null, 'crm.list.col_next'];
$cols[] = ['owner', 'crm.list.col_owner'];
$cols[] = ['created', 'crm.list.col_created'];
$hasFilters = $active > 0;
?>
<div class="crm-board-page crm-list-page" data-crm-list>
  <div class="crm-bar">
    <div class="crm-bar__actions">
      <a class="btn btn--primary" href="/crm?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm_board.new_project')) ?></a>
      <?php require __DIR__ . '/view-switch.php'; ?>
    </div>
  </div>

  <?php if ($strip) { require __DIR__ . '/finance-strip.php'; } ?>

  <?php require __DIR__ . '/list-filters.php'; ?>

  <?php if ($total === 0): ?>
    <div class="crm-list__empty">
      <?php if ($hasFilters): ?>
        <p><?= e(t('crm.list.empty_filtered')) ?></p>
        <a class="btn btn--secondary" href="<?= e('/crm?' . http_build_query(['view' => 'list'] + $extra)) ?>"><?= e(t('crm.list.reset')) ?></a>
      <?php else: ?>
        <p><?= e(t('crm.list.empty')) ?></p>
        <a class="btn btn--primary" href="/crm?new=1"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm.list.add_project')) ?></a>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <p class="crm-list__count" role="status"><?= e(t('crm_board.count_label', ['n' => (string)$total])) ?></p>
    <div class="crm-list__wrap">
      <table class="crm-ltable">
        <thead><tr>
          <?php foreach ($cols as [$key, $label]):
            $sorted = $key !== null && ($f['sort'] === $key || ($f['sort'] === '' && $key === 'stage'));
            $aria = $sorted ? ($f['dir'] === 'desc' ? 'descending' : 'ascending') : 'none';
            $nextDir = $sorted && $f['dir'] === 'asc' ? 'desc' : 'asc'; ?>
            <th scope="col"<?= $key !== null ? ' aria-sort="' . $aria . '"' : '' ?>>
              <?php if ($key !== null): ?>
                <a class="crm-list__sort" href="<?= e($url(['sort' => $key, 'dir' => $nextDir, 'page' => null])) ?>" title="<?= e(t('crm.list.sort_by', ['col' => t($label)])) ?>">
                  <?= e(t($label)) ?><i class="fa-solid <?= $sorted ? ($f['dir'] === 'desc' ? 'fa-arrow-down' : 'fa-arrow-up') : 'fa-sort' ?>" aria-hidden="true"></i>
                </a>
              <?php else: ?><?= e(t($label)) ?><?php endif; ?>
            </th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($rows as $r): $pid = (int)$r['project_id']; $pay = $money ? ($r['payment_status'] ?? null) : null; $na = $r['next_action'] ?? null; ?>
            <tr data-row data-card data-project-id="<?= $pid ?>">
              <td data-label="<?= e(t('crm.list.col_project')) ?>" class="crm-list__main"><a class="crm-list__name" href="/projects/<?= $pid ?>" data-open><?= e((string)$r['project_name']) ?></a></td>
              <td data-label="<?= e(t('crm.list.col_client')) ?>" class="crm-list__wrapcell"><?= $r['client_name'] !== null && $r['client_name'] !== '' ? e((string)$r['client_name']) : '<span class="crm-card__none">—</span>' ?></td>
              <td data-label="<?= e(t('crm.list.col_type')) ?>"><?= !empty($r['type_name']) ? '<span class="crm-chip">' . e((string)$r['type_name']) . '</span>' : '<span class="crm-card__none">—</span>' ?></td>
              <td data-label="<?= e(t('crm.list.col_stage')) ?>"><span class="crm-list__stage"><span class="crm-col__dot" data-bg="<?= e((string)$r['stage_color']) ?>" aria-hidden="true"></span><?= e((string)$r['stage_name']) ?></span></td>
              <?php if ($money): ?>
                <td data-label="<?= e(t('crm.list.col_amount')) ?>" class="crm-list__num mono"><?= (int)($r['amount_minor'] ?? 0) > 0 ? e(CrmMoney::format((int)$r['amount_minor'], (string)$r['currency'], $locale)) : '—' ?></td>
                <td data-label="<?= e(t('crm.list.col_payment')) ?>"><?php if ($pay): ?><span class="crm-pay crm-pay--<?= e($pay) ?>"><?= e(t('crm_board.pay.' . $pay)) ?></span><?php else: ?><span class="crm-card__none">—</span><?php endif; ?></td>
              <?php endif; ?>
              <td data-label="<?= e(t('crm.list.col_next')) ?>" class="crm-list__next"><?php require __DIR__ . '/list-next.php'; ?></td>
              <td data-label="<?= e(t('crm.list.col_owner')) ?>"><?= !empty($r['owner_name']) ? e((string)$r['owner_name']) : '<span class="crm-card__none">' . e(t('crm.list.unassigned')) . '</span>' ?></td>
              <td data-label="<?= e(t('crm.list.col_created')) ?>" class="crm-list__num"><?= e(substr((string)$r['created_at'], 0, 10)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
      <nav class="crm-list__pager" aria-label="<?= e(t('crm.list.pages_aria')) ?>">
        <?php if ($f['page'] > 1): ?><a class="btn btn--secondary" rel="prev" href="<?= e($url(['page' => $f['page'] - 1 > 1 ? $f['page'] - 1 : null])) ?>"><?= e(t('crm.list.prev')) ?></a><?php endif; ?>
        <span class="crm-list__page"><?= e(t('crm.list.page_of', ['p' => (string)$f['page'], 'n' => (string)$pages])) ?></span>
        <?php if ($f['page'] < $pages): ?><a class="btn btn--secondary" rel="next" href="<?= e($url(['page' => $f['page'] + 1])) ?>"><?= e(t('crm.list.next')) ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</div>
<script type="module" src="<?= e(asset_url('/assets/js/crm-panel.js')) ?>"></script>
<script type="module" src="<?= e(asset_url('/assets/js/crm-list.js')) ?>"></script>
