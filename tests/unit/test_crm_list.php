<?php
declare(strict_types=1);

// CRM C6: pipeline list view — CrmProjectListQuery (search, filters, sort whitelist, paging, scope, money),
// CrmListController page (columns, empty states, manager has no money).

require_once __DIR__ . '/crm_board_helpers.php';

use App\Controller\CrmListController;
use App\Repository\CrmProjectListQuery;
use App\Service\CrmFinanceStrip;

function _cll_ctl(array $s, ?array $user): CrmListController
{
    $x = $s['services'];
    return new CrmListController(_de_view(), $user, new CrmProjectListQuery($s['pdo']), $s['stages'], $s['types'], $x['users'],
        new CrmFinanceStrip($s['crm'], $s['payments']));
}

/** @return list<string> project names of a page */
function _cll_names(array $s, array $viewer, array $f = [], string $sort = '', string $dir = 'asc', int $limit = 50, int $offset = 0, ?string $today = '2026-11-20'): array
{
    $res = (new CrmProjectListQuery($s['pdo']))->listPage($viewer, $f, $sort, $dir, $limit, $offset, $today);
    return array_map(fn($r) => $r['project_name'], $res['rows']);
}

function _cll_seed(array $s): array
{
    $lead = (int)_crm_stage($s, 'lead')['id'];
    $active = (int)_crm_stage($s, 'active')['id'];
    $won = (int)_crm_stage($s, 'won')['id'];
    $client = $s['clients']->create(['name' => 'Acme Ltd'], (int)$s['admin']['id']);
    $ids = [];
    $ids['alpha'] = _crm_project($s, 'Alpha site', $lead, ['amount_minor' => 5000, 'currency' => 'PLN', 'client_id' => $client, 'deadline' => '2026-11-10']);
    $ids['beta']  = _crm_project($s, 'Beta shop', $active, ['amount_minor' => 20000, 'currency' => 'PLN', 'deadline' => '2026-11-22', 'owner_id' => (int)$s['admin']['id']]);
    $ids['gamma'] = _crm_project($s, 'Gamma 100%_app', $active, ['amount_minor' => 9000, 'currency' => 'EUR', 'deadline' => '2026-12-20']);
    $ids['delta'] = _crm_project($s, 'Delta', $won, ['amount_minor' => 1000, 'currency' => 'PLN', 'deadline' => '2026-11-01']);
    return $ids;
}

it('list: default order is stage order then position; unknown sort falls back; amount sort is admin only', function () {
    $s = _crm_setup();
    try {
        _cll_seed($s);
        assert_eq(['Alpha site', 'Beta shop', 'Gamma 100%_app', 'Delta'], _cll_names($s, $s['admin']));
        assert_eq(['Alpha site', 'Beta shop', 'Gamma 100%_app', 'Delta'], _cll_names($s, $s['admin'], [], 'name; DROP TABLE projects'), 'bad sort → default');
        assert_eq(['Gamma 100%_app', 'Delta', 'Beta shop', 'Alpha site'], _cll_names($s, $s['admin'], [], 'project', 'desc'));
        assert_eq(['Delta', 'Alpha site', 'Gamma 100%_app', 'Beta shop'], _cll_names($s, $s['admin'], [], 'amount', 'asc'));
        assert_eq(['Beta shop', 'Gamma 100%_app', 'Alpha site', 'Delta'], _cll_names($s, $s['admin'], [], 'amount', 'desc'));
        assert_eq('', CrmProjectListQuery::normalize($s['manager'], ['sort' => 'amount'])['sort'], 'manager can not sort by amount');
        assert_eq('desc', CrmProjectListQuery::normalize($s['admin'], ['sort' => 'created', 'dir' => 'desc'])['dir']);
        assert_eq('asc', CrmProjectListQuery::normalize($s['admin'], ['sort' => 'created', 'dir' => 'sideways'])['dir']);
    } finally { _de_cleanup($s); }
});

it('list: search by project or client name, wildcard characters are literal', function () {
    $s = _crm_setup();
    try {
        _cll_seed($s);
        assert_eq(['Beta shop'], _cll_names($s, $s['admin'], ['q' => 'BETA']));
        assert_eq(['Alpha site'], _cll_names($s, $s['admin'], ['q' => 'acme']), 'by client name');
        assert_eq(['Gamma 100%_app'], _cll_names($s, $s['admin'], ['q' => '100%_']), '% and _ are not wildcards');
        assert_eq(['Gamma 100%_app'], _cll_names($s, $s['admin'], ['q' => '%']), 'a lone % matches only a literal %');
        assert_eq([], _cll_names($s, $s['admin'], ['q' => 'nothing here']));
    } finally { _de_cleanup($s); }
});

it('list: filters — owner, type, stage, deadline windows, payment status', function () {
    $s = _crm_setup();
    try {
        $ids = _cll_seed($s);
        $admin = $s['admin'];
        assert_eq(['Beta shop'], _cll_names($s, $admin, ['owner' => (string)$admin['id']]));
        assert_eq(['Alpha site', 'Gamma 100%_app', 'Delta'], _cll_names($s, $admin, ['owner' => 'none']));
        $typeId = (int)$s['types']->listAll()[0]['id'];
        $s['pdo']->prepare('UPDATE project_crm SET type_id = ? WHERE project_id = ?')->execute([$typeId, $ids['gamma']]);
        assert_eq(['Gamma 100%_app'], _cll_names($s, $admin, ['type' => $typeId]));
        assert_eq(['Beta shop', 'Gamma 100%_app'], _cll_names($s, $admin, ['stage' => (int)_crm_stage($s, 'active')['id']]));
        // today 2026-11-20 (Friday): week 16–22 Nov, month Nov
        assert_eq(['Alpha site'], _cll_names($s, $admin, ['deadline' => 'overdue']), 'overdue; won project is not overdue');
        assert_eq(['Beta shop'], _cll_names($s, $admin, ['deadline' => 'week']));
        assert_eq(['Alpha site', 'Beta shop', 'Delta'], _cll_names($s, $admin, ['deadline' => 'month']));
        $s['pdo']->prepare("UPDATE project_crm SET deadline = NULL WHERE project_id = ?")->execute([$ids['gamma']]);
        assert_eq(['Gamma 100%_app'], _cll_names($s, $admin, ['deadline' => 'none']));
        assert_eq(['Alpha site', 'Beta shop', 'Gamma 100%_app', 'Delta'], _cll_names($s, $admin, ['deadline' => 'bogus', 'stage' => 'x']), 'bad values ignored');
        // payments: Beta 200.00 — nothing paid → expected; Gamma 90.00 — 40 paid → partial; Delta 10.00 — paid in full
        $s['payments']->create($admin, $ids['gamma'], ['label' => 'adv', 'amount_minor' => 4000, 'paid_date' => '2026-11-01']);
        $s['payments']->create($admin, $ids['delta'], ['label' => 'all', 'amount_minor' => 1000, 'paid_date' => '2026-11-02']);
        assert_eq(['Beta shop'], _cll_names($s, $admin, ['pay' => 'expected']), 'lead (Alpha) has no payment state');
        assert_eq(['Gamma 100%_app'], _cll_names($s, $admin, ['pay' => 'partial']));
        assert_eq(['Delta'], _cll_names($s, $admin, ['pay' => 'paid']));
        assert_eq(['Beta shop'], _cll_names($s, $admin, ['stage' => (int)_crm_stage($s, 'active')['id'], 'pay' => 'expected', 'q' => 'shop']), 'filters combine');
        assert_eq(2, CrmProjectListQuery::activeCount(CrmProjectListQuery::normalize($admin, ['q' => 'a', 'pay' => 'paid', 'sort' => 'project', 'page' => '3'])));
    } finally { _de_cleanup($s); }
});

it('list: pagination — total, limit/offset, page past the end', function () {
    $s = _crm_setup();
    try {
        $lead = (int)_crm_stage($s, 'lead')['id'];
        for ($i = 1; $i <= 55; $i++) _crm_project($s, sprintf('P%02d', $i), $lead);
        $q = new CrmProjectListQuery($s['pdo']);
        $p1 = $q->listPage($s['admin'], [], '', 'asc', CrmProjectListQuery::PER_PAGE, 0);
        $p2 = $q->listPage($s['admin'], [], '', 'asc', CrmProjectListQuery::PER_PAGE, 50);
        assert_eq([55, 50, 5], [$p1['total'], count($p1['rows']), count($p2['rows'])]);
        assert_eq(['P51', 'P55'], [$p2['rows'][0]['project_name'], $p2['rows'][4]['project_name']]);
        $html = _cll_ctl($s, $s['admin'])->content([]);
        assert_eq(50, substr_count($html, 'data-row data-card'));
        assert_true(str_contains($html, 'rel="next"') && !str_contains($html, 'rel="prev"'));
        $html2 = _cll_ctl($s, $s['admin'])->content(['page' => '2']);
        assert_eq(5, substr_count($html2, 'data-row data-card'));
        assert_true(str_contains($html2, 'rel="prev"') && !str_contains($html2, 'rel="next"'));
        assert_eq(5, substr_count(_cll_ctl($s, $s['admin'])->content(['page' => '99']), 'data-row data-card'), 'past the end → last page');
    } finally { _de_cleanup($s); }
});

it('list: manager sees only member projects and no money anywhere; employee denied', function () {
    $s = _crm_setup();
    try {
        $ids = _cll_seed($s);
        _cb_member($s, $ids['beta'], $s['manager']);
        $s['payments']->create($s['admin'], $ids['beta'], ['label' => 'adv', 'amount_minor' => 4000, 'paid_date' => '2026-11-01']);
        $res = (new CrmProjectListQuery($s['pdo']))->listPage($s['manager'], ['pay' => 'paid', 'sort' => 'amount'], 'amount', 'desc');
        assert_eq(['Beta shop'], array_map(fn($r) => $r['project_name'], $res['rows']), 'member only; pay filter ignored');
        foreach ($res['rows'] as $r) {
            foreach (['amount_minor', 'currency', 'payment_status'] as $k) assert_true(!array_key_exists($k, $r), "manager row has $k");
        }
        assert_eq('', CrmProjectListQuery::normalize($s['manager'], ['pay' => 'paid'])['pay']);
        $html = _cll_ctl($s, $s['manager'])->content(['pay' => 'paid']);
        foreach (['PLN', 'EUR', 'crm.list.col_amount', 'data-crm-finance', 'name="pay"', 'crm-pay'] as $needle) assert_true(!str_contains($html, $needle), "manager HTML has $needle");
        assert_true(str_contains($html, 'Beta shop') && !str_contains($html, 'Alpha site'));
        assert_eq('', _cll_ctl($s, $s['employee'])->content([]), 'employee gets nothing');
        assert_eq([], (new CrmProjectListQuery($s['pdo']))->listPage($s['employee'], [])['rows']);
    } finally { _de_cleanup($s); }
});

it('list page: admin columns, sort headers with aria-sort, links keep filters, open fallback is a real link', function () {
    $s = _crm_setup();
    try {
        $ids = _cll_seed($s);
        $html = _cll_ctl($s, $s['admin'])->content(['q' => 'a', 'project' => '5']);
        foreach (['Amount', 'Payment', 'Next action', 'Responsible', 'Created', 'name="pay"', 'data-crm-finance'] as $needle) assert_true(str_contains($html, $needle), "admin HTML lacks $needle");
        assert_true(str_contains($html, 'aria-sort="ascending"'), 'default sort marks Stage');
        assert_true(str_contains($html, 'href="/projects/' . $ids['alpha'] . '"'), 'real project link');
        assert_true(str_contains($html, 'sort=project') && str_contains($html, 'q=a') && str_contains($html, 'project=5'), 'sort link keeps the other params');
        $sorted = _cll_ctl($s, $s['admin'])->content(['sort' => 'amount', 'dir' => 'desc']);
        assert_true(str_contains($sorted, 'aria-sort="descending"'));
        assert_true(str_contains($sorted, 'sort=amount&amp;dir=asc'), 'header toggles direction');
        assert_true(str_contains($html, 'data-label='), 'cards on phones need data-label');
    } finally { _de_cleanup($s); }
});

it('list page: honest empty states', function () {
    $s = _crm_setup();
    try {
        $html = _cll_ctl($s, $s['admin'])->content([]);
        assert_true(str_contains($html, 'crm-list__empty') && str_contains($html, 'href="/crm?new=1"'), 'no projects → Add project');
        assert_true(!str_contains($html, '<table'));
        assert_true(str_contains($html, 'Add project'));
        _cll_seed($s);
        $none = _cll_ctl($s, $s['admin'])->content(['q' => 'zzzz']);
        assert_true(str_contains($none, 'crm-list__empty') && !str_contains($none, 'Add project') && str_contains($none, 'href="/crm?view=list"'), 'filters with no hits → Reset');
        assert_true(str_contains(_cll_ctl($s, $s['admin'])->content(['q' => 'beta']), 'crm-lf__n'), 'active filter count badge');
    } finally { _de_cleanup($s); }
});
