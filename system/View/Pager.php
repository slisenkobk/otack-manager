<?php
declare(strict_types=1);

namespace App\View;

/** Server-side paging of a list page, in the shape views/partials/pagination.php takes. */
final class Pager
{
    /**
     * The requested page is clamped to 1..pages; anything that is not a number is page 1.
     * Page links keep every other query parameter.
     *
     * @return array{page:int, pages:int, offset:int, hrefBuilder:\Closure(int):string}
     */
    public static function of(
        int $total, int $perPage, string $path, array $query, string $param = 'page'
    ): array {
        $pages = max(1, (int)ceil($total / $perPage));
        $raw   = $query[$param] ?? 1;
        $page  = is_scalar($raw) ? min($pages, max(1, (int)$raw)) : 1;
        return [
            'page'        => $page,
            'pages'       => $pages,
            'offset'      => ($page - 1) * $perPage,
            'hrefBuilder' => fn(int $p): string => ListMode::url($path, array_replace($query, [$param => $p])),
        ];
    }
}
