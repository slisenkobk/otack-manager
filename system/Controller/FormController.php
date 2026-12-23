<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\FrameEmbed;
use App\Http\Request;
use App\Http\Response;
use App\Http\ValidationException;
use App\Http\Validator;
use App\Repository\ActivityLogRepository;
use App\Repository\FormRepository;
use App\Repository\ProjectRepository;
use App\Service\EventBus;
use App\Service\FormDefinition;
use App\Service\FormWriter;
use App\Service\RolePolicy;
use App\View\Renderer;
use App\View\ListMode;
use App\View\Pager;

final class FormController extends BaseController
{
    private const PER_PAGE = 24; // whole rows of 3 cards

    public function __construct(
        Renderer $view,
        ?array $user,
        private FormRepository $forms,
        private ProjectRepository $projects,
        private FormWriter $writer,
        private ActivityLogRepository $activity,
        private EventBus $events,
    ) {
        parent::__construct($view, $user);
        if (!RolePolicy::canManageForms($this->user)) {
            Response::forbidden('Forms are managed by admins and managers'); exit;
        }
    }

    public function index(Request $req, array $params = []): void {
        $query = trim((string)($req->query['q'] ?? ''));
        // Managers see only what they can open (canEdit).
        $ownerId = RolePolicy::isAdmin($this->user) ? null : (int)$this->user['id'];
        $counts  = $this->forms->countByKind($query, $ownerId);
        $kind    = in_array($req->query['kind'] ?? null, ['form', 'quiz'], true) ? $req->query['kind'] : '';
        $pager   = Pager::of($counts[$kind], self::PER_PAGE, '/forms', $req->query);
        $list    = $this->forms->listAll($query, $ownerId, $kind, self::PER_PAGE, $pager['offset']);
        $csrf = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'forms', 'csrfToken' => $csrf,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => t('nav.forms'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => t('nav.forms'),
            'csrfToken' => $csrf,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('forms/index', [
                'forms'  => $list,
                'query'  => $query,
                'kind'   => $kind,
                'counts' => $counts,
                'mode'   => ListMode::forRequest('forms', $req->query, $req->cookies),
            ] + $pager),
        ]));
    }

    public function builder(Request $req, array $params = []): void {
        $id = isset($params['id']) ? (int)$params['id'] : 0;
        $form = $id ? $this->forms->findById($id) : null;
        if ($id && !$form) { Response::notFound(); return; }
        if ($form && !$this->canEdit($form)) { Response::forbidden('You do not own this form'); return; }

        $isAdmin   = RolePolicy::isAdmin($this->user);
        $projects  = $this->projects->listForUser((int)$this->user['id'], $isAdmin);

        $csrf = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'forms', 'csrfToken' => $csrf,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => $form ? t('forms.crumb_edit', ['title' => $form['title']]) : t('forms.new_form'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $form ? t('forms.edit_title') : t('forms.new_form'),
            'csrfToken' => $csrf,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('forms/builder', [
                'form'       => $form,
                'csrfToken'  => $csrf,
                'fieldTypes' => FormDefinition::FIELD_TYPES,
                'projects'   => $projects,
                // /forms/new?kind=quiz opens the builder on a quiz.
                'definition' => FormDefinition::decode($form ?? ['kind' => $req->query['kind'] ?? null]),
            ]),
        ]));
    }

    public function save(Request $req, array $params = []): void {
        $data = $req->jsonBody([]);
        try {
            $clean = Validator::for($data)->required('title')->clean();
        } catch (ValidationException $e) {
            Response::json(['error' => 'Title required', 'fields' => $e->fields], 422); return;
        }

        $id = !empty($params['id']) ? (int)$params['id'] : null;
        if ($id !== null) {
            $existing = $this->forms->findById($id);
            if (!$existing) { Response::json(['error' => 'Not found'], 404); return; }
            if (!$this->canEdit($existing)) {
                Response::json(['error' => 'Forbidden'], 403); return;
            }
        }
        // A page opened before this field existed does not send it: the list stays.
        $embed = [];
        if (isset($data['embed_domains'])) {
            [$domains, $error] = FrameEmbed::parse($data['embed_domains']);
            if ($error) {
                $message = FrameEmbed::message($error);
                Response::json(['error' => $message, 'fields' => ['embed_domains' => $message]], 422); return;
            }
            $embed = ['embed_domains' => $domains];
        }
        $saved = $this->writer->save($this->user, ['title' => $clean['title']] + $embed + $data, $id);
        // The builder takes the definition back: keys and steps may have changed.
        Response::json(['ok' => true, 'id' => $saved['id']] + $saved['definition'] + $embed);
    }

    public function regenerateHash(Request $req, array $params): void {
        $id = (int)$params['id'];
        $form = $this->forms->findById($id);
        if (!$form) { Response::json(['error' => 'Not found'], 404); return; }
        if (!$this->canEdit($form)) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }
        $hash = $this->forms->rotateHash($id);
        Response::json([
            'ok'   => true,
            'hash' => $hash,
            'url'  => \abs_url('/f/' . $hash),
        ]);
    }

    public function delete(Request $req, array $params): void {
        $id = (int)$params['id'];
        $form = $this->forms->findById($id);
        if (!$form) { Response::json(['error' => 'Not found'], 404); return; }
        if (!$this->canEdit($form)) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }
        $title = $form['title'];
        $this->forms->delete($id);
        $this->activity->log('form.deleted', (int)$this->user['id'], null, null,
            "deleted form '$title'", ['form_id' => $id]);
        $this->events->fire('form.deleted', [
            'form_id' => $id, 'title' => $title, 'actor_name' => $this->user['name'],
        ]);
        Response::json(['ok' => true]);
    }

    /**
     * Clone an existing form. Same title (with "(copy)" suffix), same fields,
     * steps and promo code, same footer, sites and integration settings, but a fresh
     * hash so the public URL is new and the original form's link stays live.
     */
    public function copy(Request $req, array $params): void {
        $id  = (int)$params['id'];
        $src = $this->forms->findById($id);
        if (!$src) { Response::json(['error' => 'Not found'], 404); return; }
        if (!$this->canEdit($src)) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }

        $definition = FormDefinition::decode($src);
        $footer   = json_decode((string)$src['footer_json'], true) ?: [];
        $newTitle = mb_substr(trim($src['title']) . ' (copy)', 0, 200);

        // Re-validate the attached project: source may have been attached to a
        // project the current user can no longer reach; in that case we drop
        // the link rather than transferring it silently. When the link is
        // dropped, auto-task settings must be cleared too so the copy doesn't
        // end up in a contradictory state (auto_create_task=1, project_id=NULL).
        $projectId = !empty($src['project_id']) ? (int)$src['project_id'] : null;
        if ($projectId !== null && !$this->writer->canAttachToProject($this->user, $projectId)) {
            $projectId = null;
        }
        $copyAutoTask = $projectId !== null && !empty($src['auto_create_task']);
        $copyTaskTpl  = $projectId !== null && !empty($src['task_title_template'])
            ? (string)$src['task_title_template']
            : null;
        $copySuccess  = !empty($src['success_message']) ? (string)$src['success_message'] : null;

        $newId = $this->forms->create(
            $newTitle,
            $src['description'] !== '' ? (string)$src['description'] : null,
            $definition['fields'],
            $footer,
            (int)$this->user['id'],
            (string)($src['locale'] ?? 'en'),
            $projectId,
            $copyAutoTask,
            $copyTaskTpl,
            $copySuccess,
            $definition,
            FrameEmbed::domains($src)
        );

        $this->activity->log('form.created', (int)$this->user['id'], null, null,
            "duplicated form '{$src['title']}' as '$newTitle'",
            ['form_id' => $newId, 'source_form_id' => $id]);
        $this->events->fire('form.created', [
            'form_id' => $newId, 'title' => $newTitle, 'actor_name' => $this->user['name'],
            'url'     => \abs_url('/forms/' . $newId),
        ]);
        Response::json(['ok' => true, 'id' => $newId, 'url' => '/forms/' . $newId]);
    }

    /** Admin: any form. Manager: only forms they created. */
    private function canEdit(array $form): bool {
        return RolePolicy::isAdmin($this->user) || (int)$form['created_by'] === (int)$this->user['id'];
    }
}
