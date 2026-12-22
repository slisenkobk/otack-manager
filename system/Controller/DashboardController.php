<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Csrf;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ActivityLogRepository;
use App\Repository\CrmDashboardReminders;
use App\Repository\ProjectRepository;
use App\Repository\TaskRepository;
use App\Service\CrmFinance;
use App\Service\ProjectAutoArchive;
use App\Service\RolePolicy;
use App\Service\Updater;
use App\View\Renderer;

final class DashboardController extends BaseController {
    /** Fills whole rows of the 1–4 column grid (.cards-row--auto). */
    private const MY_TASKS = 12;

    public function __construct(
        Renderer $view,
        ?array $user,
        private ProjectRepository $projects,
        private TaskRepository $tasks,
        private ActivityLogRepository $activity,
        private Updater $updater,
        private Csrf $csrf,
        private ?CrmDashboardReminders $crmReminders = null,
        private ?ProjectAutoArchive $autoArchive = null,
    ) {
        parent::__construct($view, $user);
    }

    public function moreActivity(Request $req, array $params = []): void {
        $isAdmin = $this->user['role'] === 'admin';
        $userId  = (int)$this->user['id'];
        $offset  = max(0, (int)($req->query['offset'] ?? 0));
        $limit   = 10;
        $batch = $this->activity->recentForUser($userId, $isAdmin, $limit + 1, $offset, RolePolicy::canUseCrm($this->user), RolePolicy::canViewFormsData($this->user));
        $hasMore = count($batch) > $limit;
        if ($hasMore) array_pop($batch);

        $items = array_map([$this, 'formatActivity'], $batch);
        // Same partial as the first screen, so language and time format match.
        $html = '';
        foreach ($items as $item) {
            $html .= $this->view->render('partials/activity-row', ['a' => $item]);
        }
        Response::json(['items' => $items, 'html' => $html, 'has_more' => $hasMore]);
    }

    /** GET /api/my-tasks?offset=N — the next "My tasks" cards. */
    public function moreTasks(Request $req, array $params = []): void {
        $isAdmin = $this->user['role'] === 'admin';
        $userId  = (int)$this->user['id'];
        $offset  = max(0, (int)($req->query['offset'] ?? 0));
        $tasks   = $this->tasks->listForAssignee($userId, self::MY_TASKS, $isAdmin, $offset);
        $remaining = max(0, $this->tasks->countOpenForAssignee($userId, $isAdmin) - $offset - count($tasks));
        Response::json([
            'html'      => $this->view->render('dashboard/my-task-cards', ['myTasks' => $tasks]),
            'remaining' => $remaining,
            'label'     => t('common.show_more', ['n' => $remaining]),
        ]);
    }

    /** GET /api/crm-reminders?offset=N — the next reminders of the widget. */
    public function moreReminders(Request $req, array $params = []): void {
        if (!$this->crmReminders || !RolePolicy::canUseCrm($this->user)) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }
        $offset    = max(0, (int)($req->query['offset'] ?? 0));
        $reminders = $this->crmReminders->forViewer($this->user, CrmFinance::today(), CrmDashboardReminders::LIMIT, $offset);
        $remaining = max(0, array_sum($reminders['counts']) - $offset - $reminders['shown']);
        Response::json([
            'html'      => $this->view->render('dashboard/crm-reminder-groups', ['reminders' => $reminders]),
            'remaining' => $remaining,
            'label'     => t('common.show_more', ['n' => $remaining]),
        ]);
    }

    private function formatActivity(array $row): array {
        $taskUrl    = $row['task_id'] ? '/tasks/' . (int)$row['task_id'] : null;
        $projectUrl = $row['project_id'] ? '/projects/' . (int)$row['project_id'] . '?tab=overview' : null;
        return [
            'created_at'   => $row['created_at'],
            'event'        => $row['event'],
            // An automatic row has to name somebody in actor_id (NOT NULL FK);
            // that person did nothing, so don't show them.
            'actor_name'   => $row['event'] === ProjectAutoArchive::EVENT
                ? t('activity.actor.system') : ($row['actor_name'] ?? 'Someone'),
            'project_id'   => $row['project_id'] !== null ? (int)$row['project_id'] : null,
            'project_name' => $row['project_name'] ?? null,
            'project_url'  => $projectUrl,
            'task_id'      => $row['task_id'] !== null ? (int)$row['task_id'] : null,
            'task_title'   => $row['task_title'] ?? null,
            'task_url'     => $taskUrl,
            'entity_url'   => $taskUrl ?? $projectUrl,
            'summary'      => mb_strimwidth((string)$row['summary'], 0, 120, '…'),
        ];
    }

    public function index(Request $req, array $params = []): void {
        $isAdmin = $this->user['role'] === 'admin';
        $userId  = (int)$this->user['id'];

        // Admin dashboard is the cheapest place to refresh the
        // updater's cached "available_version". `checkIfStale` is a
        // no-op when the cache is fresh and silently swallows network
        // errors, so this never blocks the dashboard.
        if ($isAdmin && Updater::isEnabled()) {
            $this->updater->checkIfStale();
        }
        // Same idea for projects paused for six months: once a day, never throws.
        $this->autoArchive?->runIfStale();

        $counters = $this->tasks->dashboardCounters($userId, $isAdmin);
        $trend    = $this->tasks->dashboardWeekTrend($userId, $isAdmin);
        $stats = [
            'open_projects' => $this->projects->countOpenForUser($userId, $isAdmin),
            'my_tasks'      => $this->tasks->countOpenForAssignee($userId, $isAdmin),
            'activity'      => $this->activity->countForUser($userId, $isAdmin, RolePolicy::canUseCrm($this->user), RolePolicy::canViewFormsData($this->user)),
            'open_tasks'    => $counters['open'],
            'backlog_tasks' => $counters['backlog'],
            'closed_tasks'  => $counters['closed'],
            'opened_week'   => $counters['opened_week'],
            'closed_week'   => $counters['closed_week'],
        ];

        $myTasks        = $this->tasks->listForAssignee($userId, self::MY_TASKS, $isAdmin);
        $recentProjects = $this->projects->recentForUser($userId, $isAdmin, 3);
        $projectTaskCounts = $this->tasks->countByProject(array_map(fn($p) => (int)$p['id'], $recentProjects));
        $recentActivity = array_map(
            [$this, 'formatActivity'],
            $this->activity->recentForUser($userId, $isAdmin, 10, 0, RolePolicy::canUseCrm($this->user), RolePolicy::canViewFormsData($this->user))
        );

        // CRM reminders widget (C6b): admin/manager only, employees get no widget at all.
        $crmReminders = '';
        if ($this->crmReminders && RolePolicy::canUseCrm($this->user)) {
            $crmReminders = $this->view->render('dashboard/crm-reminders', [
                'reminders' => $this->crmReminders->forViewer($this->user, CrmFinance::today()),
            ]);
        }

        $csrfToken = $this->csrf->token();
        $sidebar = $this->view->render('partials/sidebar', [
            'user'      => $this->user,
            'activeNav' => 'dashboard',
            'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user'  => $this->user,
            'crumb' => t('nav.dashboard'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => t('nav.dashboard'),
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('dashboard/index', [
                'user'           => $this->user,
                'stats'          => $stats,
                'trend'          => $trend,
                'myTasks'        => $myTasks,
                'recentProjects' => $recentProjects,
                'recentActivity' => $recentActivity,
                'projectTaskCounts' => $projectTaskCounts,
                'crmReminders'   => $crmReminders,
            ]),
        ]));
    }
}
