<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Csrf;
use App\Http\Request;
use App\Http\Response;
use App\Http\AuthGuard;
use App\Repository\TagRepository;
use App\View\Renderer;

final class TagAdminController extends BaseController {
    public function __construct(
        Renderer $view,
        ?array $user,
        private TagRepository $tags,
        private Csrf $csrf,
    ) {
        parent::__construct($view, $user);
        AuthGuard::requireAdmin($this->user);
    }

    /** Legacy URL: the tag UI now lives in Settings → Tags tab. */
    public function redirectToSettings(Request $req, array $params = []): void {
        Response::redirect(self::settingsTagsUrl($req->query), 301);
    }

    public static function settingsTagsUrl(array $query): string {
        $qs = ['tab' => 'tags'];
        if (!empty($query['q'])) $qs['q'] = (string)$query['q'];
        if (!empty($query['page'])) $qs['page'] = (string)(int)$query['page'];
        return '/admin/settings?' . http_build_query($qs);
    }

    public function update(Request $req, array $params): void {
        $id   = (int)$params['id'];
        $data = $req->jsonBody([]);
        $tag  = $this->tags->findById($id);
        if (!$tag) { Response::json(['error' => 'Not found'], 404); return; }
        $fields = [];
        if (isset($data['name'])) {
            $name = trim((string)$data['name']);
            if ($name === '') { Response::json(['error' => 'Name cannot be empty'], 422); return; }
            if (mb_strlen($name) > TagRepository::NAME_MAX) {
                Response::json(['error' => t('tags.error.name_too_long', ['max' => TagRepository::NAME_MAX])], 422); return;
            }
            if ($this->tags->nameTaken((string)$tag['scope'], $name, $id)) {
                Response::json(['error' => t('tags.error.duplicate', ['name' => $name])], 422); return;
            }
            $fields['name'] = $name;
        }
        if (isset($data['color'])) {
            $fields['color'] = (string)$data['color'];
            if (mb_strlen($fields['color']) > TagRepository::COLOR_MAX) {
                Response::json(['error' => t('tags.error.color_invalid')], 422); return;
            }
        }
        $this->tags->update($id, $fields);
        Response::json(['ok' => true]);
    }

    public function delete(Request $req, array $params): void {
        $id  = (int)$params['id'];
        $tag = $this->tags->findById($id);
        if (!$tag) { Response::json(['error' => 'Not found'], 404); return; }
        $this->tags->delete($id);
        Response::json(['ok' => true]);
    }
}
