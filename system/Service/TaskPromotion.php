<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TagRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskRepository;

/**
 * "Create a project from a task", shared by TaskLinkController (web) and the
 * API v1 tasks handler. Permission checks stay with the callers.
 *
 * Copied into the project: title → name, description, the comment thread with
 * authors, dates, replies and files, the task's own files, tags, people (the
 * assignee and participants become members). The task is not deleted: it moves
 * to the done column of its own project and stays linked through
 * projects.source_task_id.
 *
 * One task makes one project. A repeated call — double click, API retry —
 * returns the project that already exists.
 */
final class TaskPromotion
{
    public const ERR_NOT_FOUND = 'not_found';
    public const ERR_NO_TITLE  = 'no_title';

    /** What happened to the source task. */
    public const TASK_DONE           = 'done';
    public const TASK_NO_DONE_COLUMN = 'no_done_column';
    public const TASK_UNCHANGED      = 'unchanged';

    public function __construct(
        private \PDO $db,
        private TaskRepository $tasks,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private TaskColumnRepository $columns,
        private CommentRepository $comments,
        private AttachmentRepository $attachments,
        private TagRepository $tags,
        private EntityLifecycle $lifecycle,
        private DomainEvents $domainEvents,
    ) {}

    /**
     * @param array<string,mixed> $actor acting user row; becomes the project owner
     * @return array{project_id:int, url:string, created:bool, source_task_state:string}|array{error:string}
     */
    public function promote(array $actor, int $taskId): array
    {
        $moved = null;
        $this->db->beginTransaction();
        try {
            // A no-op write takes the lock before anything is read: a second
            // simultaneous request waits here (row lock on MySQL, write lock
            // on SQLite) and then finds the project the first one committed.
            $this->db->prepare('UPDATE tasks SET updated_at = updated_at WHERE id = ?')->execute([$taskId]);
            $task = $this->tasks->findById($taskId);
            if (!$task) { $this->db->rollBack(); return ['error' => self::ERR_NOT_FOUND]; }

            $existing = $this->projects->findBySourceTask($taskId);
            if ($existing) {
                $this->db->rollBack();
                return self::result((int)$existing['id'], false, self::TASK_UNCHANGED);
            }

            // SQLite never enforced the column length, so old titles may exceed it.
            $name = mb_substr(trim((string)$task['title']), 0, ProjectRepository::NAME_MAX);
            if ($name === '') { $this->db->rollBack(); return ['error' => self::ERR_NO_TITLE]; }

            $projectId = $this->createProject($actor, $task, $name);
            $files = $this->copyContent($taskId, $projectId);
            [$state, $moved] = $this->closeTask($task);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }

        // After the commit, and once per action: copied comments and files
        // are not news to anybody.
        $this->domainEvents->projectPromotedFromTask($actor, $projectId, $name, $task, $files);
        if ($moved) {
            $this->domainEvents->taskStatusChanged($actor, $taskId, (int)$task['project_id'], (string)$task['title'], (int)$moved['id'], (string)$moved['name']);
        }
        return self::result($projectId, true, $state);
    }

    /** Project row, owner, members and default columns. */
    private function createProject(array $actor, array $task, string $name): int
    {
        // Re-sanitise on copy: the source row may predate the sanitiser, or
        // have been written through a path that did not sanitise.
        //
        // Deliberately `clean()`, not `cleanRich()`: project descriptions
        // stay on the narrow allow-list everywhere (see ProjectController /
        // ProjectsHandler), even though task descriptions are `cleanRich()`.
        // Promoting a task whose description contains a heading or table
        // therefore loses that markup here — known and accepted.
        $description = HtmlSanitizer::clean((string)($task['description'] ?? ''));
        $actorId   = (int)$actor['id'];
        $projectId = $this->projects->create($name, $description !== '' ? $description : null, $actorId);
        $this->projects->setSourceTask($projectId, (int)$task['id']);
        $this->columns->seedDefaults($projectId);

        $this->members->add($projectId, $actorId, 'owner');
        foreach ($this->peopleOf($task) as $userId) {
            if ($userId !== $actorId) $this->members->add($projectId, $userId);
        }
        return $projectId;
    }

    /**
     * The task's assignee and participants. Only current approved members of
     * its project: an assignee who has since left it must not get back in
     * through the copy.
     *
     * @return list<int>
     */
    private function peopleOf(array $task): array
    {
        $st = $this->db->prepare(
            "SELECT u.id FROM project_members pm
             INNER JOIN users u ON u.id = pm.user_id
             WHERE pm.project_id = ? AND u.status = 'approved'
               AND (u.id = ? OR u.id IN (SELECT user_id FROM task_participants WHERE task_id = ?))
             ORDER BY u.id ASC"
        );
        $st->execute([(int)$task['project_id'], (int)($task['assignee_id'] ?? 0), (int)$task['id']]);
        return array_map('intval', array_column($st->fetchAll(\PDO::FETCH_ASSOC), 'id'));
    }

    /** Comments with their files, the task's files, tags. @return int number of files */
    private function copyContent(int $taskId, int $projectId): int
    {
        $taskFiles = $this->attachments->listFor('task', $taskId);
        $this->attachments->copyRows($taskFiles, 'project', $projectId);
        $count = count($taskFiles);

        $map = $this->comments->copyThread('task', $taskId, 'project', $projectId);
        foreach ($this->attachments->listForComments(array_keys($map)) as $commentId => $files) {
            $this->attachments->copyRows($files, 'comment', $map[$commentId]);
            $count += count($files);
        }

        // Task tags live in the 'task' scope: find or create the sibling with
        // the same name in the 'project' scope.
        foreach ($this->tags->listForTask($taskId) as $tag) {
            $tagId = $this->tags->create('project', (string)$tag['name'], (string)($tag['color'] ?? '#8B7C68'));
            $this->tags->attachToProject($projectId, $tagId);
        }
        return $count;
    }

    /**
     * Move the source task to the end of the first done column of its board.
     *
     * @return array{0:string, 1:?array<string,mixed>} task state + the column when it really moved
     */
    private function closeTask(array $task): array
    {
        $done = array_values(array_filter(
            $this->columns->listForProject((int)$task['project_id']), fn($c) => (int)$c['is_done'] === 1
        ));
        if (!$done) return [self::TASK_NO_DONE_COLUMN, null];
        if (in_array((int)$task['column_id'], array_map(fn($c) => (int)$c['id'], $done), true)) {
            return [self::TASK_DONE, null];
        }
        $st = $this->db->prepare('SELECT MAX(position) FROM tasks WHERE column_id = ?');
        $st->execute([(int)$done[0]['id']]);
        $last = $st->fetchColumn();
        $position = TaskRepository::computePosition($last === null ? null : (float)$last, null);
        return [self::TASK_DONE, $this->lifecycle->moveTask($task, (int)$done[0]['id'], $position)];
    }

    /** @return array{project_id:int, url:string, created:bool, source_task_state:string} */
    private static function result(int $projectId, bool $created, string $taskState): array
    {
        return [
            'project_id'        => $projectId,
            'url'               => '/projects/' . $projectId . '?tab=overview',
            'created'           => $created,
            'source_task_state' => $taskState,
        ];
    }
}
