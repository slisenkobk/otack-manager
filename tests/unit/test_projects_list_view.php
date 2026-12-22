<?php
declare(strict_types=1);

// #93: /projects as a list or cards — rendering, escaping, sort headers, links that keep the state,
// the view cookie, visibility of client data and the empty screens.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\ProjectListController;
use App\Repository\ProjectListQuery;
use App\View\ProjectListView;

function _plv_html(array $s, array $user, array $query = [], string $mode = 'list'): string
{
    $x = $s['services'];
    $ctl = new ProjectListController(_de_view(), $user, new ProjectListQuery($s['pdo']), $x['members'], $x['tasks'],
        $x['tags'], $s['clients']);
    return $ctl->content($query, $mode);
}

function _plv_dom(string $html): DOMXPath
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    return new DOMXPath($doc);
}

/** @return list<string> */
function _plv_attr(DOMXPath $x, string $xpath, string $attr): array
{
    return array_map(fn($n) => $n->getAttribute($attr), iterator_to_array($x->query($xpath)));
}

it('list rows: escaped name, description and tag; progress; menu edit only for who may edit', function () {
    $s = _crm_setup();
    try {
        $admin = $s['admin'];
        $pid = $s['services']['projects']->create('<b>"Evil" & co</b>', '<p>R&amp;D &lt;img src=x&gt;</p><p>second</p>', (int)$admin['id']);
        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        $s['pdo']->prepare("INSERT INTO tags (name, color, scope) VALUES ('<i>tag</i>', '#000000', 'project')")->execute();
        $html = _plv_html($s, $admin);
        assert_true(!str_contains($html, '<b>"Evil"') && str_contains($html, '&lt;b&gt;&quot;Evil&quot; &amp; co&lt;/b&gt;'), 'name escaped');
        assert_true(str_contains($html, 'R&amp;D &lt;img src=x&gt; second') && !str_contains($html, '<img src=x'), 'description is one line of escaped text');
        assert_true(!str_contains($html, '<i>tag</i>') && str_contains($html, '&lt;i&gt;tag&lt;/i&gt;'), 'tag escaped');
        $dom = _plv_dom($html);
        assert_eq(1, $dom->query("//tr[@data-project-id='$pid']//a[@href='/projects/$pid/edit']")->length, 'admin edits');
        $emp = _plv_dom(_plv_html($s, $s['employee']));
        assert_eq(1, $emp->query("//tr[@data-project-id='$pid']//button[@data-action='copy-link'][@data-url='/projects/$pid']")->length);
        assert_eq(0, $emp->query("//a[@href='/projects/$pid/edit']")->length, 'a plain member does not');
        $s['pdo']->prepare("UPDATE project_members SET role = 'owner' WHERE project_id = ? AND user_id = ?")
            ->execute([$pid, (int)$s['employee']['id']]);
        assert_eq(1, _plv_dom(_plv_html($s, $s['employee']))->query("//a[@href='/projects/$pid/edit']")->length, 'an owner does');

        $dom = _plv_dom(_plv_html($s, $admin, ['status' => 'all']));
        assert_eq(1, $dom->query("//tr[@data-project-id='{$s['pid']}']//*[@role='progressbar'][@aria-valuenow='0']")->length);
        assert_eq(0, $dom->query("//tr[@data-project-id='$pid']//*[@role='progressbar']")->length, 'no tasks, no bar');
        assert_eq(['false'], _plv_attr($dom, "//tr[@data-project-id='$pid']//button[@data-action='toggle-pin']", 'aria-pressed'));
        $s['services']['projects']->setPinned($pid, true);
        $dom = _plv_dom(_plv_html($s, $admin));
        assert_eq(['true'], _plv_attr($dom, "//tr[@data-project-id='$pid']//button[@data-action='toggle-pin']", 'aria-pressed'));
    } finally { _de_cleanup($s); }
});

it('sort headers: aria-sort on the active column, a second click flips the direction', function () {
    $s = _crm_setup();
    try {
        $dom = _plv_dom(_plv_html($s, $s['admin']));
        assert_eq('descending', _plv_attr($dom, "//th[contains(@class,'pl-col-updated')]", 'aria-sort')[0]);
        assert_eq('none', _plv_attr($dom, "//th[contains(@class,'pl-col-name')]", 'aria-sort')[0]);
        assert_eq(['/projects?sort=last_activity&dir=asc'], _plv_attr($dom, "//th[contains(@class,'pl-col-updated')]/a", 'href'));
        assert_eq(['/projects?sort=name&dir=asc'], _plv_attr($dom, "//th[contains(@class,'pl-col-name')]/a", 'href'));
        $dom = _plv_dom(_plv_html($s, $s['admin'], ['sort' => 'name', 'dir' => 'desc']));
        assert_eq('descending', _plv_attr($dom, "//th[contains(@class,'pl-col-name')]", 'aria-sort')[0]);
        assert_eq(['/projects?sort=name&dir=asc'], _plv_attr($dom, "//th[contains(@class,'pl-col-name')]/a", 'href'));
    } finally { _de_cleanup($s); }
});

it('links keep the other parameters and go back to page 1', function () {
    $f = ProjectListQuery::normalize(['role' => 'admin'], ['status' => 'planning', 'q' => 'a&b', 'tag' => '3', 'days' => '7',
        'per_page' => '50', 'page' => '2', 'sort' => 'name']);
    $links = new ProjectListView($f, 'cards');
    $parse = function (string $url): array { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return $q; };
    $base = ['view' => 'cards', 'status' => 'planning', 'q' => 'a&b', 'tag' => '3', 'days' => '7', 'sort' => 'name', 'dir' => 'asc', 'per_page' => '50'];
    assert_eq($base, $parse($links->url()), 'page dropped');
    assert_true($parse($links->url(['page' => 2])) == $base + ['page' => '2']);
    assert_eq(array_diff_key($base, ['tag' => 1]), $parse($links->url(['tag' => null])));
    assert_eq('all', $parse($links->url(['status' => 'all']))['status']);
    assert_true(!isset($parse($links->url(['status' => 'active']))['status']), 'default left out');
    assert_eq('/projects', (new ProjectListView(ProjectListQuery::normalize([], [])))->url());

    $s = _crm_setup();
    try {
        $dom = _plv_dom(_plv_html($s, $s['admin'], ['q' => 'Proj', 'days' => '30', 'per_page' => '50', 'page' => '4']));
        assert_eq(['/projects?status=all&q=Proj&days=30&per_page=50'], array_slice(_plv_attr($dom, "//a[contains(@class,'project-tab')]", 'href'), 0, 1));
        assert_eq(['30', '50'], array_merge(_plv_attr($dom, "//form//input[@type='hidden'][@name='days']", 'value'),
            _plv_attr($dom, "//form//input[@type='hidden'][@name='per_page']", 'value')), 'search keeps filters');
        assert_eq(0, $dom->query("//form//input[@type='hidden'][@name='q' or @name='page']")->length);
        assert_eq(['/projects?per_page=50'], _plv_attr($dom, "//a[contains(@class,'pl-reset')]", 'href'));
        assert_eq(0, _plv_dom(_plv_html($s, $s['admin']))->query("//a[contains(@class,'pl-reset')]")->length, 'nothing chosen');
    } finally { _de_cleanup($s); }
});

it('footer and cards view: same projects, shown range, view switch with aria-current', function () {
    $s = _crm_setup();
    try {
        for ($i = 0; $i < 27; $i++) $s['services']['projects']->create("N$i", null, (int)$s['admin']['id']);
        $total = (int)$s['pdo']->query("SELECT COUNT(*) FROM projects WHERE status = 'active'")->fetchColumn();
        $html = _plv_html($s, $s['admin'], ['page' => '2']);
        assert_true(str_contains($html, t('projects.list.shown', ['from' => 26, 'to' => $total, 'total' => $total])));
        $dom = _plv_dom($html);
        assert_eq($total - 25, $dom->query('//tbody/tr')->length);
        assert_eq(1, $dom->query("//a[contains(@class,'pl-viewsw__opt')][@aria-current='true']")->length);
        $cards = _plv_dom(_plv_html($s, $s['admin'], ['page' => '2'], 'cards'));
        assert_eq($total - 25, $cards->query("//div[@class='cards-row']/a[@data-project-id]")->length);
        assert_eq(0, $cards->query('//table')->length);
    } finally { _de_cleanup($s); }
});

it('view: URL wins over the cookie, both only from the whitelist', function () {
    $choose = [ProjectListController::class, 'chooseView'];
    assert_eq(['list', false], $choose([], []));
    assert_eq(['cards', false], $choose([], ['projects_view' => 'cards']));
    assert_eq(['list', true], $choose(['view' => 'list'], ['projects_view' => 'cards']));
    assert_eq(['cards', true], $choose(['view' => 'cards'], []));
    assert_eq(['list', false], $choose(['view' => '<x>'], ['projects_view' => "cards\r\n"]));
    assert_eq(['cards', false], $choose(['view' => ['list']], ['projects_view' => 'cards']));
    $o = ProjectListController::cookieOptions();
    assert_eq(['/projects', 'Lax', true], [$o['path'], $o['samesite'], $o['httponly']]);
    assert_true($o['expires'] > time() + 31000000);
});

it('client name and client filter: admin and manager only', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme <Ltd>'], (int)$s['admin']['id']);
        $pid = _crm_project($s, 'P', (int)_crm_stage($s, 'lead')['id'], ['client_id' => $client]);
        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        $html = _plv_html($s, $s['admin']);
        assert_true(str_contains($html, 'Acme &lt;Ltd&gt;') && str_contains($html, 'data-filter="client"'));
        foreach (['list', 'cards'] as $mode) {
            $html = _plv_html($s, $s['employee'], ['client' => (string)$client], $mode);
            assert_true(str_contains($html, "data-project-id=\"$pid\""), 'filter ignored for employee');
            assert_true(!str_contains($html, 'Acme') && !str_contains($html, 'data-filter="client"'), $mode);
        }
    } finally { _de_cleanup($s); }
});

it('empty screens: no projects, nothing found, empty tab', function () {
    $s = _crm_setup();
    try {
        $html = _plv_html($s, $s['admin'], ['q' => 'zzz']);
        assert_true(str_contains($html, t('projects.list.empty_filtered')) && str_contains($html, '>' . t('common.reset') . '</a>'));
        $html = _plv_html($s, $s['admin'], ['status' => 'archived']);
        assert_true(str_contains($html, e(t('projects.empty.status', ['label' => project_status_label('archived')]))));
        $html = _plv_html($s, $s['manager']);
        assert_true(str_contains($html, t('projects.list.empty_none')), 'member of nothing');
        assert_eq(2, _plv_dom($html)->query("//button[@data-action='new-project']")->length);
        $html = _plv_html($s, $s['employee']);
        assert_eq(0, _plv_dom($html)->query("//*[@data-action='new-project']")->length, 'employees cannot create');
    } finally { _de_cleanup($s); }
});

it('dates: today and yesterday with time, older ones as a date', function () {
    $tz = app_timezone();
    $now = new DateTimeImmutable('2026-12-22 15:00', $tz);
    $iso = fn(string $local) => (new DateTimeImmutable($local, $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    assert_eq(t('projects.list.today', ['time' => '10:24']), ProjectListView::when($iso('2026-12-22 10:24'), $now));
    assert_eq(t('projects.list.yesterday', ['time' => '23:59']), ProjectListView::when($iso('2026-12-21 23:59'), $now));
    assert_eq('20.12.2026', ProjectListView::when($iso('2026-12-20 09:00'), $now));
    assert_eq('', ProjectListView::when(null));
});

it('status dropdown and tabs share one state; every row has an arrow to the project', function () {
    $s = _crm_setup();
    try {
        $dom = _plv_dom(_plv_html($s, $s['admin'], ['status' => 'all', 'days' => '30']));
        $tabs = _plv_attr($dom, "//a[contains(@class,'project-tab')]", 'href');
        $opts = "//details[@data-filter='status']//a";
        assert_eq($tabs, _plv_attr($dom, $opts, 'href'), 'same links as the tabs, filters kept');
        assert_eq(['/projects?status=all&days=30'], _plv_attr($dom, $opts . "[@aria-current='true']", 'href'));
        $rows = _plv_attr($dom, '//tr[@data-project-id]', 'data-project-id');
        assert_true($rows !== []);
        assert_eq(array_map(fn($id) => '/projects/' . $id, $rows), _plv_attr($dom, "//a[contains(@class,'pl-go')]", 'href'));
    } finally { _de_cleanup($s); }
});
