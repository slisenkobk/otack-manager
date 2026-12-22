<?php
/* List view shared by forms, submissions, polls and links.
   Inputs:
   $cols — [[label, modifier]] for the cells between the name and the date;
   $rows — [[
     data => [attr => value], href, code, icon, title, sub, muted,
     cells => [html, …] (same order as $cols; escaped by the page), date,
     actions => [[kind => 'link'|'button', icon, label, href|action, url?, danger?]]
   ]] */
?>
<div class="data-table-wrap ll-wrap">
  <table class="data-table ll-table">
    <thead><tr>
      <th scope="col" class="ll-col-id"><?= e(t('projects.list.col_id')) ?></th>
      <th scope="col" class="ll-col-name"><?= e(t('list.col_name')) ?></th>
      <?php foreach ($cols as [$label, $mod]): ?><th scope="col" class="ll-col-<?= e($mod) ?>"><?= e($label) ?></th><?php endforeach; ?>
      <th scope="col" class="ll-col-date"><?= e(t('projects.list.col_created')) ?></th>
      <th scope="col" class="ll-col-actions"><span class="sr-only"><?= e(t('common.actions')) ?></span></th>
    </tr></thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
        <tr data-list-row data-href="<?= e($r['href']) ?>"<?= !empty($r['muted']) ? ' class="is-muted"' : '' ?><?php foreach ($r['data'] ?? [] as $k => $v): ?> data-<?= e($k) ?>="<?= e((string)$v) ?>"<?php endforeach; ?>>
          <td class="ll-col-id mono"><?= e($r['code']) ?></td>
          <td class="ll-col-name">
            <div class="ll-item">
              <span class="ini bg-accent" aria-hidden="true"><i class="fa-solid <?= e($r['icon']) ?> text-paper fz-14"></i></span>
              <span class="ll-item__text">
                <a class="ll-name" href="<?= e($r['href']) ?>"><?= e($r['title']) ?></a>
                <?php if (($r['sub'] ?? '') !== ''): ?><span class="ll-sub"><?= e($r['sub']) ?></span><?php endif; ?>
              </span>
            </div>
          </td>
          <?php foreach ($r['cells'] as $i => $html): ?><td class="ll-col-<?= e($cols[$i][1]) ?>" data-label="<?= e($cols[$i][0]) ?>"><?= $html ?></td><?php endforeach; ?>
          <td class="ll-col-date"><?= e($r['date']) ?></td>
          <td class="ll-col-actions">
            <div class="ll-actions" data-stop>
              <?php foreach ($r['actions'] as $a): $cls = 'btn btn--ghost ll-act' . (!empty($a['danger']) ? ' text-accent' : ''); ?>
                <?php if ($a['kind'] === 'link'): ?>
                  <a class="<?= $cls ?>" href="<?= e($a['href']) ?>" target="_blank" rel="noopener" title="<?= e($a['label']) ?>" aria-label="<?= e($a['label']) ?>"><i class="<?= e($a['icon']) ?>" aria-hidden="true"></i></a>
                <?php else: ?>
                  <button type="button" class="<?= $cls ?>" data-action="<?= e($a['action']) ?>"<?= isset($a['url']) ? ' data-url="' . e($a['url']) . '"' : '' ?> title="<?= e($a['label']) ?>" aria-label="<?= e($a['label']) ?>"><i class="<?= e($a['icon']) ?>" aria-hidden="true"></i></button>
                <?php endif; ?>
              <?php endforeach; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
