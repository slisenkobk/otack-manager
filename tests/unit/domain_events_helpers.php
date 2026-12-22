<?php
declare(strict_types=1);

// Shared harness for test_domain_events.php: input stream stub, temp DB setup,
// API/web factories and event/activity readers.

use App\Database\Connection;
use App\Database\Migrations;
use App\Database\SchemaBootstrap;
use App\Http\Request;
use App\Repository\{ActivityLogRepository, AttachmentRepository, CommentRepository, CrmPaymentRepository,
    FormSubmissionRepository, PollRepository, ProjectMemberRepository, ProjectRepository,
    TagRepository, TaskColumnRepository, TaskLinkRepository, TaskParticipantRepository, TaskRepository,
    UserRepository};
use App\Service\{DomainEvents, EntityLifecycle, EventBus, TaskPromotion};

/**
 * Serves a fixed body for php://input so web controllers (Request::jsonBody)
 * and API handlers (BaseHandler::readBody) both see the test payload.
 */
final class _DeInputStream
{
    public static string $body = '';
    public $context;
    private int $pos = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->pos = 0;
        return $path === 'php://input';
    }
    public function stream_read(int $count): string|false
    {
        $chunk = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }
    public function stream_eof(): bool { return $this->pos >= strlen(self::$body); }
    public function stream_stat(): array { return ['size' => strlen(self::$body)]; }
}

/** Run $fn with php://input = json($body); returns [result, echoed output]. */
function _de_with_body(array $body, callable $fn): array
{
    _DeInputStream::$body = json_encode($body);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', _DeInputStream::class);
    // Response::json() calls header()/http_response_code(); the runner has
    // already printed, so CLI warns "headers already sent". Swallow only that.
    set_error_handler(fn(int $no, string $msg) => str_contains($msg, 'headers already sent'), E_WARNING);
    ob_start();
    try {
        $result = $fn();
    } finally {
        $out = (string)ob_get_clean();
        restore_error_handler();
        stream_wrapper_restore('php');
    }
    return [$result, $out];
}

/**
 * Fresh DB + the whole object graph both paths need.
 * @return array<string,mixed>
 */
function _de_setup(): array
{
    $file = sys_get_temp_dir() . '/otack-de-' . uniqid() . '.sqlite';
    $pdo  = Connection::open($file);
    Migrations::run(new SchemaBootstrap($pdo));

    $users = new UserRepository($pdo);
    $adminId = $users->create('admin@x', 'h', 'Owner');
    $bobId   = $users->create('bob@x', 'h', 'Bob');
    $pdo->prepare("UPDATE users SET role = 'admin', status = 'approved' WHERE id = ?")->execute([$adminId]);
    $pdo->prepare("UPDATE users SET status = 'approved' WHERE id = ?")->execute([$bobId]);
    $admin = $users->findById($adminId);

    $projects = new ProjectRepository($pdo);
    $members  = new ProjectMemberRepository($pdo);
    $columns  = new TaskColumnRepository($pdo);
    $tasks    = new TaskRepository($pdo);
    $comments = new CommentRepository($pdo);
    $activity = new ActivityLogRepository($pdo);

    $pid = $projects->create('Board', null, $adminId);
    $members->add($pid, $adminId, 'owner');
    $columns->seedDefaults($pid);
    $cols = $columns->listForProject($pid);
    $board = array_values(array_filter($cols, fn($c) => (int)($c['is_backlog'] ?? 0) === 0));
    usort($board, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
    $todo = $board[0];
    $next = $board[1];
    $taskId = $tasks->create($pid, (int)$todo['id'], 'Ship it', $adminId);

    $bus = new EventBus();
    $recorded = new \ArrayObject();
    foreach (['comment.created', 'comment.deleted', 'task.created', 'task.deleted',
              'task.status_changed', 'task.assignee_changed', 'task.participants_changed', 'task.linked', 'task.unlinked',
              'project.created', 'project.updated', 'project.deleted', 'project.stage_changed'] as $ev) {
        $bus->on($ev, function (array $p) use ($recorded, $ev) { $recorded[] = [$ev, $p]; });
    }
    $de = new DomainEvents($bus, $activity, $projects, $tasks, $users, $comments);

    $taskLinks = new TaskLinkRepository($pdo);
    $formSubs  = new FormSubmissionRepository($pdo);
    $polls     = new PollRepository($pdo);
    $crmPayments = new CrmPaymentRepository($pdo);
    $services = [
        'projects'         => $projects,
        'members'          => $members,
        'columns'          => $columns,
        'tasks'            => $tasks,
        'task_links'       => $taskLinks,
        'task_participants'=> new TaskParticipantRepository($pdo),
        'comments'         => $comments,
        'attachments'      => new AttachmentRepository($pdo),
        'tags'             => new TagRepository($pdo),
        'form_submissions' => $formSubs,
        'polls'            => $polls,
        'users'            => $users,
        'domain_events'    => $de,
        'crm_payments'     => $crmPayments,
        'entity_lifecycle' => new EntityLifecycle($pdo, $tasks, $projects, $columns, $taskLinks, $formSubs, $polls, $crmPayments),
    ];
    $services['task_promotion'] = new TaskPromotion($pdo, $tasks, $projects, $members, $columns, $comments,
        $services['attachments'], $services['tags'], $services['entity_lifecycle'], $de);
    return compact('file', 'pdo', 'admin', 'bobId', 'pid', 'todo', 'next', 'taskId', 'recorded', 'de', 'services');
}

function _de_api(array $s, string $class): object
{
    $fq = 'App\\Api\\V1\\Handlers\\' . $class;
    return new $fq($s['pdo'], $s['services'], ['user' => $s['admin'], 'token' => ['id' => 1]]);
}

function _de_view(): \App\View\Renderer
{
    return new \App\View\Renderer(APP_ROOT . '/views');
}

function _de_web_comment(array $s): \App\Controller\CommentController
{
    $x = $s['services'];
    return new \App\Controller\CommentController(_de_view(), $s['admin'],
        $x['comments'], $x['members'], $x['tasks'], $x['projects'], $x['users'], $s['de'], $x['attachments']);
}

function _de_web_task(array $s): \App\Controller\TaskController
{
    $x = $s['services'];
    $store = [];
    return new \App\Controller\TaskController(_de_view(), $s['admin'],
        $x['tasks'], $x['projects'], $x['members'], $x['columns'], $x['task_links'], $x['tags'],
        $x['users'], $x['comments'], $x['attachments'], $x['entity_lifecycle'],
        $s['de'], new \App\Http\Csrf($store), $s['pdo'], $x['task_participants']);
}

function _de_web_board(array $s): \App\Controller\TaskBoardController
{
    $x = $s['services'];
    return new \App\Controller\TaskBoardController(_de_view(), $s['admin'],
        $x['tasks'], $x['projects'], $x['members'], $x['entity_lifecycle'], $s['de'], $s['pdo'],
        $x['columns'], $x['task_participants'], $x['tags']);
}

function _de_web_project(array $s): \App\Controller\ProjectController
{
    $x = $s['services'];
    return new \App\Controller\ProjectController(_de_view(), $s['admin'],
        $x['projects'], $x['members'], $x['columns'], $x['tasks'], $x['tags'], $x['users'],
        $x['comments'], $x['attachments'], $x['entity_lifecycle'], $s['de'], $s['pdo'],
        $x['task_participants']);
}

function _de_web_task_link(array $s): \App\Controller\TaskLinkController
{
    $x = $s['services'];
    return new \App\Controller\TaskLinkController(_de_view(), $s['admin'],
        $x['tasks'], $x['projects'], $x['members'], $x['task_links'], $x['task_promotion'], $s['de'], $s['pdo']);
}

function _de_req(string $method, string $path): Request
{
    return new Request($method, $path, [], [], [], [], []);
}

/** @return list<array> payloads recorded for $event */
function _de_fired(array $s, string $event): array
{
    return array_values(array_map(fn($r) => $r[1],
        array_filter($s['recorded']->getArrayCopy(), fn($r) => $r[0] === $event)));
}

function _de_activity(array $s, string $event): array
{
    $st = $s['pdo']->prepare('SELECT * FROM activity_log WHERE event = ? ORDER BY id');
    $st->execute([$event]);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
}

function _de_cleanup(array $s): void
{
    @unlink($s['file']); @unlink($s['file'] . '-wal'); @unlink($s['file'] . '-shm');
}

