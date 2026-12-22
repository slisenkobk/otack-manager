<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers;

use App\Api\V1\ApiResponse;
use App\Api\V1\WikiPayload;
use App\Repository\KnowledgeCursorQuery;
use App\Service\RolePolicy;
use App\Http\Request;

/**
 * Wiki (knowledge base) pages and categories, with the rights of the web UI:
 *   - read: any approved user
 *   - create, change: admin + manager (canEditWiki)
 *   - delete: admin (canDeleteWikiPage)
 * A change never saves a version snapshot: as in the web editor, that is a
 * separate explicit action.
 */
final class WikiHandler extends BaseHandler
{
    /** GET /api/v1/wiki */
    public function index(Request $req, array $params = []): array
    {
        foreach (['q', 'category', 'tag'] as $k) {
            if (!is_string($req->query[$k] ?? '')) {
                return ApiResponse::error(422, 'validation_failed', "$k must be a string", [$k => 'invalid']);
            }
        }
        $q        = trim($req->query['q'] ?? '');
        $category = trim($req->query['category'] ?? '');
        $tag      = trim($req->query['tag'] ?? '');
        $after    = max(0, (int)($req->query['after'] ?? 0));
        $limit    = min(100, max(1, (int)($req->query['limit'] ?? 50)));

        // A filter that names nothing matches nothing (id 0), not everything.
        $categoryId = null;
        if ($category !== '') {
            $row = ctype_digit($category)
                ? $this->svc('knowledge_categories')->findById((int)$category)
                : $this->svc('knowledge_categories')->findBySlug($category);
            $categoryId = (int)($row['id'] ?? 0);
        }
        $tagId = null;
        if ($tag !== '') {
            $known = $this->svc('tags')->listForScope('knowledge_page');
            $tagId = WikiPayload::findTag($known, ctype_digit($tag) ? (int)$tag : $tag) ?? 0;
        }

        $rows = (new KnowledgeCursorQuery($this->pdo))->after($categoryId, $tagId, $q, $after, $limit + 1);
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = (int)end($rows)['id'];
        }
        return ApiResponse::paginated(array_map([$this, 'serialize'], $rows), $next);
    }

    /** GET /api/v1/wiki/{page} — id or slug */
    public function show(Request $req, array $params = []): array
    {
        $page = $this->find((string)($params['page'] ?? ''));
        return $page ? ApiResponse::ok($this->serializeFull($page)) : $this->notFound();
    }

    /** POST /api/v1/wiki */
    public function create(Request $req, array $params = []): array
    {
        if (!RolePolicy::canEditWiki($this->user())) return $this->forbidden();

        $in = $this->payload($this->readBody($req), null);
        if ($in->errors) return $this->invalid($in->errors);
        $page = $this->svc('knowledge_writer')->create($this->user(), $in->title, $in->bodyMd, $in->categoryId, $in->tagIds);
        return ApiResponse::created($this->serializeFull($page));
    }

    /**
     * PATCH /api/v1/wiki/{page} — keys absent from the body keep their values.
     * `base_version` is the page's `updated_at` as the client read it.
     */
    public function update(Request $req, array $params = []): array
    {
        if (!RolePolicy::canEditWiki($this->user())) return $this->forbidden();
        $page = $this->find((string)($params['page'] ?? ''));
        if (!$page) return $this->notFound();

        $body = $this->readBody($req);
        $in   = $this->payload($body, $page);
        $version = $body['base_version'] ?? null;
        if (!is_string($version) || $version === '') $in->errors['base_version'] = 'required';
        if ($in->errors) return $this->invalid($in->errors);

        if (!$this->svc('knowledge_writer')->update($page, $version, $in->title, $in->bodyMd, $in->categoryId, $in->tagIds)) {
            return ApiResponse::error(409, 'conflict', 'The page was changed after base_version; read it again');
        }
        return ApiResponse::ok($this->serializeFull($this->svc('knowledge_pages')->findById((int)$page['id'])));
    }

    /** DELETE /api/v1/wiki/{page} */
    public function destroy(Request $req, array $params = []): array
    {
        if (!RolePolicy::canDeleteWikiPage($this->user())) return $this->forbidden();
        $page = $this->find((string)($params['page'] ?? ''));
        if (!$page) return $this->notFound();
        $this->svc('knowledge_pages')->delete((int)$page['id']);
        return ApiResponse::noContent();
    }

    /** GET /api/v1/wiki-categories */
    public function categories(Request $req, array $params = []): array
    {
        return ApiResponse::ok(['items' => array_map(
            fn($c) => ['id' => (int)$c['id'], 'slug' => (string)$c['slug'], 'name' => (string)$c['name']],
            $this->svc('knowledge_categories')->listAll()
        )]);
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    /** All digits = id, anything else = slug. */
    private function find(string $ref): ?array
    {
        return ctype_digit($ref)
            ? $this->svc('knowledge_pages')->findById((int)$ref)
            : $this->svc('knowledge_pages')->findBySlug($ref);
    }

    /** @param array|null $stored page being changed, null = create */
    private function payload(array $body, ?array $stored): WikiPayload
    {
        $tagIds = $stored
            ? array_map(fn($t) => (int)$t['id'], $this->svc('tags')->listForKnowledgePage((int)$stored['id']))
            : [];
        return new WikiPayload($body, $stored, $tagIds, $this->svc('knowledge_categories'), $this->svc('tags'));
    }

    private function invalid(array $errors): array
    {
        $first = array_key_first($errors);
        return ApiResponse::error(422, 'validation_failed', "$first: {$errors[$first]}", $errors);
    }

    /** List-row shape: no body. `updated_at` is raw: PATCH takes it back as base_version. */
    private function serialize(array $p): array
    {
        return [
            'id'         => (int)$p['id'],
            'slug'       => (string)$p['slug'],
            'title'      => (string)$p['title'],
            'category'   => $p['category_id'] === null ? null : [
                'id'   => (int)$p['category_id'],
                'slug' => (string)$p['category_slug'],
                'name' => (string)$p['category_name'],
            ],
            'tags'       => array_map(
                fn($t) => ['id' => (int)$t['id'], 'name' => (string)$t['name'], 'color' => (string)$t['color']],
                $this->svc('tags')->listForKnowledgePage((int)$p['id'])
            ),
            'author'     => ['id' => (int)$p['author_id'], 'name' => $p['author_name']],
            'updated_at' => (string)$p['updated_at'],
            'url'        => \abs_url('/knowledge/' . rawurlencode((string)$p['slug'])),
        ];
    }

    private function serializeFull(array $p): array
    {
        return $this->serialize($p) + [
            'body_md'        => (string)($p['body_md'] ?? ''),
            'created_at'     => $p['created_at'] ?? null,
            'comments_count' => $this->svc('comments')->countFor('knowledge_page', (int)$p['id']),
            'versions_count' => $this->svc('knowledge_versions')->countForPage((int)$p['id']),
        ];
    }
}
