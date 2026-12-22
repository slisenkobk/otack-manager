<?php
declare(strict_types=1);
namespace App\Repository;

use App\Database\TextSearch;

/**
 * One API cursor page of wiki pages, ordered by id so that a page edited during
 * a walk is neither skipped nor repeated.
 */
final class KnowledgeCursorQuery
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> rows with id > $afterId, without body_md */
    public function after(?int $categoryId, ?int $tagId, string $q, int $afterId, int $limit): array
    {
        $where = ['p.id > ?'];
        $args  = [$afterId];
        if ($categoryId !== null) { $where[] = 'p.category_id = ?'; $args[] = $categoryId; }
        if ($tagId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM knowledge_page_tag_map m WHERE m.tag_id = ? AND m.page_id = p.id)';
            $args[] = $tagId;
        }
        if ($q !== '') {
            $where[] = TextSearch::anyLike($this->pdo, ['p.title', 'p.body_md']);
            array_push($args, TextSearch::needle($q), TextSearch::needle($q));
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.slug, p.title, p.category_id, p.author_id, p.updated_at,
                    u.name AS author_name, c.name AS category_name, c.slug AS category_slug
               FROM knowledge_pages p
               LEFT JOIN users u ON u.id = p.author_id
               LEFT JOIN knowledge_categories c ON c.id = p.category_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY p.id ASC LIMIT ?'
        );
        $i = 1;
        foreach ($args as $a) { $stmt->bindValue($i++, $a, is_int($a) ? \PDO::PARAM_INT : \PDO::PARAM_STR); }
        $stmt->bindValue($i, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
