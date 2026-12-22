<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\CommentRepository;
use App\Repository\KnowledgePageRepository;
use App\Service\Markdown;
use App\View\Renderer;

/**
 * Comments under a wiki page (JSON):
 *
 *   GET  /knowledge/{slug}/comments          — earlier comments (any approved user)
 *   POST /knowledge/{slug}/comments          — add (any approved user)
 *   POST /knowledge/{slug}/comments/{cid}/delete — delete (author or admin)
 */
final class KnowledgeCommentController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private KnowledgePageRepository $pages,
        private CommentRepository $comments,
    ) {
        parent::__construct($view, $user);
    }

    public function commentList(Request $req, array $params): void
    {
        $page = $this->pages->findBySlug((string)($params['slug'] ?? ''));
        if (!$page) { Response::json(['error' => 'Not found'], 404); return; }

        $thread = $this->comments->page(
            'knowledge_page', (int)$page['id'], false, CommentRepository::cursor($req->query), (int)($req->query['until'] ?? 0) ?: null
        );
        Response::json([
            'ok'      => true,
            'html'    => $this->view->render('partials/knowledge-comment-items', ['comments' => $thread['comments'], 'user' => $this->user]),
            'earlier' => $thread['earlier'],
            'label'   => t('comments.earlier', ['n' => $thread['earlier']]),
        ]);
    }

    public function commentCreate(Request $req, array $params): void
    {
        $data     = $req->jsonBody([]);
        $slug     = (string)($params['slug'] ?? '');
        $body     = trim((string)($data['body'] ?? ''));
        $parentId = isset($data['parent_id']) && $data['parent_id'] ? (int)$data['parent_id'] : null;

        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::json(['error' => 'Not found'], 404); return; }
        if ($body === '') { Response::json(['error' => 'Empty body'], 422); return; }

        // Reply parent must belong to the same page; collapse to root.
        if ($parentId !== null) {
            $parent = $this->comments->findById($parentId);
            if (!$parent
                || (string)$parent['entity_type'] !== 'knowledge_page'
                || (int)$parent['entity_id'] !== (int)$page['id']
            ) {
                $parentId = null;
            } elseif (!empty($parent['parent_id'])) {
                $parentId = (int)$parent['parent_id'];
            }
        }

        $id = $this->comments->create('knowledge_page', (int)$page['id'], (int)$this->user['id'], $body, $parentId);
        Response::json([
            'ok'      => true,
            'comment' => [
                'id'            => $id,
                'body_html'     => Markdown::render($body),
                'author_name'   => $this->user['name'],
                'author_avatar' => $this->user['avatar'] ?? null,
                'user_id'       => (int)$this->user['id'],
                'parent_id'     => $parentId,
                'created_at'    => iso_now_utc(),
                'can_delete'    => true,
            ],
        ]);
    }

    public function commentDelete(Request $req, array $params): void
    {
        $cid = (int)($params['cid'] ?? 0);
        $c   = $this->comments->findById($cid);
        if (!$c || (string)$c['entity_type'] !== 'knowledge_page') {
            Response::json(['error' => 'Not found'], 404); return;
        }
        $isAuthor = (int)$c['user_id'] === (int)$this->user['id'];
        $isAdmin  = ($this->user['role'] ?? '') === 'admin';
        if (!$isAuthor && !$isAdmin) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }
        $this->comments->delete($cid);
        Response::json(['ok' => true]);
    }
}
