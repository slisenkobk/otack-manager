<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\ActivityLogRepository;
use App\Repository\KnowledgePageRepository;
use App\Repository\TagRepository;

/**
 * Creates and changes wiki pages: row, tags, activity log.
 *
 * One path for the web editor and the REST API. The caller checks the role
 * (RolePolicy) and that the title is not empty; `$actor` is the acting user row.
 */
final class KnowledgeWriter
{
    public function __construct(
        private KnowledgePageRepository $pages,
        private TagRepository $tags,
        private ActivityLogRepository $activity,
    ) {}

    /**
     * @param list<int> $tagIds
     * @return array<string,mixed> the stored page
     */
    public function create(array $actor, string $title, string $bodyMd, ?int $categoryId, array $tagIds): array
    {
        $id = $this->pages->create($title, $bodyMd, $categoryId, (int)$actor['id']);
        foreach (array_unique($tagIds) as $tagId) {
            if ($tagId > 0) $this->tags->attachToKnowledgePage($id, $tagId);
        }

        $page = $this->pages->findById($id);
        $this->activity->log([
            'event'      => 'knowledge.page.created',
            'actor_id'   => (int)$actor['id'],
            'project_id' => null,
            'task_id'    => null,
            'summary'    => $title,
            'meta'       => ['page_id' => $id, 'slug' => $page['slug']],
        ]);
        return $page;
    }

    /**
     * @param array     $page        the page row being changed
     * @param string    $baseVersion its `updated_at` as the editor read it
     * @param list<int> $tagIds      the whole new tag set
     * @return bool false = someone saved in between and nothing was written
     */
    public function update(array $page, string $baseVersion, string $title, string $bodyMd, ?int $categoryId, array $tagIds): bool
    {
        $pageId = (int)$page['id'];
        // A re-submit of what is already stored (double click) is not a conflict.
        $stored = $title === (string)$page['title'] && $bodyMd === (string)$page['body_md']
            && $categoryId === ((int)($page['category_id'] ?? 0) ?: null);
        $currentIds = array_map(fn($t) => (int)$t['id'], $this->tags->listForKnowledgePage($pageId));
        $sameTags = !array_diff($currentIds, $tagIds) && !array_diff($tagIds, $currentIds);
        $saved = $this->pages->updateIfUnchanged($pageId, $baseVersion, $title, $bodyMd, $categoryId);
        if (!$saved && !($stored && ($sameTags || $baseVersion === (string)$page['updated_at']))) return false;

        // Tag sync: drop everything not in $tagIds, attach anything new.
        foreach ($currentIds as $cid) {
            if (!in_array($cid, $tagIds, true)) {
                $this->tags->detachFromKnowledgePage($pageId, $cid);
            }
        }
        foreach (array_unique($tagIds) as $tid) {
            if ($tid > 0 && !in_array($tid, $currentIds, true)) {
                $this->tags->attachToKnowledgePage($pageId, $tid);
            }
        }
        return true;
    }
}
