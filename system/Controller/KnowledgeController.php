<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\AuthGuard;
use App\Http\Csrf;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CommentRepository;
use App\Repository\KnowledgeCategoryRepository;
use App\Repository\KnowledgePageRepository;
use App\Repository\KnowledgePageVersionRepository;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use App\Service\EventBus;
use App\Service\KnowledgeWriter;
use App\Service\Markdown;
use App\Service\RolePolicy;
use App\View\Pager;
use App\View\Renderer;

/**
 * Knowledge-base controller. Endpoints:
 *
 *   GET  /knowledge                          — list + filters
 *   GET  /knowledge/new                      — editor (new)
 *   POST /knowledge                          — create
 *   GET  /knowledge/{slug}                   — show
 *   GET  /knowledge/{slug}/edit              — editor (existing)
 *   POST /knowledge/{slug}                   — update
 *   POST /knowledge/{slug}/delete            — delete (admin only)
 *   POST /knowledge/{slug}/snapshot          — append a version snapshot
 *   GET  /knowledge/{slug}/versions          — version journal
 *   GET  /knowledge/{slug}/versions/{vid}    — single version
 *   POST /knowledge/preview                  — render markdown → HTML (JSON)
 *
 * Comments live in KnowledgeCommentController, categories admin
 * (/admin/knowledge/categories) in KnowledgeCategoryController.
 *
 * Permissions:
 *   Read              — any approved user
 *   Create/edit/snapshot — admin + manager
 *   Delete page        — admin only
 */
final class KnowledgeController extends BaseController
{
    use Concerns\FlashesToSession;

    public function __construct(
        Renderer $view,
        ?array $user,
        private KnowledgePageRepository $pages,
        private KnowledgeCategoryRepository $categories,
        private KnowledgePageVersionRepository $versions,
        private TagRepository $tags,
        private CommentRepository $comments,
        private UserRepository $users,
        private KnowledgeWriter $writer,
        private EventBus $events,
        private Csrf $csrf,
        private object $session,
    ) {
        parent::__construct($view, $user);
    }

    /** Editor / snapshot permission — admin or manager. */
    private function requireEditor(): void
    {
        if (!RolePolicy::canEditWiki($this->user ?? [])) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            echo '<h1>403 Forbidden</h1>';
            exit;
        }
    }

    // ─── List / filters ──────────────────────────────────────────────

    public function index(Request $req, array $params = []): void
    {
        $categorySlug = trim((string)($req->query['category'] ?? ''));
        $tagId        = (int)($req->query['tag'] ?? 0) ?: null;
        $q            = trim((string)($req->query['q'] ?? ''));
        $page         = max(1, (int)($req->query['page'] ?? 1));
        $perPage      = 30;

        $categoryId = null;
        if ($categorySlug !== '') {
            $cat = $this->categories->findBySlug($categorySlug);
            if ($cat) $categoryId = (int)$cat['id'];
        }

        $result = $this->pages->listFiltered($categoryId, $tagId, $q, $page, $perPage);

        $csrfToken = $this->csrfToken();
        $allCats   = $this->categories->listAll();
        $allTags   = $this->tags->listForScope('knowledge_page');
        $counts    = $this->pages->categoryCounts();

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => t('knowledge.title'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => t('knowledge.title'),
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/index', [
                'user'         => $this->user,
                'rows'         => $result['rows'],
                'total'        => $result['total'],
                'page'         => $page,
                'perPage'      => $perPage,
                'categories'   => $allCats,
                'counts'       => $counts,
                'tags'         => $allTags,
                'categorySlug' => $categorySlug,
                'tagId'        => $tagId,
                'q'            => $q,
                'canEdit'      => RolePolicy::canEditWiki($this->user ?? []),
                'csrfToken'    => $csrfToken,
                'success'      => $this->consumeFlash('flash_success'),
                'error'        => $this->consumeFlash('flash_error'),
            ]),
        ]));
    }

    // ─── Show ────────────────────────────────────────────────────────

    public function show(Request $req, array $params): void
    {
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }

        $csrfToken    = $this->csrfToken();
        $bodyHtml     = Markdown::renderRich((string)($page['body_md'] ?? ''));
        $pageTags     = $this->tags->listForKnowledgePage((int)$page['id']);
        $thread       = $this->comments->page('knowledge_page', (int)$page['id'], false);
        $versionsCount = $this->versions->countForPage((int)$page['id']);

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => $page['title'],
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $page['title'],
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/show', [
                'user'          => $this->user,
                'page'          => $page,
                'bodyHtml'      => $bodyHtml,
                'tags'          => $pageTags,
                'comments'      => $thread['comments'],
                'commentsEarlier' => $thread['earlier'],
                'commentsTotal' => $this->comments->countFor('knowledge_page', (int)$page['id']),
                'versionsCount' => $versionsCount,
                'canEdit'       => RolePolicy::canEditWiki($this->user ?? []),
                'csrfToken'     => $csrfToken,
                'success'       => $this->consumeFlash('flash_success'),
                'error'         => $this->consumeFlash('flash_error'),
            ]),
        ]));
    }

    // ─── Editor ──────────────────────────────────────────────────────

    public function newForm(Request $req, array $params = []): void
    {
        $this->requireEditor();
        $this->renderEditor(null);
    }

    public function editForm(Request $req, array $params): void
    {
        $this->requireEditor();
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }
        $this->renderEditor($page);
    }

    /**
     * $draft — the user's unsaved input after a failed save, shown instead of
     * the stored page, which is then rendered next to it as the current version.
     *
     * @param array{title:string,body_md:string,category_id:?int,tag_ids:list<int>}|null $draft
     */
    private function renderEditor(?array $page, ?array $draft = null): void
    {
        $csrfToken  = $this->csrfToken();
        $cats       = $this->categories->listAll();
        $allTags    = $this->tags->listForScope('knowledge_page');
        $pageTags   = $page ? $this->tags->listForKnowledgePage((int)$page['id']) : [];
        $pageTagIds = $draft['tag_ids'] ?? array_map(fn($t) => (int)$t['id'], $pageTags);

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user,
            'crumb' => $page ? $page['title'] : t('knowledge.new'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $page ? $page['title'] : t('knowledge.new'),
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/edit', [
                'user'       => $this->user,
                'page'       => $draft ? array_replace($page, $draft) : $page,
                'conflict'   => $draft ? $page : null,
                'categories' => $cats,
                'allTags'    => $allTags,
                'pageTagIds' => $pageTagIds,
                'csrfToken'  => $csrfToken,
                'error'      => $this->consumeFlash('flash_error'),
            ]),
        ]), $draft ? 409 : 200);
    }

    public function create(Request $req, array $params = []): void
    {
        $this->requireEditor();
        $title  = trim((string)($req->post['title']      ?? ''));
        $bodyMd = (string)($req->post['body_md']         ?? '');
        $catId  = (int)($req->post['category_id']        ?? 0) ?: null;
        $tagIds = array_map('intval', (array)($req->post['tag_ids'] ?? []));
        if ($title === '') {
            $this->flash('flash_error', t('knowledge.error.title_required'));
            Response::redirect('/knowledge/new'); return;
        }
        $page = $this->writer->create($this->user, $title, $bodyMd, $catId, $tagIds);
        $this->flash('flash_success', t('knowledge.flash.created'));
        Response::redirect('/knowledge/' . rawurlencode((string)$page['slug']));
    }

    public function update(Request $req, array $params): void
    {
        $this->requireEditor();
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }

        $title  = trim((string)($req->post['title']  ?? ''));
        $bodyMd = (string)($req->post['body_md']     ?? '');
        $catId  = (int)($req->post['category_id']    ?? 0) ?: null;
        $tagIds = array_map('intval', (array)($req->post['tag_ids'] ?? []));
        if ($title === '') {
            $this->flash('flash_error', t('knowledge.error.title_required'));
            Response::redirect('/knowledge/' . rawurlencode($slug) . '/edit'); return;
        }
        // `base_version` is the page's updated_at when the editor was opened.
        if (!$this->writer->update($page, (string)($req->post['base_version'] ?? ''), $title, $bodyMd, $catId, $tagIds)) {
            $current = $this->pages->findBySlug($slug);
            if (!$current) { Response::notFound(); return; }
            $this->renderEditor($current, [
                'title' => $title, 'body_md' => $bodyMd, 'category_id' => $catId, 'tag_ids' => $tagIds,
            ]);
            return;
        }

        $this->flash('flash_success', t('knowledge.flash.updated'));
        Response::redirect('/knowledge/' . rawurlencode($slug));
    }

    public function delete(Request $req, array $params): void
    {
        AuthGuard::requireAdmin($this->user);
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }
        $this->pages->delete((int)$page['id']);
        $this->flash('flash_success', t('knowledge.flash.deleted'));
        Response::redirect('/knowledge');
    }

    // ─── Snapshots ───────────────────────────────────────────────────

    public function snapshot(Request $req, array $params): void
    {
        $this->requireEditor();
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }
        $note = trim((string)($req->post['note'] ?? ''));
        if ($note === '') $note = null;
        $this->versions->append(
            (int)$page['id'],
            (string)$page['title'],
            (string)($page['body_md'] ?? ''),
            $note,
            (int)$this->user['id']
        );
        $this->flash('flash_success', t('knowledge.flash.snapshot_saved'));
        Response::redirect('/knowledge/' . rawurlencode($slug) . '/versions');
    }

    public function versionsList(Request $req, array $params): void
    {
        $slug = (string)($params['slug'] ?? '');
        $page = $this->pages->findBySlug($slug);
        if (!$page) { Response::notFound(); return; }
        $csrfToken = $this->csrfToken();
        $pager = Pager::of(
            $this->versions->countForPage((int)$page['id']), 20,
            '/knowledge/' . rawurlencode($slug) . '/versions', $req->query
        );
        $list = $this->versions->listForPage((int)$page['id'], 20, $pager['offset']);

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => $page['title'] . ' · ' . t('knowledge.versions'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $page['title'] . ' — ' . t('knowledge.versions'),
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/versions', [
                'page'      => $page,
                'versions'  => $list,
                'csrfToken' => $csrfToken,
                'canEdit'   => RolePolicy::canEditWiki($this->user ?? []),
                'pageNo'    => $pager['page'],
                'pages'     => $pager['pages'],
                'hrefBuilder' => $pager['hrefBuilder'],
            ]),
        ]));
    }

    public function versionShow(Request $req, array $params): void
    {
        $slug = (string)($params['slug'] ?? '');
        $vid  = (int)($params['vid'] ?? 0);
        $page = $this->pages->findBySlug($slug);
        $version = $vid > 0 ? $this->versions->findById($vid) : null;
        if (!$page || !$version || (int)$version['page_id'] !== (int)$page['id']) {
            Response::notFound(); return;
        }
        $csrfToken = $this->csrfToken();
        $bodyHtml  = Markdown::renderRich((string)($version['body_md'] ?? ''));

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => $page['title'] . ' · #' . $version['id'],
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => $page['title'] . ' — #' . $version['id'],
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/version-show', [
                'page'     => $page,
                'version'  => $version,
                'bodyHtml' => $bodyHtml,
            ]),
        ]));
    }

    // ─── Editor preview endpoint ─────────────────────────────────────

    public function preview(Request $req, array $params = []): void
    {
        $data = $req->jsonBody([]);
        $md   = (string)($data['body_md'] ?? '');
        Response::json([
            'ok'        => true,
            'body_html' => Markdown::renderRich($md),
        ]);
    }
}
