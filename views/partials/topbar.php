<?php
// Updater badge: shown when the cached "available_version" is newer than
// the running APP_VERSION. Admin-only, hidden when UPDATE_ENABLED=false.
$showUpdateBadge = false;
$updateBadgeVersion = '';
if (!empty($user['role']) && $user['role'] === 'admin' && \App\Service\Updater::isEnabled()) {
    $payload = \App\App::make('updater')->cachedPayload();
    if (!empty($payload['has_update']) && !empty($payload['available'])) {
        $showUpdateBadge = true;
        $updateBadgeVersion = (string)$payload['available'];
    }
}
$back = $back ?? \App\View\BackLink::forPath((string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
?>
<header class="topbar">
  <button type="button" class="topbar__nav-toggle" data-mobile-nav-toggle aria-label="<?= e(t('nav.menu')) ?>">
    <i class="fa-solid fa-bars" aria-hidden="true"></i>
  </button>
  <?php if ($back): ?>
    <a class="topbar__back" href="<?= e($back['href']) ?>" aria-label="<?= e(t('common.back_to', ['name' => $back['label']])) ?>" title="<?= e($back['label']) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></a>
  <?php endif; ?>
  <?php if (!empty($crumbSub)): ?><div class="topbar__heading"><?php endif; ?>
  <h1 class="topbar__title">
    <?php if (!empty($crumbNum)): ?>
      <span class="topbar__title-num"><?= e($crumbNum) ?></span>
    <?php endif; ?>
    <span><?= e($crumb ?? t('nav.dashboard')) ?></span>
    <?php if (!empty($crumbExtra)): ?>
      <span class="topbar__title-extra"><?= $crumbExtra ?></span>
    <?php endif; ?>
    <?php if ($showUpdateBadge): ?>
      <a class="update-badge" href="/admin/settings?tab=updates"
         title="<?= e(t('updates.badge_title')) ?>">
        <i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>
        <?= e(t('updates.badge_label', ['version' => 'v' . $updateBadgeVersion])) ?>
      </a>
    <?php endif; ?>
  </h1>
  <?php if (!empty($crumbSub)): ?><p class="topbar__sub"><?= e($crumbSub) ?></p></div><?php endif; ?>
  <div class="topbar__rhs">
    <?php if (!empty($user['name'])): ?>
      <div class="user-menu" data-user-menu>
        <button type="button" class="topbar__user" data-user-menu-toggle
                aria-haspopup="menu" aria-expanded="false" aria-label="<?= e(t('nav.profile')) ?>">
          <span class="topbar__user-name"><?= e($user['name']) ?></span>
          <?= user_avatar_html((int)($user['id'] ?? 0), $user['name'] ?? '', $user['avatar'] ?? null, 'md') ?>
        </button>
        <div class="user-menu__pop" role="menu" hidden>
          <div class="user-menu__head">
            <div class="user-menu__name"><?= e($user['name']) ?></div>
            <?php if (!empty($user['email'])): ?>
              <div class="user-menu__email"><?= e($user['email']) ?></div>
            <?php endif; ?>
          </div>
          <a class="user-menu__item" href="/profile" role="menuitem">
            <i class="fa-solid fa-user" aria-hidden="true"></i>
            <span><?= e(t('nav.profile')) ?></span>
          </a>
          <?php $themeCurrent = theme_resolve(); ?>
          <div class="user-menu__theme" role="group" aria-label="<?= e(t('theme.label')) ?>">
            <span class="user-menu__theme-label"><?= e(t('theme.label')) ?></span>
            <div class="theme-toggle" data-theme-toggle>
              <button type="button" data-theme-set="light" class="theme-toggle__btn<?= $themeCurrent === 'light' ? ' is-active' : '' ?>" aria-label="<?= e(t('theme.light')) ?>">
                <i class="fa-solid fa-sun" aria-hidden="true"></i>
              </button>
              <button type="button" data-theme-set="auto" class="theme-toggle__btn<?= $themeCurrent === 'auto' ? ' is-active' : '' ?>" aria-label="<?= e(t('theme.auto')) ?>">
                <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>
              </button>
              <button type="button" data-theme-set="dark" class="theme-toggle__btn<?= $themeCurrent === 'dark' ? ' is-active' : '' ?>" aria-label="<?= e(t('theme.dark')) ?>">
                <i class="fa-solid fa-moon" aria-hidden="true"></i>
              </button>
            </div>
          </div>
          <form method="post" action="/logout" class="user-menu__item user-menu__item--form" role="none">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
            <button type="submit" role="menuitem">
              <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
              <span><?= e(t('nav.logout')) ?></span>
            </button>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</header>
