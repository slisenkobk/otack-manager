<?php
declare(strict_types=1);

// CRM C3: CrmClientController — employee 403, manager scope (invisible client
// and its contacts = 404), money only for admin, client create/update, contact
// CRUD with primary handling; plus CrmMoney and CrmClientInput.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\CrmClientController;
use App\Http\Request;
use App\Service\{CrmClientInput, CrmFieldError, CrmMoney};

/** Records the rendered page instead of building the whole layout. */
final class _CcPageController extends CrmClientController
{
    public ?array $page = null;
    protected function page(string $title, string $crumb, string $template, array $data): void
    {
        $this->page = ['title' => $title, 'template' => $template, 'data' => $data];
    }
}

function _cl_ctl(array $s, ?array $user): _CcPageController
{
    return new _CcPageController(_de_view(), $user, $s['clients'], $s['contacts'], $s['crm']);
}

/** @return array{0:int,1:array<string,mixed>} status derived from the error code (see test_crm_settings_controller) */
function _cl_call(array $s, ?array $user, string $action, array $body = [], array $params = []): array
{
    $c = _cl_ctl($s, $user);
    [, $out] = _de_with_body($body, fn() => $c->$action(new Request('POST', '/x', [], [], [], [], []), $params));
    $json = json_decode($out, true) ?? [];
    $status = !isset($json['error']) ? 200 : match ($json['code'] ?? '') {
        'forbidden' => 403, 'not_found' => 404, default => 422,
    };
    return [$status, $json];
}

/** The client card (drawer): decoded answer. */
function _cl_card(array $s, ?array $user, int $clientId): array
{
    return _cl_call($s, $user, 'panel', [], ['id' => (string)$clientId]);
}

/** @return array{0:?array,1:string} captured page + raw output of a GET action */
function _cl_page(array $s, ?array $user, string $action, array $params = [], array $query = []): array
{
    $c = _cl_ctl($s, $user);
    [, $out] = _de_with_body([], fn() => $c->$action(new Request('GET', '/x', $query, [], [], [], []), $params));
    return [$c->page, $out];
}

it('employee and anonymous get 403 on pages and every endpoint, nothing is written', function () {
    $s = _crm_setup();
    try {
        $cid = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $kid = $s['contacts']->create($cid, ['name' => 'Ann']);
        $calls = [
            ['create', ['name' => 'X'], []], ['update', ['name' => 'X'], ['id' => (string)$cid]],
            ['contactCreate', ['name' => 'X'], ['id' => (string)$cid]], ['contactUpdate', ['name' => 'X'], ['id' => (string)$kid]],
            ['contactPrimary', [], ['id' => (string)$kid]], ['contactDelete', [], ['id' => (string)$kid]],
        ];
        foreach ([$s['employee'], null] as $u) {
            foreach ($calls as [$action, $body, $params]) {
                [$status, $json] = _cl_call($s, $u, $action, $body, $params);
                assert_eq(403, $status, $action);
                assert_eq('forbidden', $json['code'] ?? null, $action);
            }
            assert_eq(403, _cl_card($s, $u, $cid)[0], 'card');
            foreach ([['index', []], ['show', ['id' => (string)$cid]]] as [$action, $params]) {
                [$page, $out] = _cl_page($s, $u, $action, $params);
                assert_eq(null, $page, "$action renders nothing");
                assert_true(str_contains($out, '403'), "$action answers 403");
            }
        }
        assert_eq(1, count($s['clients']->listForViewer($s['admin'])));
        assert_eq('Ann', $s['contacts']->findById($kid)['name']);
    } finally { _de_cleanup($s); }
});

it('create validates and returns {id,name}; a manager sees the client he created', function () {
    $s = _crm_setup();
    try {
        assert_eq('name_required', _cl_call($s, $s['admin'], 'create', ['name' => '  '])[1]['code']);
        $bad = _cl_call($s, $s['admin'], 'create', ['name' => 'X', 'website' => 'javascript:alert(1)']);
        assert_eq('invalid_url', $bad[1]['code']);
        assert_eq('website', $bad[1]['field']);
        assert_eq('invalid', _cl_call($s, $s['admin'], 'create', ['name' => 'X', 'kind' => 'alien'])[1]['code']);
        [$st, $j] = _cl_call($s, $s['manager'], 'create', ['name' => '  Zolw sp. z o.o. ', 'kind' => 'company', 'tax_id' => ' 123 ']);
        assert_eq(200, $st);
        assert_eq('Zolw sp. z o.o.', $j['name']);
        $row = $s['clients']->findForViewer((int)$j['id'], $s['manager']);
        assert_eq('123', $row['tax_id']);
        assert_eq(null, $s['clients']->findForViewer((int)$j['id'], $s['manager2']), 'other manager does not see it');
    } finally { _de_cleanup($s); }
});

it('manager cannot read or edit an invisible client or its contacts; a member can', function () {
    $s = _crm_setup();
    try {
        $cid = $s['clients']->create(['name' => 'Hidden'], (int)$s['admin']['id']);
        $kid = $s['contacts']->create($cid, ['name' => 'Ann']);
        $pid = _crm_project($s, 'Site', null, ['client_id' => $cid]);
        $m = $s['manager'];

        [$page, $out] = _cl_page($s, $m, 'show', ['id' => (string)$cid]);
        assert_eq(null, $page);
        assert_true(str_contains($out, '404'));
        assert_eq(404, _cl_card($s, $m, $cid)[0]);
        assert_eq(404, _cl_call($s, $m, 'update', ['name' => 'Hacked'], ['id' => (string)$cid])[0]);
        assert_eq(404, _cl_call($s, $m, 'contactCreate', ['name' => 'Eve'], ['id' => (string)$cid])[0]);
        assert_eq(404, _cl_call($s, $m, 'contactUpdate', ['name' => 'Eve'], ['id' => (string)$kid])[0]);
        assert_eq(404, _cl_call($s, $m, 'contactPrimary', [], ['id' => (string)$kid])[0]);
        assert_eq(404, _cl_call($s, $m, 'contactDelete', [], ['id' => (string)$kid])[0]);
        assert_eq('Hidden', $s['clients']->findById($cid)['name']);
        assert_eq('Ann', $s['contacts']->findById($kid)['name']);
        [$idx] = _cl_page($s, $m, 'index');
        assert_eq([], $idx['data']['clients']);

        $s['services']['members']->add($pid, (int)$m['id'], 'member');
        assert_eq(200, _cl_call($s, $m, 'update', ['notes' => 'ok'], ['id' => (string)$cid])[0]);
        assert_eq(200, _cl_call($s, $m, 'contactUpdate', ['role' => 'CEO'], ['id' => (string)$kid])[0]);
        [$st, $card] = _cl_card($s, $m, $cid);
        assert_eq(200, $st);
        assert_true(str_contains($card['html'], 'data-crm-client') && str_contains($card['html'], 'CEO'));
    } finally { _de_cleanup($s); }
});

it('admin gets money (totals, amounts); manager gets none', function () {
    $s = _crm_setup();
    try {
        $cid = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $active = (int)_crm_stage($s, 'active')['id'];
        $p1 = _crm_project($s, 'A', $active, ['client_id' => $cid, 'amount_minor' => 1240000, 'currency' => 'PLN']);
        _crm_project($s, 'B', $active, ['client_id' => $cid, 'amount_minor' => 320000, 'currency' => 'EUR']);
        _crm_project($s, 'C', $active, ['client_id' => $cid, 'amount_minor' => 50000, 'currency' => 'PLN']);
        $s['services']['members']->add($p1, (int)$s['manager']['id'], 'member');

        [$page] = _cl_page($s, $s['admin'], 'index');
        $row = $page['data']['clients'][0];
        assert_eq(true, $page['data']['finance']);
        assert_eq(3, (int)$row['project_count']);
        assert_eq(2, count($row['totals']), 'one line per currency');
        assert_true(str_contains($row['totals'][0], 'PLN') && str_contains($row['totals'][0], '12') , 'largest first, PLN');
        assert_true(str_contains($row['totals'][1], 'EUR'));

        $html = _cl_card($s, $s['admin'], $cid)[1]['html'];
        assert_eq(3, substr_count($html, 'class="crm-client__project"'));
        assert_eq(3, substr_count($html, 'class="crm-money"'));
        assert_true(str_contains($html, 'crm-client__totals'));

        [$page] = _cl_page($s, $s['manager'], 'index');
        assert_eq(false, $page['data']['finance']);
        assert_eq(1, (int)$page['data']['clients'][0]['project_count'], 'only his project');
        assert_eq([], $page['data']['clients'][0]['totals']);
        $html = _cl_card($s, $s['manager'], $cid)[1]['html'];
        assert_eq(1, substr_count($html, 'class="crm-client__project"'), 'only his project');
        foreach (['crm-money', 'crm-client__totals', 'PLN', 'EUR'] as $n) assert_true(!str_contains($html, $n), "manager card has $n");

        [$page] = _cl_page($s, $s['admin'], 'index', [], ['q' => 'zzz']);
        assert_eq([], $page['data']['clients']);
        [$page] = _cl_page($s, $s['admin'], 'index', [], ['q' => 'acm']);
        assert_eq(1, count($page['data']['clients']));
    } finally { _de_cleanup($s); }
});

it('update: trims, validates, rejects an empty payload and an empty name', function () {
    $s = _crm_setup();
    try {
        $cid = $s['clients']->create(['name' => 'Acme', 'tax_id' => '1'], (int)$s['admin']['id']);
        $p = ['id' => (string)$cid];
        [$st, $j] = _cl_call($s, $s['admin'], 'update', ['tax_id' => ' PL 123 ', 'kind' => 'person', 'address' => ''], $p);
        assert_eq(200, $st);
        assert_eq('PL 123', $j['client']['tax_id']);
        $row = $s['clients']->findById($cid);
        assert_eq('person', $row['kind']);
        assert_eq(null, $row['address']);
        assert_eq('name_required', _cl_call($s, $s['admin'], 'update', ['name' => ' '], $p)[1]['code']);
        assert_eq(422, _cl_call($s, $s['admin'], 'update', [], $p)[0]);
        assert_eq(422, _cl_call($s, $s['admin'], 'update', ['kind' => 'x'], $p)[0]);
        assert_eq(404, _cl_call($s, $s['admin'], 'update', ['name' => 'X'], ['id' => '9999'])[0]);
        assert_eq('Acme', $s['clients']->findById($cid)['name']);
    } finally { _de_cleanup($s); }
});

it('contacts: first becomes primary, set primary, delete promotes the next, validation', function () {
    $s = _crm_setup();
    try {
        $cid = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $p = ['id' => (string)$cid];
        $a = $s['admin'];
        [$st, $j1] = _cl_call($s, $a, 'contactCreate', ['name' => ' Ann ', 'role' => 'CEO', 'email' => 'ann@x.io'], $p);
        assert_eq(200, $st);
        assert_eq(true, $j1['contact']['is_primary']);
        assert_eq('Ann', $j1['contact']['name']);
        assert_eq($j1['contact']['id'], $j1['primary_id']);
        [, $j2] = _cl_call($s, $a, 'contactCreate', ['name' => 'Bob', 'phone' => '+48 1'], $p);
        assert_eq(false, $j2['contact']['is_primary']);
        assert_eq($j1['contact']['id'], $j2['primary_id']);
        $id1 = (int)$j1['contact']['id']; $id2 = (int)$j2['contact']['id'];

        assert_eq('name_required', _cl_call($s, $a, 'contactCreate', ['name' => ''], $p)[1]['code']);
        assert_eq('invalid', _cl_call($s, $a, 'contactUpdate', ['email' => 'nope'], ['id' => (string)$id1])[1]['code']);
        [$st, $u] = _cl_call($s, $a, 'contactUpdate', ['role' => ' CTO ', 'phone' => ''], ['id' => (string)$id1]);
        assert_eq(200, $st);
        assert_eq('CTO', $u['contact']['role']);
        assert_eq('', $u['contact']['phone']);

        [, $pr] = _cl_call($s, $a, 'contactPrimary', [], ['id' => (string)$id2]);
        assert_eq($id2, $pr['primary_id']);
        assert_eq($id2, (int)$s['contacts']->listForClient($cid)[0]['id'], 'primary listed first');
        assert_eq(1, count(array_filter($s['contacts']->listForClient($cid), fn($c) => (int)$c['is_primary'] === 1)));

        [, $d] = _cl_call($s, $a, 'contactDelete', [], ['id' => (string)$id2]);
        assert_eq($id1, $d['primary_id'], 'the next contact is promoted');
        [, $d] = _cl_call($s, $a, 'contactDelete', [], ['id' => (string)$id1]);
        assert_eq(null, $d['primary_id']);
        assert_eq([], $s['contacts']->listForClient($cid));
        assert_eq(404, _cl_call($s, $a, 'contactDelete', [], ['id' => (string)$id1])[0]);
    } finally { _de_cleanup($s); }
});

it('CrmMoney formats minor units per locale, one line per currency, largest first', function () {
    assert_eq("12,400\u{00A0}PLN", CrmMoney::format(1240000, 'PLN', 'en'));
    assert_eq("12\u{00A0}400\u{00A0}PLN", CrmMoney::format(1240000, 'PLN', 'pl'));
    assert_eq("1\u{00A0}234,50\u{00A0}EUR", CrmMoney::format(123450, 'EUR', 'uk'));
    assert_eq("0.05\u{00A0}USD", CrmMoney::format(5, 'USD', 'en'));
    assert_eq(["320\u{00A0}EUR", "12\u{00A0}PLN"], CrmMoney::lines(['PLN' => 1200, 'EUR' => 32000], 'pl'));
    assert_eq([], CrmMoney::lines([], 'en'));
});

it('CrmClientInput: lengths, email, only sent keys', function () {
    assert_eq(['name' => 'A'], CrmClientInput::client(['name' => ' A ', 'ignored' => 'x'], true));
    assert_eq(['notes' => ''], CrmClientInput::client(['notes' => ' '], false));
    $threw = null;
    try { CrmClientInput::client(['name' => str_repeat('x', 201)], true); } catch (CrmFieldError $e) { $threw = $e; }
    assert_eq('name', $threw?->field);
    $threw = null;
    try { CrmClientInput::contact(['name' => 'A', 'email' => 'bad'], true); } catch (CrmFieldError $e) { $threw = $e; }
    assert_eq('email', $threw?->field);
    assert_eq(['email' => ''], CrmClientInput::contact(['email' => ''], false));
});

it('list goes by 25; a page past the end shows the last one', function () {
    $s = _crm_setup();
    try {
        for ($i = 1; $i <= 27; $i++) $s['clients']->create(['name' => sprintf('Client %02d', $i)], (int)$s['admin']['id']);
        [$page] = _cl_page($s, $s['admin'], 'index');
        assert_eq(25, count($page['data']['clients']));
        [$page] = _cl_page($s, $s['admin'], 'index', [], ['page' => '9']);
        assert_eq(['Client 26', 'Client 27'], array_column($page['data']['clients'], 'name'));
    } finally { _de_cleanup($s); }
});
