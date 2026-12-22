<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\CrmClientRepository;
use App\Repository\ProjectListQuery;
use App\Repository\ProjectMemberRepository;
use App\Repository\TagRepository;
use App\Repository\TaskRepository;
use App\Service\ProjectAutoArchive;
use App\Service\RolePolicy;
use App\View\ProjectListView;
use App\View\Renderer;

/**
 * GET /projects (#93): status tabs, filters and pages shared by the list and
 * the cards view; the chosen view is remembered in a cookie.
 */
class ProjectListController extends BaseController
{
    public const VIEWS = ['list', 'cards'];
    public const VIEW_COOKIE = 'projects_view';

    public function __construct(
        Renderer $view,
        ?array $user,
        private ProjectListQuery $query,
        private ProjectMemberRepository $members,
        private TaskRepository $tasks,
        private TagRepository $tags,
        private CrmClientRepository $clients,
        private ?ProjectAutoArchive $autoArchive = null,
    ) {
        parent::__construct($view, $user);
    }

    public function index(Request $req, array $params = []): void
    {
        $this->autoArchive?->runIfStale(); // projects paused for six months; once a day, never throws
        [$mode, $remember] = self::chooseView($req->query, $req->cookies);
        if ($remember) $this->rememberView($mode);
        $csrf = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'projects', 'csrfToken' => $csrf]);
        $topbar  = $this->view->render('partials/topbar', ['user' => $this->user, 'crumb' => t('nav.projects'), 'crumbSub' => t('projects.list.subtitle')]);
        Response::html($this->view->render('layouts/main', [
            'title' => t('nav.projects'), 'csrfToken' => $csrf, 'sidebar' => $sidebar, 'topbar' => $topbar,
            'content' => $this->content($req->query, $mode),
        ]));
    }

    /** Page body for the current viewer; $raw = the request's query params. */
    public function content(array $raw, string $mode): string
    {
        $viewer = (array)$this->user;
        $res    = $this->query->page($viewer, $raw);
        $f      = $res['filters'];
        $counts = $this->query->statusCounts($viewer, $f);
        $owned  = RolePolicy::isAdmin($viewer) ? null : array_flip($this->members->ownedProjectIds((int)($viewer['id'] ?? 0)));
        $mayPin = !RolePolicy::isEmployee($viewer); // with ownership: same rule as togglePin (canEditProject)
        $rows   = array_map(function (array $r) use ($owned, $mayPin): array {
            $r['can_edit'] = $owned === null || isset($owned[$r['id']]); // same rule as ProjectController::editForm
            $r['can_pin'] = $mayPin && $r['can_edit'];
            return $r;
        }, $res['rows']);
        $urlView = in_array($raw['view'] ?? null, self::VIEWS, true) ? $raw['view'] : null;
        return $this->view->render('projects/index', [
            'mode'             => $mode,
            'rows'             => $rows,
            'total'            => $res['total'],
            'page'             => $res['page'],
            'pages'            => $res['pages'],
            'f'                => $f,
            'counts'           => $counts,
            'links'            => new ProjectListView($f, $urlView),
            // Cards keep their "open / total" counter, which leaves out the backlog.
            'taskCounts'       => $mode === 'cards' ? $this->tasks->countByProject(array_column($rows, 'id')) : [],
            'tags'             => $this->tags->listForScope('project'),
            'clients'          => RolePolicy::canUseCrm($viewer) ? $this->clients->listForViewer($viewer) : null,
            'canCreateProject' => RolePolicy::canCreateProject($this->user),
        ]);
    }

    /**
     * ?view= wins over the cookie; anything outside VIEWS is ignored.
     *
     * @return array{0:string, 1:bool} view and whether to remember it
     */
    public static function chooseView(array $query, array $cookies): array
    {
        if (in_array($query['view'] ?? null, self::VIEWS, true)) return [$query['view'], true];
        $saved = $cookies[self::VIEW_COOKIE] ?? null;
        return [in_array($saved, self::VIEWS, true) ? $saved : self::VIEWS[0], false];
    }

    /** @return array<string,mixed> */
    public static function cookieOptions(): array
    {
        return ['expires' => time() + 31536000, 'path' => '/projects', 'samesite' => 'Lax', 'httponly' => true];
    }

    protected function rememberView(string $mode): void
    {
        setcookie(self::VIEW_COOKIE, $mode, self::cookieOptions());
    }
}
