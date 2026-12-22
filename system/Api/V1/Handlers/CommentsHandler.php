<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Repository\CommentCursorQuery;
use App\Service\RolePolicy;
use App\Http\Request;

final class CommentsHandler extends BaseHandler
{
    /** GET /api/v1/tasks/{id}/comments */
    public function indexForTask(Request $req, array $params = []): array
    {
        $taskId = (int)($params['id'] ?? 0);
        $task = $this->svc('tasks')->findById($taskId);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();

        return $this->paginatedList('task', $taskId, $req);
    }

    /** GET /api/v1/projects/{id}/comments */
    public function indexForProject(Request $req, array $params = []): array
    {
        $projectId = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($projectId);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();

        return $this->paginatedList('project', $projectId, $req);
    }

    /** GET /api/v1/wiki/{page}/comments — id or slug; any approved user, as on the web. */
    public function indexForWiki(Request $req, array $params = []): array
    {
        $ref  = (string)($params['page'] ?? '');
        $page = ctype_digit($ref)
            ? $this->svc('knowledge_pages')->findById((int)$ref)
            : $this->svc('knowledge_pages')->findBySlug($ref);
        if (!$page) return $this->notFound();

        return $this->paginatedList('knowledge_page', (int)$page['id'], $req);
    }

    /** POST /api/v1/comments */
    public function create(Request $req, array $params = []): array
    {
        $body       = $this->readBody($req);
        $entity     = (string)($body['entity'] ?? '');
        $entityId   = (int)($body['entity_id'] ?? 0);
        $text       = trim((string)($body['body'] ?? ''));
        $parentId   = isset($body['parent_id']) && $body['parent_id'] ? (int)$body['parent_id'] : null;

        if (!in_array($entity, ['task', 'project', 'knowledge_page'], true)) {
            return ApiResponse::error(422, 'validation_failed', 'entity must be "task", "project" or "knowledge_page"', ['entity' => 'invalid']);
        }
        if ($entityId <= 0) {
            return ApiResponse::error(422, 'validation_failed', 'entity_id is required', ['entity_id' => 'required']);
        }
        if ($text === '') {
            return ApiResponse::error(422, 'validation_failed', 'body is required', ['body' => 'required']);
        }

        // Resolve the target: a wiki page is open to everyone, the rest follow the project.
        $project = null;
        if ($entity === 'knowledge_page') {
            if (!$this->svc('knowledge_pages')->findById($entityId)) return $this->notFound();
        } elseif ($entity === 'task') {
            $task = $this->svc('tasks')->findById($entityId);
            if (!$task) return $this->notFound();
            $project = $this->svc('projects')->findById((int)$task['project_id']);
        } else {
            $project = $this->svc('projects')->findById($entityId);
        }
        $target = null;
        if ($entity !== 'knowledge_page') {
            if (!$project || !$this->canSeeProject($project)) return $this->notFound();
            $target = $entity === 'task' ? $task : $project;
        }

        // Validate parent_id: must belong to the same entity. Normalize to top-level root.
        $replyToAuthor = null;
        if ($parentId !== null) {
            $parent = $this->svc('comments')->findById($parentId);
            if (!$parent
                || (string)$parent['entity_type'] !== $entity
                || (int)$parent['entity_id']      !== $entityId
            ) {
                return ApiResponse::error(422, 'validation_failed', 'invalid parent_id', ['parent_id' => 'invalid']);
            }
            $parentId = (int)($parent['parent_id'] ?: $parent['id']);
            // Same reply-to label the web path puts in the notification.
            $rootAuthor = $this->svc('users')->findById((int)$parent['user_id']);
            $replyToAuthor = $rootAuthor['name'] ?? null;
        }

        $id = $this->svc('comments')->create($entity, $entityId, $this->userId(), $text, $parentId);
        // The web fires no event for a wiki comment.
        if ($target !== null) {
            $this->domainEvents()->commentCreated($this->user(), $entity, $entityId, $target, $id, $text, $replyToAuthor);
        }
        $created = $this->svc('comments')->findById($id);
        return ApiResponse::created($this->serialize($created));
    }

    /** DELETE /api/v1/comments/{id} */
    public function destroy(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $comment = $this->svc('comments')->findById($id);
        if (!$comment) return $this->notFound();

        // Visibility: caller must still be able to see the parent project.
        $entityType = (string)$comment['entity_type'];
        $entityId   = (int)$comment['entity_id'];
        // Wiki page: author or admin, no project behind it and no event.
        if ($entityType === 'knowledge_page') {
            if (!RolePolicy::canDeleteComment($this->user(), $comment)) return $this->forbidden();
            $this->svc('comments')->delete($id);
            return ApiResponse::noContent();
        }
        if ($entityType === 'task') {
            $task = $this->svc('tasks')->findById($entityId);
            $project = $task ? $this->svc('projects')->findById((int)$task['project_id']) : null;
        } else {
            $project = $this->svc('projects')->findById($entityId);
        }
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();

        if (!RolePolicy::canDeleteComment($this->user(), $comment)) {
            return $this->forbidden();
        }

        $this->svc('comments')->delete($id);
        $this->domainEvents()->commentDeleted($this->user(), $comment);
        return ApiResponse::noContent();
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    private function paginatedList(string $entity, int $entityId, Request $req): array
    {
        $limit  = min(100, max(1, (int)($req->query['limit'] ?? 50)));
        $after  = isset($req->query['after']) ? (int)$req->query['after'] : 0;

        $slice = (new CommentCursorQuery($this->pdo))->after($entity, $entityId, $after, $limit + 1);
        $next  = null;
        if (count($slice) > $limit) {
            $slice = array_slice($slice, 0, $limit);
            $next  = (int)end($slice)['id'];
        }
        // Files attached to these comments (entity_type='comment'), one query
        // for the page. Visibility is the parent task's/project's, already
        // checked by the caller — the same rule the web task/project pages use.
        $files = $this->svc('attachments')->listForComments(array_column($slice, 'id'));
        $items = array_map(fn($c) => $this->serialize($c, $files[(int)$c['id']] ?? []), $slice);
        return ApiResponse::paginated($items, $next);
    }

    /**
     * Body returned as raw Markdown — clients render. `attachments` lists the
     * files attached to this comment, in AttachmentsHandler::serialize shape.
     *
     * @param list<array<string,mixed>> $attachments raw attachment rows
     */
    private function serialize(array $c, array $attachments = []): array
    {
        return [
            'id'          => (int)$c['id'],
            'entity_type' => (string)$c['entity_type'],
            'entity_id'   => (int)$c['entity_id'],
            'user_id'     => (int)$c['user_id'],
            'body'        => (string)$c['body'],
            'parent_id'   => $c['parent_id'] !== null ? (int)$c['parent_id'] : null,
            'created_at'  => $c['created_at'] ?? null,
            'author_name' => $c['author_name'] ?? null,
            'attachments' => array_map([AttachmentsHandler::class, 'serialize'], $attachments),
        ];
    }
}
