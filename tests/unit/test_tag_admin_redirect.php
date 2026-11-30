<?php
declare(strict_types=1);

use App\Controller\TagAdminController;

// /admin/tags moved into Settings → Tags tab; the old URL 301s there
// (Routes: TagAdmin@redirectToSettings). Headers can't be asserted in CLI,
// so the target URL builder is tested directly.
it('legacy /admin/tags target is the settings tags tab', function () {
    assert_eq('/admin/settings?tab=tags', TagAdminController::settingsTagsUrl([]));
});

it('legacy redirect keeps search query and page', function () {
    assert_eq('/admin/settings?tab=tags&q=foo&page=2',
        TagAdminController::settingsTagsUrl(['q' => 'foo', 'page' => '2']));
});
