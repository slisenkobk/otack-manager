<?php
// Inputs: $sessions{total,stale,stale_bytes,lifetime_seconds},
//         $uploads{total,orphan,orphan_bytes,scan_error},
//         $assetVersion, $csrfToken
$hours = (int)round($sessions['lifetime_seconds'] / 3600);
?>
<?php include APP_ROOT . '/views/partials/compass-tabs.php'; ?>
<div class="brief brief--wide">

  <div class="compass-cards-grid">

    <section class="compass-card">
      <h3 class="compass-card__title">
        <i class="fa-solid fa-clock-rotate-left text-text-2" aria-hidden="true"></i>
        <?= e(t('compass.cache.sessions')) ?>
      </h3>
      <p class="m-0 fz-14">
        <?= t('compass.cache.sessions.stats', [
            'total' => '<strong>' . (int)$sessions['total'] . '</strong>',
            'stale' => '<strong class="' . ($sessions['stale'] > 0 ? 'cache-stat--alert' : 'cache-stat--ok') . '">' . (int)$sessions['stale'] . '</strong>',
            'bytes' => '<span class="muted">' . e(human_bytes((int)$sessions['stale_bytes'])) . '</span>',
        ]) ?>
      </p>
      <p class="muted fz-12 m-0"><?= e(t('compass.cache.sessions.hint', ['hours' => $hours])) ?></p>
      <details class="tech-details">
        <summary><?= e(t('compass.tech_details')) ?></summary>
        <p><?= e(t('compass.cache.sessions.tech', ['hours' => $hours])) ?></p>
      </details>
      <div>
        <button class="btn btn--danger" type="button"
                data-compass-action="clear-sessions"
                data-compass-confirm="<?= e(t('compass.cache.sessions.confirm', ['n' => (int)$sessions['stale']])) ?>"
                data-compass-confirm-label="<?= e(t('common.delete')) ?>"
                <?= $sessions['stale'] === 0 ? 'disabled' : '' ?>>
          <?= e(t('compass.cache.sessions.clear')) ?>
        </button>
      </div>
    </section>

    <section class="compass-card">
      <h3 class="compass-card__title">
        <i class="fa-solid fa-folder-open text-text-2" aria-hidden="true"></i>
        <?= e(t('compass.cache.uploads')) ?>
      </h3>
      <p class="m-0 fz-14">
        <?= t('compass.cache.uploads.stats', [
            'total'  => '<strong>' . (int)$uploads['total'] . '</strong>',
            'orphan' => '<strong class="' . ($uploads['orphan'] > 0 ? 'cache-stat--alert' : 'cache-stat--ok') . '">' . (int)$uploads['orphan'] . '</strong>',
            'bytes'  => '<span class="muted">' . e(human_bytes((int)$uploads['orphan_bytes'])) . '</span>',
        ]) ?>
      </p>
      <p class="muted fz-12 m-0"><?= e(t('compass.cache.uploads.hint')) ?></p>
      <details class="tech-details">
        <summary><?= e(t('compass.tech_details')) ?></summary>
        <p><?= t('compass.cache.uploads.tech', ['path' => '<code>public/uploads/</code>', 'trash' => '<code>data/uploads-trash/</code>']) ?></p>
      </details>
      <?php if (!empty($uploads['scan_error'])): ?>
        <p class="fz-12 m-0 cache-stat--alert"><?= e(t('compass.cache.uploads.scan_error', ['error' => (string)$uploads['scan_error']])) ?></p>
      <?php endif; ?>
      <div>
        <button class="btn btn--danger" type="button"
                data-compass-action="clear-uploads-orphans"
                data-compass-confirm="<?= e(t('compass.cache.uploads.confirm', ['n' => (int)$uploads['orphan']])) ?>"
                data-compass-confirm-label="<?= e(t('compass.cache.uploads.clear')) ?>"
                <?= $uploads['orphan'] === 0 ? 'disabled' : '' ?>>
          <?= e(t('compass.cache.uploads.clear')) ?>
        </button>
      </div>
    </section>

    <section class="compass-card">
      <h3 class="compass-card__title">
        <i class="fa-solid fa-list-ul text-text-2" aria-hidden="true"></i>
        <?= e(t('compass.cache.activity_log')) ?>
      </h3>
      <p class="m-0 fz-14">
        <?= t('compass.cache.activity_log.stats', [
            'total' => '<strong>' . (int)$activity['total'] . '</strong>',
            'stale' => '<strong class="' . ($activity['stale'] > 0 ? 'cache-stat--alert' : 'cache-stat--ok') . '">' . (int)$activity['stale'] . '</strong>',
            'days'  => (int)$activity['keep_days'],
        ]) ?>
      </p>
      <p class="muted fz-12 m-0">
        <?= e(t('compass.cache.activity_log.hint', ['days' => (int)$activity['keep_days']])) ?>
      </p>
      <div>
        <button class="btn btn--danger" type="button"
                data-compass-action="prune-activity-log"
                data-compass-confirm="<?= e(t('compass.cache.activity_log.confirm', ['n' => (int)$activity['stale']])) ?>"
                data-compass-confirm-label="<?= e(t('common.delete')) ?>"
                <?= $activity['stale'] === 0 ? 'disabled' : '' ?>>
          <?= e(t('compass.cache.activity_log.prune')) ?>
        </button>
      </div>
    </section>

    <section class="compass-card">
      <h3 class="compass-card__title">
        <i class="fa-solid fa-rotate text-text-2" aria-hidden="true"></i>
        <?= e(t('compass.cache.assets')) ?>
      </h3>
      <p class="m-0 fz-14">
        <?= t('compass.cache.assets.current', [
            'version' => $assetVersion !== ''
                ? '<strong><code>' . e($assetVersion) . '</code></strong>'
                : '<strong><span class="muted">' . e(t('compass.cache.assets.none')) . '</span></strong>',
        ]) ?>
      </p>
      <p class="muted fz-12 m-0">
        <?= e(t('compass.cache.assets.hint')) ?>
      </p>
      <div>
        <button class="btn btn--primary" type="button"
                data-compass-action="bust-asset-cache"
                data-compass-confirm="<?= e(t('compass.cache.assets.confirm')) ?>"
                data-compass-confirm-label="<?= e(t('compass.cache.assets.bump')) ?>">
          <?= e(t('compass.cache.assets.bust')) ?>
        </button>
      </div>
    </section>

  </div>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/compass.js')) ?>"></script>
