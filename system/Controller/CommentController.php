<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\DomainEvents;
use App\Service\Markdown;
use App\Service\RolePolicy;
use App\View\Renderer;

final class CommentController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private CommentRepository $comments,
        private ProjectMemberRepository $members,
        private TaskRepository $tasks,
        private ProjectRepository $projects,
        private UserRepository $users,
        private DomainEvents $domainEvents,
        private AttachmentRepository $attachments,
    ) {
        parent::__construct($view, $user);
    }

    /** Assert the current user is a member (or admin) of the project/task entity; null = already answered. */
    private function assertMembership(string $entityType, int $entityId): ?array
    {
        if ($entityType === 'project') {
            $project = $this->projects->findById($entityId);
            if (!$project) {
                Response::json(['error' => 'Project not found'], 404);
                return null;
            }
            if ($this->user['role'] !== 'admin'
                && !$this->members->isMember($entityId, (int)$this->user['id'])
            ) {
                Response::json(['error' => 'Forbidden'], 403);
                return null;
            }
            return $project;
        }

        if ($entityType === 'task') {
            $task = $this->tasks->findById($entityId);
            if (!$task) {
                Response::json(['error' => 'Task not found'], 404);
                return null;
            }
            if ($this->user['role'] !== 'admin'
                && !$this->members->isMember((int)$task['project_id'], (int)$this->user['id'])
            ) {
                Response::json(['error' => 'Forbidden'], 403);
                return null;
            }
            return $task;
        }

        Response::json(['error' => 'Invalid entity_type'], 422);
        return null;
    }

    /** GET /api/comments?entity_type&entity_id — the portion above what the page shows. */
    public function index(Request $req, array $params = []): void
    {
        $entityType = (string)($req->query['entity_type'] ?? '');
        $entityId   = (int)($req->query['entity_id'] ?? 0);
        if ($this->assertMembership($entityType, $entityId) === null) return;

        $thread = $this->comments->page(
            $entityType, $entityId, true, CommentRepository::cursor($req->query), (int)($req->query['until'] ?? 0) ?: null
        );
        Response::json([
            'ok'      => true,
            // Whoever passed the gate above may reply, as on the page itself.
            'html'    => $this->view->render('partials/comment-items', [
                'comments'           => $thread['comments'],
                'commentAttachments' => $this->attachments->listForComments(array_column($thread['comments'], 'id')),
                'canPost'            => true,
                'currentUserId'      => (int)$this->user['id'],
                'isAdmin'            => $this->user['role'] === 'admin',
            ]),
            'earlier' => $thread['earlier'],
            'label'   => t('comments.earlier', ['n' => $thread['earlier']]),
        ]);
    }

    public function create(Request $req, array $params = []): void
    {
        $data       = $req->jsonBody([]);
        $entityType = $data['entity_type'] ?? '';
        $entityId   = (int)($data['entity_id'] ?? 0);
        $body       = trim($data['body'] ?? '');
        $parentId   = isset($data['parent_id']) && $data['parent_id'] ? (int)$data['parent_id'] : null;

        if ($body === '' || !in_array($entityType, ['project', 'task'], true) || !$entityId) {
            Response::json(['error' => 'Invalid input'], 422);
            return;
        }

        $entity = $this->assertMembership($entityType, $entityId);
        if ($entity === null) return;

        // Validate parent_id: must belong to the same entity. Normalize to the top-level
        // root so threads stay one level deep (no replies-to-replies trees).
        $replyToAuthor = null;
        if ($parentId !== null) {
            $parent = $this->comments->findById($parentId);
            if (!$parent
                || (string)$parent['entity_type'] !== $entityType
                || (int)$parent['entity_id']   !== $entityId
            ) {
                Response::json(['error' => 'Invalid parent comment'], 422); return;
            }
            $parentId = (int)($parent['parent_id'] ?: $parent['id']);
            // Resolve the root's author for the notification message
            $rootAuthor = $this->users->findById((int)$parent['user_id']);
            $replyToAuthor = $rootAuthor['name'] ?? null;
        }

        $id = $this->comments->create($entityType, $entityId, (int)$this->user['id'], $body, $parentId);

        $this->domainEvents->commentCreated($this->user, $entityType, $entityId, $entity, $id, $body, $replyToAuthor);

        Response::json([
            'ok'      => true,
            'comment' => [
                'id'            => $id,
                'body_html'     => \App\Service\LinkPreview::enhance(Markdown::render($body)),
                'author_name'   => $this->user['name'],
                'author_avatar' => $this->user['avatar'] ?? null,
                'user_id'       => (int)$this->user['id'],
                'parent_id'     => $parentId,
                'created_at'    => (new \DateTimeImmutable())->format('Y-m-d\TH:i:sP'),
                'can_delete'    => true,
            ],
        ]);
    }

    public function delete(Request $req, array $params): void
    {
        $id = (int)$params['id'];
        $c  = $this->comments->findById($id);
        if (!$c) {
            Response::json(['error' => 'Not found'], 404);
            return;
        }

        if (!RolePolicy::canDeleteComment($this->user, $c)) {
            Response::json(['error' => 'Forbidden'], 403);
            return;
        }

        $this->comments->delete($id);

        $this->domainEvents->commentDeleted($this->user, $c);
        Response::json(['ok' => true]);
    }
}
