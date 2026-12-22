<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\AuthGuard;
use App\Http\Request;
use App\Http\Response;
use App\Repository\KnowledgeCategoryRepository;
use App\View\Renderer;

/**
 * Wiki categories admin (admin only):
 *
 *   GET  /admin/knowledge/categories         — list
 *   POST /admin/knowledge/categories         — create
 *   POST /admin/knowledge/categories/{id}    — rename
 *   POST /admin/knowledge/categories/{id}/delete — delete
 */
final class KnowledgeCategoryController extends BaseController
{
    use Concerns\FlashesToSession;

    public function __construct(
        Renderer $view,
        ?array $user,
        private KnowledgeCategoryRepository $categories,
        private object $session,
    ) {
        parent::__construct($view, $user);
    }

    public function categoriesIndex(Request $req, array $params = []): void
    {
        AuthGuard::requireAdmin($this->user);
        $csrfToken = $this->csrfToken();
        $cats = $this->categories->listAll();

        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'knowledge', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user, 'crumb' => t('knowledge.categories.title'),
        ]);
        Response::html($this->view->render('layouts/main', [
            'title'     => t('knowledge.categories.title'),
            'csrfToken' => $csrfToken,
            'sidebar'   => $sidebar,
            'topbar'    => $topbar,
            'content'   => $this->view->render('knowledge/categories', [
                'categories' => $cats,
                'csrfToken'  => $csrfToken,
                'success'    => $this->consumeFlash('flash_success'),
                'error'      => $this->consumeFlash('flash_error'),
            ]),
        ]));
    }

    public function categoryCreate(Request $req, array $params = []): void
    {
        AuthGuard::requireAdmin($this->user);
        $name = trim((string)($req->post['name'] ?? ''));
        if ($name === '') {
            $this->flash('flash_error', t('knowledge.error.category_name_required'));
        } else {
            try {
                $this->categories->create($name);
                $this->flash('flash_success', t('knowledge.flash.category_created'));
            } catch (\InvalidArgumentException $e) {
                $this->flash('flash_error', $e->getMessage());
            }
        }
        Response::redirect('/admin/knowledge/categories');
    }

    public function categoryRename(Request $req, array $params): void
    {
        AuthGuard::requireAdmin($this->user);
        $id = (int)($params['id'] ?? 0);
        $name = trim((string)($req->post['name'] ?? ''));
        try {
            $this->categories->rename($id, $name);
            $this->flash('flash_success', t('knowledge.flash.category_renamed'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('flash_error', $e->getMessage());
        }
        Response::redirect('/admin/knowledge/categories');
    }

    public function categoryDelete(Request $req, array $params): void
    {
        AuthGuard::requireAdmin($this->user);
        $id = (int)($params['id'] ?? 0);
        $this->categories->delete($id);
        $this->flash('flash_success', t('knowledge.flash.category_deleted'));
        Response::redirect('/admin/knowledge/categories');
    }
}
