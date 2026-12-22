<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers\Tasks;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
use App\Http\Request;

/**
 * Shared helpers: description sanitising, membership check, list/detail serialisers.
 * Mixed into TasksHandler (routes and activity event names stay under
 * "Tasks"); uses its AGENT_STATES constant and svc()/user() helpers.
 */
trait TaskSerialization
{
    /**
     * Run task descriptions through the same HTML allow-list the web
     * controller uses (TaskController::update). The value is rendered as raw
     * HTML on the task page and seeded into the WYSIWYG editor there, so an
     * unsanitised API write is stored XSS that fires for *anyone who merely
     * opens the task* — an admin included — with no edit action required.
     * `canEditTask` includes the assignee, so any project member handed a task
     * could plant it.
     *
     * Uses `cleanRich()`, not `clean()`: task descriptions predate API-side
     * sanitisation entirely, so existing rows may already carry headings,
     * tables or images written through the (previously unsanitised) API.
     * The narrow `clean()` allow-list would silently drop that structure on
     * the next read, and the next `PATCH` would make the loss permanent.
     * The external automated worker this API exists for is exactly the
     * client likely to write structured summaries with headings and
     * tables. Every render path for task descriptions (views/tasks/show.php,
     * TaskController::update()'s description_html, TaskController::update()'s
     * own write path) uses `cleanRich()` too, so nothing here is stripped on
     * write only to vanish on view, or vice versa.
     *
     * `null` stays `null` (absent field) and `''` is normalised to `null` by
     * the callers before we ever see it, so this only scrubs — the presence
     * semantics documented for POST /projects/{id}/tasks and
     * PATCH /tasks/{id} are unchanged.
     */
    private static function sanitizeDescription(?string $html): ?string
    {
        return $html === null ? null : \App\Service\HtmlSanitizer::cleanRich($html);
    }

    private function isMemberOrAdmin(int $projectId): bool
    {
        if (RolePolicy::isAdmin($this->user())) return true;
        return $this->svc('members')->isMember($projectId, $this->userId());
    }

    private function participantsService(): \App\Service\TaskParticipants
    {
        return new \App\Service\TaskParticipants(
            $this->svc('members'), $this->svc('task_participants'), $this->domainEvents()
        );
    }

    /** 422 for a failed TaskParticipants::parse() result. */
    private function participantsError(array $parsed): array
    {
        if ($parsed['error'] === \App\Service\TaskParticipants::ERR_NOT_MEMBERS) {
            return ApiResponse::error(422, 'validation_failed', 'participants must be members of the project',
                ['participants' => 'invalid', 'invalid_user_ids' => $parsed['invalid']]);
        }
        return ApiResponse::error(422, 'validation_failed', 'participants must be an array of user ids',
            ['participants' => 'invalid']);
    }

    /**
     * Participants for a page of tasks in one query: task id => list of
     * {user_id, name}. No avatars/emails; the assignee is left out (it has its
     * own field). Tasks without participants are absent from the map.
     *
     * @param list<array> $tasks task rows (need id + assignee_id)
     * @return array<int, list<array{user_id:int, name:string}>>
     */
    private function participantsMap(array $tasks): array
    {
        $byTask = $this->svc('task_participants')->listForTasks(array_map(fn($t) => (int)$t['id'], $tasks));
        $out = [];
        foreach ($tasks as $t) {
            $tid = (int)$t['id'];
            $assignee = (int)($t['assignee_id'] ?? 0);
            $rows = [];
            foreach ($byTask[$tid] ?? [] as $p) {
                if ((int)$p['user_id'] === $assignee) continue;
                $rows[] = ['user_id' => (int)$p['user_id'], 'name' => (string)$p['name']];
            }
            if ($rows) $out[$tid] = $rows;
        }
        return $out;
    }

    /**
     * Lighter shape for list endpoints — drop counts/tags/links for payload size.
     *
     * @param array<int, list<array>> $participants from participantsMap()
     */
    private function serializeListItem(array $t, array $participants = []): array
    {
        return [
            'id'          => (int)$t['id'],
            'project_id'  => (int)$t['project_id'],
            'column_id'   => (int)$t['column_id'],
            'title'       => $t['title'],
            'position'    => (float)$t['position'],
            'priority'    => $t['priority'] ?? 'none',
            'assignee_id' => $t['assignee_id'] !== null ? (int)$t['assignee_id'] : null,
            'due_date'    => $t['due_date'] ?? null,
            'sub_status'  => $t['sub_status'] ?? null,
            'agent_state' => $t['agent_state'] ?? null,
            'participants' => $participants[(int)$t['id']] ?? [],
            // ISO-normalise so list shape matches ProjectsHandler / the
            // detail shape and clients don't have to handle raw DB strings
            // (which differ between SQLite text and MySQL DATETIME).
            'created_at'  => $this->isoTime($t['created_at'] ?? null),
            'updated_at'  => $this->isoTime($t['updated_at'] ?? null),
        ];
    }

    /** Rich shape for single-task GET / write responses. */
    private function serializeOne(array $t): array
    {
        $id = (int)$t['id'];
        $base = $this->serializeListItem($t, $this->participantsMap([$t]));
        $base['description'] = $t['description'] ?? null;
        $base['created_by']  = isset($t['created_by']) ? (int)$t['created_by'] : null;

        // Counts via direct PDO — cheap and avoids leaning on optional repo methods.
        $base['comments_count']    = $this->countFor('comments', 'task', $id);
        $base['attachments_count'] = $this->countFor('attachments', 'task', $id);

        // Tags.
        $tags = $this->svc('tags')->listForTask($id);
        $base['tags'] = array_map(fn($g) => [
            'id'    => (int)$g['id'],
            'name'  => (string)$g['name'],
            'color' => $g['color'] ?? null,
        ], $tags);

        // Linked task ids (other-side only).
        $base['links'] = array_values(array_map('intval', $this->svc('task_links')->linkedIds($id)));

        // The project created from this task, if any (promote-to-project).
        $promoted = $this->svc('projects')->findBySourceTask($id);
        $base['promoted_project_id'] = $promoted ? (int)$promoted['id'] : null;

        // Tasks auto-created from a public form submission carry text written
        // by anonymous internet users. The agent bridge refuses to act on them
        // until a human re-assigns the task (see the agent-bridge spec §10).
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM form_submissions WHERE converted_task_id = ?');
        $stmt->execute([$id]);
        $base['from_form'] = (int)$stmt->fetchColumn() > 0;

        return $base;
    }

    private function countFor(string $table, string $entityType, int $entityId): int
    {
        // SQL identifier interpolation is gated by a static allowlist so a
        // misuse of this helper (or a future refactor that takes the table
        // name from input) cannot turn into a SQL-injection sink. The two
        // permitted tables match the schema for `entity_type` + `entity_id`
        // polymorphic associations.
        static $allowed = ['comments' => true, 'attachments' => true];
        if (!isset($allowed[$table])) {
            throw new \LogicException("countFor: table not in allowlist: $table");
        }
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM $table WHERE entity_type = ? AND entity_id = ?"
        );
        $stmt->execute([$entityType, $entityId]);
        return (int)$stmt->fetchColumn();
    }
}
