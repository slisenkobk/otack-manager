<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsPollAccess;
use App\Controller\Concerns\ReadsPollChoices;
use App\Http\Request;
use App\Http\Response;
use App\Repository\PollRepository;
use App\Repository\PollVoteRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Service\RolePolicy;
use App\View\Renderer;
use App\View\ListMode;
use App\View\Pager;

/**
 * Admin/manager-facing Polls — the pages (read side).
 *
 *   GET  /polls                          → index, list with optional status filter
 *   GET  /polls/new                      → builder (new poll)
 *   GET  /polls/{id}                     → show: builder if draft, stats if active/closed
 *   GET  /api/polls/{id}/voters          → next batch for the Voters tab
 *
 * Writes live next door: PollSaveController (save/copy), PollLifecycleController
 * (activate/close/delete/rotate/project), PollSummaryController (summary task).
 */
final class PollController extends BaseController
{
    use AssertsPollAccess, ReadsPollChoices;

    private const PER_PAGE = 24; // whole rows of 3 cards
    private const VOTERS_PAGE_SIZE = 10;

    public function __construct(
        Renderer $view,
        ?array $user,
        private PollRepository $polls,
        private PollVoteRepository $votes,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
    ) {
        parent::__construct($view, $user);
        $this->requirePollManager();
    }

    public function index(Request $req, array $params = []): void
    {
        $status = (string)($req->query['status'] ?? '');
        if (!in_array($status, [PollRepository::STATUS_DRAFT, PollRepository::STATUS_ACTIVE, PollRepository::STATUS_CLOSED], true)) {
            $status = '';
        }
        $query   = trim((string)($req->query['q'] ?? ''));
        $isAdmin = RolePolicy::isAdmin($this->user);
        $userId  = (int)$this->user['id'];
        $total   = $this->polls->countForUser($userId, $isAdmin, $status ?: null, $query);
        $pager   = Pager::of($total, self::PER_PAGE, '/polls', $req->query);
        $rows    = $this->polls->listForUser($userId, $isAdmin, $status ?: null, $query, self::PER_PAGE, $pager['offset']);
        $counts  = $this->votes->countByPolls(array_map(fn($r) => (int)$r['id'], $rows));

        $csrf    = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'polls', 'csrfToken' => $csrf,
        ]);
        $topbar  = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => t('nav.polls'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => t('nav.polls'),
            'csrfToken' => $csrf,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('polls/index', [
                'polls'  => $rows,
                'counts' => $counts,
                'status' => $status,
                'query'  => $query,
                'mode'   => ListMode::forRequest('polls', $req->query, $req->cookies),
            ] + $pager),
        ]));
    }

    public function builder(Request $req, array $params = []): void
    {
        // /polls/new — fresh poll with locked preset fields seeded by the repo.
        $this->renderEditor(null);
    }

    public function show(Request $req, array $params): void
    {
        $id   = (int)$params['id'];
        $poll = $this->polls->findById($id);
        if (!$poll) { Response::notFound(); return; }
        if (!$this->canManage($poll)) { Response::forbidden(t('polls.error.not_yours')); return; }

        if ($poll['status'] === PollRepository::STATUS_DRAFT) {
            $this->renderEditor($poll);
            return;
        }
        $tab = (string)($req->query['tab'] ?? 'stats');
        if (!in_array($tab, ['stats', 'voters', 'project', 'embed'], true)) $tab = 'stats';
        $this->renderStats($poll, $tab);
    }

    /**
     * JSON endpoint for the Voters tab's lazy-load. Mirrors the dashboard
     * activity pagination pattern: returns `{items, has_more}` with the next
     * batch keyed by `?offset=`.
     */
    public function votersJson(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        $offset = max(0, (int)($req->query['offset'] ?? 0));
        $batch = $this->votes->listVoters((int)$poll['id'], $offset, self::VOTERS_PAGE_SIZE + 1);
        $hasMore = count($batch) > self::VOTERS_PAGE_SIZE;
        if ($hasMore) array_pop($batch);
        $labels = $this->choiceLabels(json_decode((string)$poll['fields_json'], true) ?: []);
        $items = array_map(function ($v) use ($labels) {
            return [
                'contact'      => (string)$v['contact'],
                'choice_key'   => (string)$v['choice_key'],
                'choice_label' => $labels[(string)$v['choice_key']] ?? (string)$v['choice_key'],
                'created_at'   => (string)$v['created_at'],
            ];
        }, $batch);
        Response::json(['items' => $items, 'has_more' => $hasMore]);
    }

    private function renderEditor(?array $poll): void
    {
        $isAdmin  = RolePolicy::isAdmin($this->user);
        $projects = $this->projects->listForUser((int)$this->user['id'], $isAdmin);

        $csrf    = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'polls', 'csrfToken' => $csrf,
        ]);
        $topbar  = $this->view->render('partials/topbar', [
            'user'  => $this->user,
            'crumb' => $poll ? t('polls.crumb_edit', ['title' => $poll['title']]) : t('polls.new_poll'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $poll ? t('polls.edit_title') : t('polls.new_poll'),
            'csrfToken' => $csrf,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('polls/builder', [
                'poll'         => $poll,
                'csrfToken'    => $csrf,
                'projects'     => $projects,
                'defaultFields' => PollRepository::defaultFields(),
            ]),
        ]));
    }

    private function renderStats(array $poll, string $tab = 'stats'): void
    {
        $pollId = (int)$poll['id'];
        $total  = $this->votes->countTotal($pollId);
        $fields = json_decode((string)$poll['fields_json'], true) ?: [];
        $labels = $this->choiceLabels($fields);

        $rows = [];
        $voters = [];
        $perPage = self::VOTERS_PAGE_SIZE;
        if ($tab === 'voters') {
            // First page is server-rendered; the rest streams in via /api/polls/{id}/voters.
            $voters = $this->votes->listVoters($pollId, 0, $perPage);
            foreach ($voters as &$v) {
                $v['choice_label'] = $labels[(string)$v['choice_key']] ?? (string)$v['choice_key'];
            }
            unset($v);
        } else {
            // Show every option from the poll definition, not only ones that
            // received votes — empty 0% rows give the admin a full picture.
            // Iterate the choice field's options for stable order; merge in
            // counts from tallyByChoice (keyed by choice_key).
            $tally = $this->votes->tallyByChoice($pollId);
            $countByKey = [];
            foreach ($tally as $r) { $countByKey[(string)$r['choice_key']] = (int)$r['count']; }
            foreach ($this->choiceOptions($fields) as $opt) {
                $key   = (string)$opt['key'];
                $count = $countByKey[$key] ?? 0;
                $rows[] = [
                    'key'   => $key,
                    'label' => $labels[$key] ?? $key,
                    'count' => $count,
                    'pct'   => $total > 0 ? round($count * 100 / $total, 1) : 0.0,
                ];
            }
            // Sort by count desc so the leading option is on top, but keep a
            // stable tiebreaker so 0-vote rows stay in definition order.
            usort($rows, function ($a, $b) {
                return $b['count'] <=> $a['count'];
            });
        }

        $project  = !empty($poll['project_id']) ? $this->projects->findById((int)$poll['project_id']) : null;
        $isAdmin  = RolePolicy::isAdmin($this->user);
        // The project list is only needed for the Project tab; loading it
        // unconditionally is cheap and lets the tab markup stay simple.
        $projects = $this->projects->listForUser((int)$this->user['id'], $isAdmin);

        $csrf    = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'polls', 'csrfToken' => $csrf,
        ]);
        $topbar  = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => t('polls.crumb_show', ['title' => $poll['title']]),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $poll['title'],
            'csrfToken' => $csrf,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('polls/show', [
                'poll'     => $poll,
                'tally'    => $rows,
                'total'    => $total,
                'project'  => $project,
                'projects' => $projects,
                'tab'      => $tab,
                'voters'   => $voters,
                'perPage'  => $perPage,
            ]),
        ]));
    }
}
