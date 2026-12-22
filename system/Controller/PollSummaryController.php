<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsPollAccess;
use App\Controller\Concerns\ReadsPollChoices;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ActivityLogRepository;
use App\Repository\PollRepository;
use App\Repository\PollVoteRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskRepository;
use App\View\Renderer;

/**
 *   POST /polls/{id}/create-summary-task → spawn a summary task in the attached project
 */
final class PollSummaryController extends BaseController
{
    use AssertsPollAccess, ReadsPollChoices;

    public function __construct(
        Renderer $view,
        ?array $user,
        private PollRepository $polls,
        private PollVoteRepository $votes,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private TaskColumnRepository $columns,
        private TaskRepository $tasks,
        private ActivityLogRepository $activity,
    ) {
        parent::__construct($view, $user);
        $this->requirePollManager();
    }

    public function createSummaryTask(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if ($poll['status'] !== PollRepository::STATUS_CLOSED) {
            Response::json(['error' => t('polls.error.summary_not_closed')], 409);
            return;
        }
        $projectId = !empty($poll['project_id']) ? (int)$poll['project_id'] : 0;
        if ($projectId <= 0) {
            Response::json(['error' => t('polls.error.no_project')], 409);
            return;
        }
        if (!empty($poll['summary_task_id'])) {
            Response::json(['error' => t('polls.error.summary_exists'), 'task_id' => (int)$poll['summary_task_id']], 409);
            return;
        }

        $tally  = $this->votes->tallyByChoice((int)$poll['id']);
        $total  = $this->votes->countTotal((int)$poll['id']);
        $fields = json_decode((string)$poll['fields_json'], true) ?: [];
        $labels = $this->choiceLabels($fields);

        // Task descriptions are stored as sanitized HTML and rendered through
        // LinkPreview::enhance() in views/tasks/show.php (NOT through the
        // Markdown service). Emit HTML directly using only tags HtmlSanitizer
        // permits — paragraphs + ul/li + strong — so the result reads cleanly
        // without a custom CSS pass.
        $esc = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Show all defined options, sorted by votes desc with stable definition
        // order for ties, so the summary mirrors the Stats tab.
        $countByKey = [];
        foreach ($tally as $r) { $countByKey[(string)$r['choice_key']] = (int)$r['count']; }
        $rows = [];
        foreach ($this->choiceOptions($fields) as $opt) {
            $key   = (string)$opt['key'];
            $count = $countByKey[$key] ?? 0;
            $rows[] = ['label' => $labels[$key] ?? $key, 'count' => $count];
        }
        usort($rows, fn($a, $b) => $b['count'] <=> $a['count']);

        $body  = '<p><strong>' . $esc(t('polls.summary.survey_label')) . '</strong> ' . $esc((string)$poll['title']) . '</p>';
        $body .= '<p>' . $esc(t('polls.summary.total', ['n' => (int)$total])) . '</p>';
        if ($rows) {
            $body .= '<ul>';
            foreach ($rows as $r) {
                $pct = $total > 0 ? round($r['count'] * 100 / $total, 1) : 0;
                $body .= '<li><strong>' . $esc((string)$r['label']) . '</strong> — '
                       . $esc(t('polls.votes_count', ['n' => (int)$r['count']])) . ' (' . $pct . '%)</li>';
            }
            $body .= '</ul>';
        }
        $body = \App\Service\HtmlSanitizer::clean($body);

        // Same destination rule as form auto-task: leftmost non-backlog column.
        $cols  = $this->columns->listForProject($projectId);
        $board = array_values(array_filter($cols, fn($c) => (int)($c['is_backlog'] ?? 0) === 0));
        usort($board, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
        $todoCol = $board[0] ?? null;
        if (!$todoCol) {
            Response::json(['error' => t('polls.error.no_column')], 409);
            return;
        }
        $taskId = $this->tasks->create(
            $projectId,
            (int)$todoCol['id'],
            mb_substr(t('polls.summary.task_title', ['title' => $poll['title']]), 0, 200),
            (int)$this->user['id'],
            $body
        );
        $this->polls->attachSummaryTask((int)$poll['id'], $taskId);

        $this->activity->log('poll.summary_task_created', (int)$this->user['id'], $projectId, $taskId,
            "created summary task for poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        Response::json(['ok' => true, 'task_id' => $taskId, 'url' => '/tasks/' . $taskId]);
    }
}
