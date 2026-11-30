<?php
declare(strict_types=1);

// CRM C2b: shared controller layer — RespondsCrmErrors (exception → status/code/field)
// and AssertsCrmProject (404 non-client, 403 no access, pass-through for admin/member).

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\BaseController;
use App\Controller\Concerns\{AssertsCrmProject, RespondsCrmErrors};
use App\Service\{CrmFieldError, CrmRuleViolation};

/** Records the answer instead of printing/exiting; abort() throws so the test can see it fired. */
final class _CcAborted extends \RuntimeException {}
final class _CcController extends BaseController
{
    use RespondsCrmErrors, AssertsCrmProject;

    /** @var list<array{0:array<string,mixed>,1:int}> */
    public array $sent = [];
    public $projectCrm;
    public $members;

    public function init(?array $user, $crm, $members): void { $this->user = $user; $this->projectCrm = $crm; $this->members = $members; }
    public function map(\Throwable $e): void { $this->crmError($e); }
    public function check(int $pid): void { $this->assertCrmProject($pid); }
    protected function crmRespond(array $payload, int $status): void { $this->sent[] = [$payload, $status]; }
    protected function crmAbort(): void { throw new _CcAborted(); }
}

function _cc_ctl(?array $user = null, $crm = null, $members = null): _CcController
{
    $c = new _CcController(_de_view(), $user);
    $c->init($user, $crm, $members);
    return $c;
}

it('crmError maps exceptions to status, code, field and a translated text', function () {
    $cases = [
        [new CrmRuleViolation('forbidden'), 403, 'forbidden', null],
        [new CrmRuleViolation('last_lead_stage'), 409, 'last_lead_stage', null],
        [new CrmRuleViolation('stage_not_empty'), 409, 'stage_not_empty', null],
        [new CrmRuleViolation('crm_paid_payments'), 409, 'crm_paid_payments', null],
        [new CrmRuleViolation('invalid_stage'), 422, 'invalid_stage', null],
        [new CrmRuleViolation('something_new'), 422, 'something_new', null],
        [new CrmFieldError('client_id', 'invalid_client'), 422, 'invalid_client', 'client_id'],
        [new CrmFieldError('amount_minor', 'invalid_amount', 'English detail'), 422, 'invalid_amount', 'amount_minor'],
        [new \InvalidArgumentException('Secret english detail'), 422, 'invalid', null],
    ];
    foreach ($cases as [$e, $status, $code, $field]) {
        $c = _cc_ctl();
        $c->map($e);
        [[$payload, $st]] = $c->sent;
        assert_eq($status, $st, $code);
        assert_eq($code, $payload['code'], $code);
        assert_eq($field, $payload['field'] ?? null, $code);
        assert_true(is_string($payload['error']) && $payload['error'] !== '', "text for $code");
        assert_true(!str_contains($payload['error'], 'english detail') && !str_contains($payload['error'], 'English detail'), 'no leak');
    }
    // unknown code falls back to the generic text
    $c = _cc_ctl(); $c->map(new CrmRuleViolation('something_new'));
    $d = _cc_ctl(); $d->map(new \InvalidArgumentException('x'));
    assert_eq($d->sent[0][0]['error'], $c->sent[0][0]['error']);
    // anything else is not swallowed
    $threw = false;
    try { _cc_ctl()->map(new \RuntimeException('boom')); } catch (\RuntimeException) { $threw = true; }
    assert_true($threw, 'non-validation exceptions propagate');
});

final class _CcPlain extends BaseController
{
    use RespondsCrmErrors;
    public function run(\Throwable $e): void { $this->crmError($e); }
    public function notFound(): void { $this->crmNotFound(); }
}

it('default output is the JSON {error, code, field} body', function () {
    [, $out] = _de_with_body([], fn() => (new _CcPlain(_de_view(), null))->run(new CrmFieldError('deadline', 'invalid_date')));
    $j = json_decode($out, true);
    assert_eq(['error', 'code', 'field'], array_keys($j));
    assert_eq(['invalid_date', 'deadline'], [$j['code'], $j['field']]);
    [, $out] = _de_with_body([], fn() => (new _CcPlain(_de_view(), null))->notFound());
    assert_eq('not_found', json_decode($out, true)['code']);
});

it('every CrmFieldError thrown by the repositories is an InvalidArgumentException with field and code', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        foreach ([['client_id' => 999999, 'invalid_client'], ['type_id' => 999999, 'invalid_type'], ['owner_id' => 999999, 'invalid_owner'],
                  ['amount_minor' => -1, 'invalid_amount'], ['currency' => 'XXX', 'invalid_currency'], ['deadline' => 'nope', 'invalid_date'],
                  ['url_live' => 'ftp://x', 'invalid_url'], ['client_id' => 'abc', 'invalid_client']] as $row) {
            $code = array_pop($row);
            $field = array_key_first($row);
            try {
                $s['crm']->update($pid, $row, $s['admin']);
                throw new RuntimeException("no error for $field");
            } catch (CrmFieldError $e) {
                assert_true($e instanceof \InvalidArgumentException);
                assert_eq($field, $e->field);
                assert_eq($code, $e->errorCode);
            }
        }
    } finally { _de_cleanup($s); }
});

it('assertCrmProject: non-client 404, no access 403, member and admin pass', function () {
    $s = _crm_setup();
    try {
        $x = $s['services'];
        $plain = $x['projects']->create('Plain', null, (int)$s['admin']['id']);
        $crmPid = _crm_project($s, 'Client');
        $x['members']->add($crmPid, (int)$s['manager']['id'], 'member');
        $x['members']->add($plain, (int)$s['manager']['id'], 'member');

        $run = function (?array $user, int $pid) use ($s, $x): array {
            $c = _cc_ctl($user, $s['crm'], $x['members']);
            $aborted = false;
            try { $c->check($pid); } catch (_CcAborted) { $aborted = true; }
            return [$aborted, $c->sent[0][1] ?? null, $c->sent[0][0]['code'] ?? null];
        };
        assert_eq([true, 404, 'not_found'], $run($s['admin'], $plain), 'non-client project, admin');
        assert_eq([true, 404, 'not_found'], $run($s['manager'], $plain), 'non-client project, member manager');
        assert_eq([true, 403, 'forbidden'], $run($s['manager2'], $crmPid), 'manager not a member');
        assert_eq([true, 403, 'forbidden'], $run($s['employee'], $crmPid), 'employee');
        assert_eq([true, 403, 'forbidden'], $run(null, $crmPid), 'no user');
        assert_eq([false, null, null], $run($s['manager'], $crmPid), 'member manager');
        assert_eq([false, null, null], $run($s['admin'], $crmPid), 'admin');
    } finally { _de_cleanup($s); }
});
