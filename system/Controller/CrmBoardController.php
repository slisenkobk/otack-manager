<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsCrmProject;
use App\Controller\Concerns\RespondsCrmErrors;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CrmClientRepository;
use App\Repository\CrmProjectQuery;
use App\Repository\CrmProjectTypeRepository;
use App\Repository\CrmStageRepository;
use App\Repository\ProjectCrmRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\CrmEvents;
use App\Service\CrmFieldError;
use App\Service\CrmMoney;
use App\Service\CrmProjects;
use App\Service\CrmRuleViolation;
use App\Service\DomainEvents;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Pipeline board (/crm, C4): page, paged cards, drag/"Move to…", new project,
 * add an existing project, inline client create (not final: tests override crmAbort). Admin and manager only (D2);
 * money is part of the payload for admins only (D9). A project the request
 * works on goes through assertCrmProject() once (A12); enrolling is the one
 * write on a project that is not (yet) a client project.
 */
class CrmBoardController extends BaseController
{
    use RespondsCrmErrors, AssertsCrmProject;

    public function __construct(
        Renderer $view,
        ?array $user,
        private ProjectCrmRepository $projectCrm,
        private ProjectMemberRepository $members,
        private CrmProjectQuery $query,
        private CrmStageRepository $stages,
        private CrmProjectTypeRepository $types,
        private CrmClientRepository $clients,
        private ProjectRepository $projects,
        private UserRepository $users,
        private CrmProjects $crmProjects,
        private DomainEvents $domainEvents,
        private CrmEvents $crmEvents,
    ) {
        parent::__construct($view, $user);
    }

    // ── page ─────────────────────────────────────────────────────────────

    public function index(Request $req, array $params = []): void
    {
        if (!$this->user || !RolePolicy::canUseCrm($this->user)) { Response::forbidden('No CRM access'); return; }
        $csrf = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'crm', 'csrfToken' => $csrf]);
        $topbar  = $this->view->render('partials/topbar', ['user' => $this->user, 'crumb' => t('crm_board.title')]);
        Response::html($this->view->render('layouts/main', [
            'title' => t('crm_board.title'), 'csrfToken' => $csrf, 'sidebar' => $sidebar, 'topbar' => $topbar,
            'content' => $this->content((int)($req->query['project'] ?? 0)),
        ]));
    }

    /** Board body (HTML) for the current viewer; `$focus` = project id from ?project= (C5 opens its panel on it). */
    public function content(int $focus = 0): string
    {
        $viewer = (array)$this->user;
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $columns = $this->query->board($viewer);
        return $this->view->render('crm/board', [
            'columns' => $columns,
            'money'   => $money,
            'focus'   => $focus,
            'meId'    => (int)($this->user['id'] ?? 0),
            'locale'  => user_locale(),
            'types'   => $this->types->listAll(),
            'clients' => $this->clients->listForViewer($viewer),
            'owners'  => $this->ownerChoices(),
            'currencies' => ProjectCrmRepository::CURRENCIES,
            'stages'  => array_column($columns, 'stage'),
        ]);
    }

    // ── JSON ─────────────────────────────────────────────────────────────

    /** GET /crm/api/stages/{id}/cards?offset=N — the next page of a column. */
    public function stageCards(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $stageId = (int)$params['id'];
        if (!$this->stages->findById($stageId)) { $this->crmNotFound(); return; }
        $offset = max(0, (int)($req->query['offset'] ?? 0));
        $viewer = (array)$this->user;
        $cards = $this->query->cards($viewer, $stageId, $offset, CrmProjectQuery::PAGE);
        $total = $this->query->columnSummary($viewer, $stageId)['total'];
        Response::json([
            'ok'          => true,
            'html'        => $this->renderCards($cards),
            'ids'         => array_map(fn($c) => (int)$c['project_id'], $cards),
            'next_offset' => $offset + count($cards),
            'has_more'    => $offset + count($cards) < $total,
        ]);
    }

    /** POST /crm/api/projects/{id}/move {stage_id, position? | prev_id?, next_id?} */
    public function move(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $this->assertCrmProject($id);
        $d = $req->jsonBody([]);
        $stageId = (int)($d['stage_id'] ?? 0);
        $to = $stageId > 0 ? $this->stages->findById($stageId) : null;
        if (!$to) { $this->crmFail('invalid_stage', 422); return; }
        $position = null;
        if (isset($d['position']) && is_numeric($d['position'])) {
            $position = (float)$d['position'];
        } elseif (isset($d['prev_id']) || isset($d['next_id'])) {
            $prev = $this->neighbourPosition($d['prev_id'] ?? null, $stageId, $id);
            $next = $this->neighbourPosition($d['next_id'] ?? null, $stageId, $id);
            $position = ($prev !== null || $next !== null) ? TaskRepository::computePosition($prev, $next) : null;
        }
        $fromId = (int)($this->projectCrm->findRaw($id)['stage_id'] ?? 0);
        $res = $this->projectCrm->moveToStage($id, $stageId, $position, (int)$this->user['id']);
        if ($res === null) { $this->crmFail('invalid_stage', 422); return; }
        if ($res['changed']) {
            $name = (string)($this->projects->findById($id)['name'] ?? '');
            $this->domainEvents->projectStageChanged($this->user, $id, $name, $res['from'], $res['to']);
        }
        $viewer = (array)$this->user;
        $columns = [$this->columnPayload($stageId)];
        if ($res['changed'] && $fromId > 0) $columns[] = $this->columnPayload($fromId);
        Response::json([
            'ok' => true, 'project_id' => $id, 'changed' => $res['changed'],
            'stage' => ['id' => (int)$to['id'], 'name' => $to['name'], 'phase' => $to['phase'], 'color' => $to['color']],
            'columns' => $columns,
        ]);
    }

    /** GET /crm/api/board/candidates?q= — existing projects that may enter the pipeline. */
    public function candidates(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        Response::json(['ok' => true, 'projects' => $this->query->enrollCandidates((array)$this->user, (string)($req->query['q'] ?? ''))]);
    }

    /** POST /crm/api/projects/{id}/enroll {stage_id?} — add an existing project to the pipeline. */
    public function enroll(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { $this->crmNotFound(); return; }
        if (!RolePolicy::isAdmin($this->user) && !$this->members->isMember($id, (int)$this->user['id'])) { $this->crmForbidden(); return; }
        $d = $req->jsonBody([]);
        $stageId = isset($d['stage_id']) && $d['stage_id'] !== '' ? (int)$d['stage_id'] : null;
        try {
            $added = $this->projectCrm->enroll($id, ['owner_id' => (int)$this->user['id']], $stageId, $this->user);
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        if (!$added) { $this->crmFail('invalid', 409); return; }
        $this->respondEntered($id);
    }

    /** POST /crm/api/board/projects {name, client_id?, type_id?, owner_id?, stage_id?, amount?, currency?} */
    public function createProject(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $d = $req->jsonBody([]);
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') { $this->crmFail('name_required', 422); return; }
        $name = mb_substr($name, 0, 200);
        $fields = [];
        foreach (['client_id', 'type_id', 'owner_id'] as $k) {
            if (array_key_exists($k, $d)) $fields[$k] = $d[$k];
        }
        try {
            if (RolePolicy::canSeeCrmFinance($this->user)) {
                $raw = $d['amount'] ?? '';
                if ($raw !== '' && $raw !== null) {
                    $minor = CrmMoney::parseMajor($raw);
                    if ($minor === null) throw new CrmFieldError('amount_minor', 'invalid_amount', 'Invalid amount');
                    $fields['amount_minor'] = $minor;
                    $fields['currency'] = (string)($d['currency'] ?? 'PLN');
                }
            }
            $stageId = isset($d['stage_id']) && $d['stage_id'] !== '' ? (int)$d['stage_id'] : null;
            $id = $this->crmProjects->createClientProject($this->user, $name, $fields, $stageId);
        } catch (\InvalidArgumentException | CrmRuleViolation $e) { $this->crmError($e); return; }
        $this->domainEvents->projectCreated($this->user, $id, $name);
        $this->respondEntered($id);
    }

    /** POST /crm/api/board/clients {name, kind?} — inline "new client" from the project modal. */
    public function createClient(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $d = $req->jsonBody([]);
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') { $this->crmFail('name_required', 422); return; }
        $id = $this->clients->create(['name' => mb_substr($name, 0, 200), 'kind' => $d['kind'] ?? 'company'], (int)$this->user['id']);
        $client = $this->clients->findForViewer($id, (array)$this->user);
        Response::json(['ok' => true, 'client' => ['id' => $id, 'name' => (string)($client['name'] ?? $name)]]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function allowed(): bool
    {
        if ($this->user && RolePolicy::canUseCrm($this->user)) return true;
        $this->crmForbidden();
        return false;
    }

    /** Events + the card payload after a project entered the pipeline (new or existing). */
    private function respondEntered(int $projectId): void
    {
        $viewer = (array)$this->user;
        $stageId = (int)($this->projectCrm->findRaw($projectId)['stage_id'] ?? 0);
        $stage = $this->stages->findById($stageId) ?? [];
        if ($stage) $this->crmEvents->projectEnrolled($this->user, $projectId, $stage);
        $card = $this->query->card($viewer, $projectId);
        Response::json([
            'ok' => true, 'project_id' => $projectId, 'stage_id' => $stageId,
            'html' => $card ? $this->renderCards([$card]) : '',
            'columns' => [$this->columnPayload($stageId)],
        ]);
    }

    /** Column count (+ for admins the per-currency sums as ready-to-show text) after a write. */
    private function columnPayload(int $stageId): array
    {
        $col = $this->query->columnSummary((array)$this->user, $stageId);
        if (isset($col['sums'])) $col['sums_text'] = CrmMoney::formatMap($col['sums'], user_locale());
        return $col;
    }

    /** @param list<array<string,mixed>> $cards */
    private function renderCards(array $cards): string
    {
        $money = RolePolicy::canSeeCrmFinance((array)$this->user);
        $html = '';
        foreach ($cards as $card) {
            $html .= $this->view->render('crm/board-card', ['card' => $card, 'money' => $money, 'locale' => user_locale()]);
        }
        return $html;
    }

    /** stage_position of a neighbour card, only when it really sits in $stageId (and isn't the moved card). */
    private function neighbourPosition(mixed $projectId, int $stageId, int $movedId): ?float
    {
        $pid = (int)$projectId;
        if ($pid <= 0 || $pid === $movedId) return null;
        $row = $this->projectCrm->findRaw($pid);
        return $row && (int)$row['stage_id'] === $stageId ? (float)$row['stage_position'] : null;
    }

    /** Responsible-person choices for a new project: approved admins plus the current user (the project's only member). */
    private function ownerChoices(): array
    {
        $out = [];
        foreach ($this->users->listAll() as $u) {
            if (($u['status'] ?? '') !== 'approved') continue;
            if (($u['role'] ?? '') === 'admin' || (int)$u['id'] === (int)($this->user['id'] ?? 0)) {
                $out[] = ['id' => (int)$u['id'], 'name' => (string)$u['name']];
            }
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }
}
