<?php
// List view. Inputs: $rows (with can_edit), $f, $links.
use App\View\ProjectListView;

// column: [sort key or null, label, th/td modifier]
$cols = [
    ['id', t('projects.list.col_id'), 'id'],
    ['name', t('projects.list.col_project'), 'name'],
    [null, t('projects.form.description'), 'desc'],
    ['status', t('projects.list.col_status'), 'status'],
    ['progress', t('projects.tasks_caption'), 'tasks'],
    ['last_activity', t('projects.list.col_updated'), 'updated'],
    ['created', t('projects.list.col_created'), 'created'],
];
?>
<div class="data-table-wrap pl-wrap">
  <table class="data-table pl-table">
    <thead><tr>
      <th scope="col" class="pl-pin-cell"><span class="sr-only"><?= e(t('projects.pin_aria')) ?></span></th>
      <?php foreach ($cols as [$key, $label, $mod]):
        $sorted = $key !== null && $f['sort'] === $key;
        $aria = $sorted ? ($f['dir'] === 'desc' ? 'descending' : 'ascending') : 'none'; ?>
        <th scope="col" class="pl-col-<?= $mod ?>"<?= $key !== null ? ' aria-sort="' . $aria . '"' : '' ?>>
          <?php if ($key !== null): ?>
            <a class="data-table__sort" href="<?= e($links->url(['sort' => $key] + ($sorted ? ['dir' => $f['dir'] === 'asc' ? 'desc' : 'asc'] : []))) ?>">
              <?= e($label) ?><i class="fa-solid <?= $sorted ? ($f['dir'] === 'desc' ? 'fa-arrow-down' : 'fa-arrow-up') : 'fa-sort' ?>" aria-hidden="true"></i>
            </a>
          <?php else: ?><?= e($label) ?><?php endif; ?>
        </th>
      <?php endforeach; ?>
      <th scope="col" class="pl-menu-cell" colspan="2"><span class="sr-only"><?= e(t('common.actions')) ?></span></th>
    </tr></thead>
    <tbody>
      <?php foreach ($rows as $r):
        $pid = (int)$r['id'];
        $desc = ProjectListView::excerpt($r['description'] ?? null);
        $client = (string)($r['client_name'] ?? '');
        $done = (int)$r['tasks_done']; $all = (int)$r['tasks_total']; ?>
        <tr class="<?= $r['pinned'] ? 'is-pinned' : '' ?>" data-project-id="<?= $pid ?>">
          <td class="pl-pin-cell">
            <?php if ($r['can_pin']): ?>
            <button type="button" class="pl-pin<?= $r['pinned'] ? ' is-on' : '' ?>" data-action="toggle-pin" aria-pressed="<?= $r['pinned'] ? 'true' : 'false' ?>" aria-label="<?= e(t('projects.pin_aria')) ?>">
              <i class="fa-solid fa-thumbtack" aria-hidden="true"></i>
            </button>
            <?php elseif ($r['pinned']): ?>
              <span class="pl-pin is-on"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i><span class="sr-only"><?= e(t('projects.list.pinned')) ?></span></span>
            <?php endif; ?>
          </td>
          <td class="pl-col-id mono"><?= e(t('projects.label.id', ['id' => $pid])) ?></td>
          <td class="pl-col-name">
            <div class="pl-project">
              <span class="ini" data-bg="<?= e($r['color'] ?? '#1A1612') ?>" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$r['name'], 0, 2))) ?></span>
              <span class="pl-project__text">
                <a class="pl-name" href="/projects/<?= $pid ?>"><?= e((string)$r['name']) ?></a>
                <?php if ($client !== ''): ?><span class="pl-client"><?= e($client) ?></span><?php endif; ?>
              </span>
            </div>
          </td>
          <td class="pl-col-desc"<?= $desc !== '' ? ' title="' . e($desc) . '"' : '' ?>><?= $desc !== '' ? e($desc) : '—' ?></td>
          <td class="pl-col-status"><span class="status status--<?= e($r['status']) ?>"><?= e(project_status_label($r['status'])) ?></span></td>
          <td class="pl-col-tasks">
            <?php if ($all === 0): ?>—<?php else: ?>
              <span class="pl-tasks__num"><?= $done ?> / <?= $all ?></span>
              <span class="pl-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$r['progress'] ?>" aria-label="<?= e(t('projects.list.progress_aria', ['done' => $done, 'total' => $all])) ?>"><span class="pl-progress__bar" data-width-pct="<?= (int)$r['progress'] ?>"></span></span>
            <?php endif; ?>
          </td>
          <td class="pl-col-updated" data-label="<?= e(t('projects.list.col_updated')) ?>"><?= e(ProjectListView::when($r['last_activity_at'])) ?></td>
          <td class="pl-col-created"><?= e(fmt_date((string)$r['created_at'])) ?></td>
          <td class="pl-go-cell"><?php /* the name is the link for keyboard and screen readers */ ?>
            <a class="pl-go" href="/projects/<?= $pid ?>" title="<?= e(t('common.open')) ?>" tabindex="-1" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></a>
          </td>
          <td class="pl-menu-cell">
            <details class="row-menu" data-menu>
              <summary class="btn btn--ghost btn--sm pl-more" aria-label="<?= e(t('common.actions')) ?>"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i></summary>
              <div class="row-menu__pop">
                <a class="row-menu__item" href="/projects/<?= $pid ?>"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> <?= e(t('common.open')) ?></a>
                <?php if (!empty($r['can_edit'])): ?>
                  <a class="row-menu__item" href="/projects/<?= $pid ?>/edit"><i class="fa-solid fa-pen" aria-hidden="true"></i> <?= e(t('common.edit')) ?></a>
                <?php endif; ?>
                <button type="button" class="row-menu__item" data-action="copy-link" data-url="/projects/<?= $pid ?>"><i class="fa-solid fa-link" aria-hidden="true"></i> <?= e(t('projects.list.copy_link')) ?></button>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
