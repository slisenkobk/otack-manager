<?php
// Inputs: $config (associative array), $driver, $saved, $flash, $csrfToken
// Five sections (panels): database (read-only summary), auth (login hash + APP_SECRET),
// urls (APP_URL + TRUSTED_PROXIES), telegram, updates. Each posts to
// /admin/compass/platform with a `section` discriminator.
?>
<?php include APP_ROOT . '/views/partials/compass-tabs.php'; ?>
<div class="compass-page">

  <?php if (!empty($saved)): ?>
    <div class="alert alert--success">
      <?= e(t('platform.flash.saved', ['section' => $saved])) ?>
    </div>
  <?php endif; ?>
  <?php if (!empty($flash)): ?>
    <div class="alert alert--danger"><?= e($flash) ?></div>
  <?php endif; ?>

  <section class="compass-card">
    <h3 class="compass-card__title">
      <i class="fa-solid fa-database text-text-2" aria-hidden="true"></i>
      <?= e(t('platform.section.database')) ?>
    </h3>
    <p class="m-0 fz-14">
      <?= e(t('platform.database.current_driver')) ?>: <strong><?= e($driver) ?></strong>
    </p>
    <p class="muted fz-12 m-0"><?= e(t('platform.database.hint')) ?></p>
    <div>
      <a class="btn btn--secondary" href="/admin/compass/db-migrate">
        <?= e(t('platform.action.switch_to_mysql')) ?>
      </a>
    </div>
  </section>

  <section class="compass-card">
    <h3 class="compass-card__title">
      <i class="fa-solid fa-shield-halved text-text-2" aria-hidden="true"></i>
      <?= e(t('platform.section.auth')) ?>
    </h3>
    <form method="post" action="/admin/compass/platform">
      <?= csrf_field($csrfToken) ?>
      <input type="hidden" name="section" value="auth">
      <div class="compass-check">
        <label class="compass-check__row">
          <input type="checkbox" name="enable_login_hash" value="1" aria-describedby="f-login-hash-hint" <?= $config['LOGIN_HASH_SET'] ? 'checked' : '' ?>>
          <span><?= e(t('install.security.login_hash_label')) ?></span>
        </label>
        <p class="compass-check__hint" id="f-login-hash-hint"><?= e(t('platform.auth.login_hash_hint')) ?></p>
        <?php if (($newLoginUrl ?? '') !== ''): ?>
          <div class="alert alert--success compass-check__hint" role="status">
            <p class="m-0"><?= e(t('platform.auth.login_hash_new')) ?></p>
            <code data-login-url><?= e($newLoginUrl) ?></code>
          </div>
        <?php elseif ($config['LOGIN_HASH_SET']): ?>
          <p class="compass-check__hint">
            <?= e(t('platform.auth.login_hash_current')) ?>:
            <code data-login-hash-value><?= e($config['LOGIN_HASH_MASK']) ?></code>
          </p>
        <?php endif; ?>
      </div>
      <div>
        <button type="submit" class="btn btn--primary" data-action="save-auth">
          <?= e(t('platform.action.save')) ?>
        </button>
      </div>
    </form>
    <form method="post" action="/admin/compass/platform" class="compass-card__part">
      <?= csrf_field($csrfToken) ?>
      <input type="hidden" name="section" value="rotate-app-secret">
      <p class="muted fz-12 m-0"><?= e(t('platform.warn.app_secret_rotation')) ?></p>
      <details class="tech-details">
        <summary><?= e(t('compass.tech_details')) ?></summary>
        <p><?= e(t('platform.warn.app_secret_tech')) ?></p>
      </details>
      <div>
        <button type="submit" class="btn btn--danger"
                data-action="rotate-app-secret"
                data-confirm="<?= e(t('platform.confirm.rotate_secret')) ?>">
          <?= e(t('platform.action.rotate_app_secret')) ?>
        </button>
      </div>
    </form>
  </section>

  <section class="compass-card">
    <h3 class="compass-card__title">
      <i class="fa-solid fa-link text-text-2" aria-hidden="true"></i>
      <?= e(t('platform.section.urls')) ?>
    </h3>
    <form method="post" action="/admin/compass/platform">
      <?= csrf_field($csrfToken) ?>
      <input type="hidden" name="section" value="urls">
      <div class="field">
        <label for="f-app-url"><?= e(t('platform.urls.app_url')) ?></label>
        <input id="f-app-url" class="input" name="app_url" type="url" value="<?= e($config['APP_URL']) ?>">
      </div>
      <div class="field">
        <label for="f-trusted-proxies"><?= e(t('platform.urls.trusted_proxies')) ?></label>
        <input id="f-trusted-proxies" class="input" name="trusted_proxies" value="<?= e($config['TRUSTED_PROXIES']) ?>">
        <span class="field__hint"><?= e(t('platform.urls.trusted_proxies_hint')) ?></span>
      </div>
      <div>
        <button type="submit" class="btn btn--primary" data-action="save-urls">
          <?= e(t('platform.action.save')) ?>
        </button>
      </div>
    </form>
  </section>

  <section class="compass-card">
    <h3 class="compass-card__title">
      <i class="fa-brands fa-telegram text-text-2" aria-hidden="true"></i>
      <?= e(t('platform.section.telegram')) ?>
    </h3>
    <form method="post" action="/admin/compass/platform">
      <?= csrf_field($csrfToken) ?>
      <input type="hidden" name="section" value="telegram">
      <div class="field">
        <label for="f-tg-bot-token"><?= e(t('platform.telegram.bot_token')) ?></label>
        <input id="f-tg-bot-token" class="input" type="text" name="tg_bot_token"
               value="<?= e($config['TG_BOT_TOKEN_MASK']) ?>" autocomplete="off">
        <span class="field__hint"><?= e(t('platform.telegram.bot_token_hint')) ?></span>
      </div>
      <div class="field">
        <label for="f-tg-chat-id"><?= e(t('platform.telegram.chat_id')) ?></label>
        <input id="f-tg-chat-id" class="input" name="tg_chat_id" value="<?= e($config['TG_CHAT_ID']) ?>" pattern="-?\d*">
      </div>
      <div>
        <button type="submit" class="btn btn--primary" data-action="save-telegram">
          <?= e(t('platform.action.save')) ?>
        </button>
      </div>
    </form>
  </section>

  <section class="compass-card">
    <h3 class="compass-card__title">
      <i class="fa-solid fa-cloud-arrow-down text-text-2" aria-hidden="true"></i>
      <?= e(t('platform.section.updates')) ?>
    </h3>
    <form method="post" action="/admin/compass/platform">
      <?= csrf_field($csrfToken) ?>
      <input type="hidden" name="section" value="updates">
      <label class="compass-check__row">
        <input type="checkbox" name="update_enabled" value="1" <?= $config['UPDATE_ENABLED'] ? 'checked' : '' ?>>
        <span><?= e(t('platform.updates.enabled')) ?></span>
      </label>
      <div class="field">
        <label for="f-update-check-interval"><?= e(t('platform.updates.check_interval')) ?></label>
        <input id="f-update-check-interval" class="input" type="number" name="update_check_interval"
               value="<?= (int)$config['UPDATE_CHECK_INTERVAL'] ?>" min="0">
      </div>
      <div class="field">
        <label for="f-update-backup-keep"><?= e(t('platform.updates.backup_keep')) ?></label>
        <input id="f-update-backup-keep" class="input" type="number" name="update_backup_keep"
               value="<?= (int)$config['UPDATE_BACKUP_KEEP'] ?>" min="0">
      </div>
      <div>
        <button type="submit" class="btn btn--primary" data-action="save-updates">
          <?= e(t('platform.action.save')) ?>
        </button>
      </div>
    </form>
  </section>

</div>
<script type="module" src="<?= e(asset_url('/assets/js/compass.js')) ?>"></script>
