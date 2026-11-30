<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\RespondsCrmErrors;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CrmClientRepository;
use App\Repository\CrmContactRepository;
use App\Repository\ProjectCrmRepository;
use App\Service\CrmClientInput;
use App\Service\CrmFinance;
use App\Service\CrmMoney;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Clients (D6): /crm/clients list, /crm/clients/{id} page, and the JSON
 * endpoints under /crm/api (client create/update — also used by the "new
 * project" modal and project form — and contact CRUD). Admin and manager
 * only (employee: 403); a manager reaches only the clients
 * CrmClientRepository::findForViewer lets through (invisible = 404, contacts
 * included) and never receives money (D9).
 */
class CrmClientController extends BaseController
{
    use RespondsCrmErrors;

    public function __construct(
        Renderer $view,
        ?array $user,
        private CrmClientRepository $clients,
        private CrmContactRepository $contacts,
        private ProjectCrmRepository $projectCrm,
    ) {
        parent::__construct($view, $user);
    }

    // ── pages ────────────────────────────────────────────────────────────

    public function index(Request $req, array $params = []): void
    {
        if (!$this->canUse()) { Response::forbidden('CRM is for admins and managers'); return; }
        $q = trim((string)($req->query['q'] ?? ''));
        $finance = $this->finance();
        $byClient = [];
        if ($finance) {
            foreach ($this->projectCrm->listForViewer($this->user, true) as $p) {
                if ($p['client_id'] !== null) $byClient[(int)$p['client_id']][] = $p;
            }
        }
        $primary = $this->contacts->primaryByClient();
        $rows = [];
        foreach ($this->clients->listForViewer($this->user, $q) as $c) {
            $id = (int)$c['id'];
            $c['primary'] = $primary[$id] ?? null;
            $c['totals'] = $finance ? CrmMoney::lines(CrmFinance::totalsByCurrency($byClient[$id] ?? []), user_locale()) : [];
            $rows[] = $c;
        }
        $this->page(t('crm_clients.title'), t('crm_clients.title'), 'crm/clients-index', [
            'clients' => $rows, 'query' => $q, 'finance' => $finance,
        ]);
    }

    public function show(Request $req, array $params): void
    {
        if (!$this->canUse()) { Response::forbidden('CRM is for admins and managers'); return; }
        $client = $this->clients->findForViewer((int)$params['id'], $this->user);
        if (!$client) { Response::notFound(); return; }
        $finance = $this->finance();
        $projects = $this->projectCrm->listForViewer($this->user, true, (int)$client['id']);
        $this->page((string)$client['name'], (string)$client['name'], 'crm/clients-show', [
            'client'   => $client,
            'contacts' => $this->contacts->listForClient((int)$client['id']),
            'projects' => $projects,
            'finance'  => $finance,
            'totals'   => $finance ? CrmMoney::lines(CrmFinance::totalsByCurrency($projects), user_locale()) : [],
        ]);
    }

    // ── client JSON ──────────────────────────────────────────────────────

    /** Create a client; answers {ok, id, name} (the new-project modal and the project form use it). */
    public function create(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        try {
            $fields = CrmClientInput::client($req->jsonBody([]), true);
            $id = $this->clients->create($fields, (int)($this->user['id'] ?? 0));
        } catch (\InvalidArgumentException $e) { $this->crmError($e); return; }
        $row = $this->clients->findById($id) ?? [];
        Response::json(['ok' => true, 'id' => $id, 'name' => (string)($row['name'] ?? '')]);
    }

    /** Save one or more requisites; answers the stored (trimmed) values of the sent fields. */
    public function update(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $client = $this->visibleClient((int)$params['id']);
        if (!$client) return;
        try {
            $fields = CrmClientInput::client($req->jsonBody([]), false);
            if (!$fields) { $this->crmFail('invalid', 422); return; }
            $this->clients->update((int)$client['id'], $fields);
        } catch (\InvalidArgumentException $e) { $this->crmError($e); return; }
        $row = $this->clients->findById((int)$client['id']) ?? [];
        Response::json(['ok' => true, 'client' => array_intersect_key($row, $fields + ['id' => 1])]);
    }

    // ── contacts JSON ────────────────────────────────────────────────────

    public function contactCreate(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $client = $this->visibleClient((int)$params['id']);
        if (!$client) return;
        try {
            $id = $this->contacts->create((int)$client['id'], CrmClientInput::contact($req->jsonBody([]), true));
        } catch (\InvalidArgumentException $e) { $this->crmError($e); return; }
        Response::json(['ok' => true, 'contact' => $this->contactPayload($id), 'primary_id' => $this->primaryId((int)$client['id'])]);
    }

    public function contactUpdate(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $contact = $this->visibleContact((int)$params['id']);
        if (!$contact) return;
        try {
            $fields = CrmClientInput::contact($req->jsonBody([]), false);
            if (!$fields) { $this->crmFail('invalid', 422); return; }
            $this->contacts->update((int)$contact['id'], $fields);
        } catch (\InvalidArgumentException $e) { $this->crmError($e); return; }
        Response::json(['ok' => true, 'contact' => $this->contactPayload((int)$contact['id'])]);
    }

    public function contactPrimary(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $contact = $this->visibleContact((int)$params['id']);
        if (!$contact) return;
        $this->contacts->setPrimary((int)$contact['client_id'], (int)$contact['id']);
        Response::json(['ok' => true, 'primary_id' => (int)$contact['id']]);
    }

    /** Deleting the primary contact promotes the next one; answers the new primary id (or null). */
    public function contactDelete(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $contact = $this->visibleContact((int)$params['id']);
        if (!$contact) return;
        $clientId = (int)$contact['client_id'];
        $this->contacts->delete((int)$contact['id']);
        if ((int)$contact['is_primary'] === 1) {
            $rest = $this->contacts->listForClient($clientId);
            if ($rest) $this->contacts->setPrimary($clientId, (int)$rest[0]['id']);
        }
        Response::json(['ok' => true, 'primary_id' => $this->primaryId($clientId)]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function canUse(): bool { return $this->user && RolePolicy::canUseCrm($this->user); }

    private function finance(): bool { return $this->user && RolePolicy::canSeeCrmFinance($this->user); }

    private function allowed(): bool
    {
        if ($this->canUse()) return true;
        $this->crmForbidden();
        return false;
    }

    /** @return array<string,mixed>|null the client, or null after answering 404 */
    private function visibleClient(int $id): ?array
    {
        $client = $this->clients->findForViewer($id, $this->user);
        if (!$client) $this->crmNotFound();
        return $client;
    }

    /** @return array<string,mixed>|null the contact whose client the viewer can see, or null after 404 */
    private function visibleContact(int $id): ?array
    {
        $contact = $this->contacts->findById($id);
        if (!$contact || !$this->clients->findForViewer((int)$contact['client_id'], $this->user)) {
            $this->crmNotFound();
            return null;
        }
        return $contact;
    }

    /** @return array<string,mixed> */
    private function contactPayload(int $id): array
    {
        $c = $this->contacts->findById($id) ?? [];
        return [
            'id' => (int)($c['id'] ?? 0), 'name' => (string)($c['name'] ?? ''), 'role' => (string)($c['role'] ?? ''),
            'phone' => (string)($c['phone'] ?? ''), 'email' => (string)($c['email'] ?? ''),
            'is_primary' => (int)($c['is_primary'] ?? 0) === 1,
        ];
    }

    private function primaryId(int $clientId): ?int
    {
        foreach ($this->contacts->listForClient($clientId) as $c) {
            if ((int)$c['is_primary'] === 1) return (int)$c['id'];
        }
        return null;
    }

    /** @param array<string,mixed> $data */
    /** Overridable: tests capture the template + data instead of rendering the layout. */
    protected function page(string $title, string $crumb, string $template, array $data): void
    {
        $csrf = $this->csrfToken();
        Response::html($this->view->render('layouts/main', [
            'title'     => $title,
            'csrfToken' => $csrf,
            'sidebar'   => $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'crm-clients', 'csrfToken' => $csrf]),
            'topbar'    => $this->view->render('partials/topbar', ['user' => $this->user, 'crumb' => $crumb]),
            'content'   => $this->view->render($template, $data),
        ]));
    }
}
