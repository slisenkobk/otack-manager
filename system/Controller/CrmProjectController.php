<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsCrmProject;
use App\Controller\Concerns\RespondsCrmErrors;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CrmContactRepository;
use App\Repository\CrmPaymentRepository;
use App\Repository\CrmProjectQuery;
use App\Repository\CrmReminderRepository;
use App\Repository\ProjectCrmRepository;
use App\Repository\ProjectMemberRepository;
use App\Service\CrmEvents;
use App\Service\CrmFieldError;
use App\Service\CrmFinance;
use App\Service\CrmMoney;
use App\Service\CrmPanelRenderer;
use App\Service\CrmRuleViolation;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Pipeline side panel (C5a): the panel itself as server-rendered HTML
 * (`{ok, html}`), blur-save of one field, and the payment / reminder writes,
 * each answering with the re-rendered section. Admin and manager only (D2);
 * money (amount, currency, payments) is admin only (D9). Access to the
 * project goes through assertCrmProject() once per request (A12); a payment
 * or reminder addressed by its own id is loaded first and the check runs on
 * its project_id. Stage moves stay in CrmBoardController::move.
 */
class CrmProjectController extends BaseController
{
    use RespondsCrmErrors, AssertsCrmProject;

    /** Writable through field(); amount is major units, stored as amount_minor. */
    public const FIELDS = ['client_id', 'contact_id', 'type_id', 'owner_id', 'deadline',
        'url_brief', 'url_mockup', 'url_staging', 'url_live', 'amount', 'currency'];
    /** Fields shown on the board card: a change tells the board to refresh it. */
    private const CARD_FIELDS = ['client_id', 'type_id', 'owner_id', 'amount', 'currency'];

    public function __construct(
        Renderer $view,
        ?array $user,
        private ProjectCrmRepository $projectCrm,
        private ProjectMemberRepository $members,
        private CrmProjectQuery $query,
        private CrmPanelRenderer $renderer,
        private CrmContactRepository $contacts,
        private CrmPaymentRepository $payments,
        private CrmReminderRepository $reminders,
        private CrmEvents $crmEvents,
    ) {
        parent::__construct($view, $user);
    }

    /** GET /crm/api/projects/{id}/panel → {ok, html} */
    public function panel(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $this->assertCrmProject($id);
        $html = $this->renderer->panel((array)$this->user, $id, (int)($req->query['history'] ?? 0));
        if ($html === null) { $this->crmNotFound(); return; }
        Response::json(['ok' => true, 'html' => $html]);
    }

    /** POST /crm/api/projects/{id}/field {field, value} → {ok, field, value, display, changed, board} */
    public function field(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $this->assertCrmProject($id);
        $d = $req->jsonBody([]);
        $field = (string)($d['field'] ?? '');
        $value = $d['value'] ?? null;
        if (!in_array($field, self::FIELDS, true)) { $this->crmFail('invalid', 422, $field); return; }
        if (in_array($field, ['amount', 'currency'], true) && !RolePolicy::canSeeCrmFinance($this->user)) { $this->crmForbidden(); return; }
        if ($value !== null && !is_scalar($value)) { $this->crmFail('invalid', 422, $field); return; }
        try {
            if ($field === 'amount') {
                $minor = ($value === null || trim((string)$value) === '') ? 0 : CrmMoney::parseMajor($value);
                if ($minor === null) throw new CrmFieldError('amount', 'invalid_amount');
                $fields = ['amount_minor' => $minor];
            } else {
                $fields = [$field => $value];
            }
            $changes = $this->projectCrm->update($id, $fields, $this->user);
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        if ($changes) $this->crmEvents->fieldsChanged($this->user, $id, $changes);
        $row = $this->projectCrm->findForViewer($id, (array)$this->user) ?? [];
        $out = ['ok' => true, 'field' => $field, 'changed' => (bool)$changes] + $this->fieldValue($field, $row);
        if ($field === 'client_id') {
            $out['reset'] = array_key_exists('contact_id', $changes) ? ['contact_id' => $row['contact_id'] === null ? null : (int)$row['contact_id']] : [];
            $out['contacts'] = $this->contactChoices((int)($row['client_id'] ?? 0));
        }
        if ($changes && in_array($field, self::CARD_FIELDS, true)) $out['board'] = $this->boardPayload($id);
        Response::json($out);
    }

    // ── payments (admin only) ────────────────────────────────────────────

    /** POST /crm/api/projects/{id}/payments {label, amount, planned_date?} — always an expected payment: no received date is read here. */
    public function paymentCreate(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $this->assertCrmProject($id);
        if (!$this->finance()) return;
        $d = $req->jsonBody([]);
        if ($bad = $this->nonScalar($d, ['label', 'amount', 'planned_date'])) { $this->crmFail('invalid', 422, $bad); return; }
        try {
            $label = trim((string)($d['label'] ?? ''));
            if ($label === '') throw new CrmFieldError('label', 'text_required');
            $minor = CrmMoney::parseMajor($d['amount'] ?? null);
            if ($minor === null || $minor <= 0) throw new CrmFieldError('amount', 'invalid_amount');
            $pid = $this->payments->create($this->user, $id, [
                'label' => $label, 'amount_minor' => $minor, 'planned_date' => (string)($d['planned_date'] ?? ''),
            ]);
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        $this->crmEvents->payment($this->user, 'added', $this->payments->findById($this->user, $pid));
        $this->respondPayments($id);
    }

    /**
     * POST /crm/api/payments/{pid}/paid {paid_date: 'YYYY-MM-DD' (received) | null (back to expected)}.
     * The received date is always explicit — an absent or empty one is refused, never
     * replaced with today — and can't be later than today in the app timezone.
     */
    public function paymentPaid(Request $req, array $params): void
    {
        if (!$this->allowed() || !$this->finance()) return;
        $pay = $this->payments->findById($this->user, (int)$params['pid']);
        if (!$pay) { $this->crmNotFound(); return; }
        $id = (int)$pay['project_id'];
        $this->assertCrmProject($id);
        $d = $req->jsonBody([]);
        $date = array_key_exists('paid_date', $d) ? $d['paid_date'] : '';
        try {
            if ($date !== null) {
                $date = is_string($date) ? trim($date) : '';
                if (!ProjectCrmRepository::isDate($date)) throw new CrmFieldError('paid_date', 'invalid_date');
                if ($date > CrmFinance::today()) throw new CrmFieldError('paid_date', 'paid_date_future');
            }
            $this->payments->setPaid($this->user, (int)$pay['id'], $date);
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        $this->crmEvents->payment($this->user, $date === null ? 'unpaid' : 'paid', $this->payments->findById($this->user, (int)$pay['id']));
        $this->respondPayments($id);
    }

    /** POST /crm/api/payments/{pid}/delete — a paid payment is refused (409 crm_payment_paid): unmark first. */
    public function paymentDelete(Request $req, array $params): void
    {
        if (!$this->allowed() || !$this->finance()) return;
        $pay = $this->payments->findById($this->user, (int)$params['pid']);
        if (!$pay) { $this->crmNotFound(); return; }
        $id = (int)$pay['project_id'];
        $this->assertCrmProject($id);
        try { $this->payments->delete($this->user, (int)$pay['id']); }
        catch (CrmRuleViolation $e) { $this->crmError($e); return; }
        $this->crmEvents->payment($this->user, 'deleted', $pay);
        $this->respondPayments($id);
    }

    // ── reminders (admin + manager with project access) ──────────────────

    /** POST /crm/api/projects/{id}/reminders {text, due_date, user_id?} */
    public function reminderCreate(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $this->assertCrmProject($id);
        $d = $req->jsonBody([]);
        if ($bad = $this->nonScalar($d, ['text', 'due_date', 'user_id'])) { $this->crmFail('invalid', 422, $bad); return; }
        $to = isset($d['user_id']) && $d['user_id'] !== '' ? (int)$d['user_id'] : (int)$this->user['id'];
        try {
            $rid = $this->reminders->create($this->user, $id, $to, (string)($d['text'] ?? ''), (string)($d['due_date'] ?? ''));
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        $this->crmEvents->reminder($this->user, 'added', $this->reminders->findById($rid));
        $this->respondReminders($id);
    }

    /** POST /crm/api/reminders/{rid}/done {done: bool} */
    public function reminderDone(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $r = $this->reminders->findById((int)$params['rid']);
        if (!$r) { $this->crmNotFound(); return; }
        $id = (int)$r['project_id'];
        $this->assertCrmProject($id);
        $done = filter_var($req->jsonBody([])['done'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($done === null) { $this->crmFail('invalid', 422, 'done'); return; }
        $this->reminders->setDone((int)$r['id'], $done);
        $this->crmEvents->reminder($this->user, $done ? 'done' : 'reopened', $r);
        $this->respondReminders($id);
    }

    /** POST /crm/api/reminders/{rid}/delete */
    public function reminderDelete(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $r = $this->reminders->findById((int)$params['rid']);
        if (!$r) { $this->crmNotFound(); return; }
        $id = (int)$r['project_id'];
        $this->assertCrmProject($id);
        $this->reminders->delete((int)$r['id']);
        $this->crmEvents->reminder($this->user, 'deleted', $r);
        $this->respondReminders($id);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** First of $keys whose value in $d is set but not a scalar (arrays would become "Array"), else null. */
    private function nonScalar(array $d, array $keys): ?string
    {
        foreach ($keys as $k) if (isset($d[$k]) && !is_scalar($d[$k])) return $k;
        return null;
    }

    private function allowed(): bool
    {
        if ($this->user && RolePolicy::canUseCrm($this->user)) return true;
        $this->crmForbidden();
        return false;
    }

    private function finance(): bool
    {
        if (RolePolicy::canSeeCrmFinance((array)$this->user)) return true;
        $this->crmForbidden();
        return false;
    }

    private function respondPayments(int $id): void
    {
        Response::json(['ok' => true, 'html' => $this->renderer->payments((array)$this->user, $id), 'board' => $this->boardPayload($id)]);
    }

    private function respondReminders(int $id): void
    {
        Response::json(['ok' => true, 'html' => $this->renderer->reminders((array)$this->user, $id), 'board' => $this->boardPayload($id)]);
    }

    /** What the board needs after a panel write: the fresh card and its column's count/sums (same shape as /move). */
    private function boardPayload(int $id): array
    {
        $viewer = (array)$this->user;
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $card = $this->query->card($viewer, $id);
        $out = ['project_id' => $id, 'stage_id' => (int)($card['stage_id'] ?? 0), 'card_html' => '', 'column' => null];
        if (!$card) return $out;
        $out['card_html'] = $this->view->render('crm/board-card', ['card' => $card, 'money' => $money, 'locale' => user_locale()]);
        $col = $this->query->columnSummary($viewer, (int)$card['stage_id']);
        if (isset($col['sums'])) $col['sums_text'] = CrmMoney::formatMap($col['sums'], user_locale());
        $out['column'] = $col;
        return $out;
    }

    /** @return list<array{id:int,name:string}> */
    private function contactChoices(int $clientId): array
    {
        if ($clientId <= 0) return [];
        $out = [];
        foreach ($this->contacts->listForClient($clientId) as $c) $out[] = ['id' => (int)$c['id'], 'name' => (string)$c['name']];
        return $out;
    }

    /** @return array{value:mixed, display:string} the saved value and its text for the UI */
    private function fieldValue(string $field, array $row): array
    {
        $locale = user_locale();
        return match ($field) {
            'client_id'  => ['value' => $row['client_id'] === null ? null : (int)$row['client_id'], 'display' => (string)($row['client_name'] ?? '')],
            'contact_id' => ['value' => $row['contact_id'] === null ? null : (int)$row['contact_id'], 'display' => (string)($row['contact_name'] ?? '')],
            'type_id'    => ['value' => $row['type_id'] === null ? null : (int)$row['type_id'], 'display' => (string)($row['type_name'] ?? '')],
            'owner_id'   => ['value' => $row['owner_id'] === null ? null : (int)$row['owner_id'], 'display' => (string)($row['owner_name'] ?? '')],
            'deadline'   => ['value' => $row['deadline'], 'display' => $row['deadline'] ? date('d.m.Y', strtotime((string)$row['deadline'])) : ''],
            'amount'     => ['value' => (int)$row['amount_minor'] / 100, 'display' => CrmMoney::format((int)$row['amount_minor'], (string)$row['currency'], $locale)],
            'currency'   => ['value' => (string)$row['currency'], 'display' => CrmMoney::format((int)$row['amount_minor'], (string)$row['currency'], $locale)],
            default      => ['value' => $row[$field] ?? null, 'display' => (string)($row[$field] ?? '')],
        };
    }
}
