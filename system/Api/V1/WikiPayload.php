<?php
declare(strict_types=1);
namespace App\Api\V1;

use App\Repository\KnowledgeCategoryRepository;
use App\Repository\TagRepository;

/**
 * Request body of POST/PATCH /wiki: checks and the merge with the stored page.
 *
 * The web editor can only pick an existing category and tag; here an unknown
 * one, or a wrong type, is an error naming the key.
 */
final class WikiPayload
{
    private const MAX_TITLE = 240;       // knowledge_pages.title
    private const MAX_BODY  = 1_000_000; // well inside MEDIUMTEXT in utf8mb4

    /** @var array<string,string> key => code */
    public array $errors = [];
    public string $title = '';
    public string $bodyMd = '';
    public ?int $categoryId = null;
    /** @var list<int> */
    public array $tagIds = [];

    /**
     * @param array|null $stored    page row on PATCH: keys absent from $body keep its values
     * @param list<int>  $storedTags its tag ids
     */
    public function __construct(
        array $body,
        ?array $stored,
        array $storedTags,
        KnowledgeCategoryRepository $categories,
        TagRepository $tags,
    ) {
        if ($stored !== null) {
            $this->title      = (string)$stored['title'];
            $this->bodyMd     = (string)($stored['body_md'] ?? '');
            $this->categoryId = (int)($stored['category_id'] ?? 0) ?: null;
            $this->tagIds     = $storedTags;
        }
        if ($stored === null || array_key_exists('title', $body)) {
            $title = $body['title'] ?? null;
            if ($title !== null && !is_string($title)) $this->errors['title'] = 'invalid';
            elseif (trim((string)$title) === '') $this->errors['title'] = 'required';
            elseif (mb_strlen(trim($title)) > self::MAX_TITLE) $this->errors['title'] = 'too_long';
            else $this->title = trim($title);
        }
        if (array_key_exists('body_md', $body)) {
            $md = $body['body_md'];
            if (!is_string($md)) $this->errors['body_md'] = 'invalid';
            elseif (mb_strlen($md) > self::MAX_BODY) $this->errors['body_md'] = 'too_long';
            else $this->bodyMd = $md;
        }
        if (array_key_exists('category', $body)) $this->category($body['category'], $categories);
        if (array_key_exists('tags', $body)) $this->tags($body['tags'], $tags);
    }

    /** Slug (string) or id (integer); null or "" = no category. */
    private function category(mixed $v, KnowledgeCategoryRepository $categories): void
    {
        if ($v === null || $v === '') { $this->categoryId = null; return; }
        if (!is_int($v) && !is_string($v)) { $this->errors['category'] = 'invalid'; return; }
        $row = is_int($v) ? $categories->findById($v) : $categories->findBySlug($v);
        if (!$row) $this->errors['category'] = 'unknown';
        else $this->categoryId = (int)$row['id'];
    }

    /** The whole new set: names or ids of existing wiki tags. */
    private function tags(mixed $v, TagRepository $tags): void
    {
        if (!is_array($v) || !array_is_list($v)) { $this->errors['tags'] = 'invalid'; return; }
        $known = $tags->listForScope('knowledge_page');
        $ids   = [];
        foreach ($v as $tag) {
            if (!is_int($tag) && !is_string($tag)) { $this->errors['tags'] = 'invalid'; return; }
            $found = self::findTag($known, $tag);
            if ($found === null) { $this->errors['tags'] = 'unknown'; return; }
            $ids[] = $found;
        }
        $this->tagIds = array_values(array_unique($ids));
    }

    /** @param list<array<string,mixed>> $known */
    public static function findTag(array $known, int|string $tag): ?int
    {
        foreach ($known as $row) {
            $match = is_int($tag)
                ? (int)$row['id'] === $tag
                : mb_strtolower((string)$row['name']) === mb_strtolower(trim($tag));
            if ($match) return (int)$row['id'];
        }
        return null;
    }
}
