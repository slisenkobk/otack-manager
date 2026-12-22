<?php
declare(strict_types=1);
namespace App\View;

use App\Repository\ProjectListQuery;

/** Links, dates and excerpts of the project list screen (/projects, #93). */
final class ProjectListView
{
    /**
     * @param array<string,mixed> $filters normalized by ProjectListQuery
     * @param string|null $view the `view` URL parameter, when the request had a valid one
     */
    public function __construct(private array $filters, private ?string $view = null) {}

    /**
     * Query parameters of the current state with $over applied; defaults are
     * left out. Any change goes back to page 1 unless $over names a page.
     *
     * @param array<string,mixed> $over null removes a parameter
     * @return array<string,mixed>
     */
    public function params(array $over = []): array
    {
        $p = ['view' => $this->view] + $this->filters;
        $p['page'] = 1;
        if (isset($over['sort']) && !isset($over['dir'])) $p['dir'] = null;
        $p = array_merge($p, $over);
        $sort = $p['sort'] ?? ProjectListQuery::DEFAULT_SORT;
        $dir  = $p['dir'] ?? ProjectListQuery::SORTS[$sort];
        if ($sort === ProjectListQuery::DEFAULT_SORT && $dir === ProjectListQuery::SORTS[$sort]) {
            unset($p['sort'], $p['dir']);
        } else {
            $p['sort'] = $sort;
            $p['dir']  = $dir;
        }
        $defaults = ['view' => null, 'status' => 'active', 'q' => '', 'client' => 0, 'tag' => 0, 'days' => 0,
            'page' => 1, 'per_page' => ProjectListQuery::PER_PAGE[0]];
        foreach ($defaults as $k => $v) {
            if (array_key_exists($k, $p) && ($p[$k] === null || $p[$k] === $v)) unset($p[$k]);
        }
        return $p;
    }

    /** @param array<string,mixed> $over */
    public function url(array $over = []): string
    {
        $p = $this->params($over);
        return '/projects' . ($p ? '?' . http_build_query($p) : '');
    }

    /** "Today, 14:05", "Yesterday, 09:10" or the date, in the workspace timezone. */
    public static function when(?string $iso, ?\DateTimeImmutable $now = null): string
    {
        if (!$iso) return '';
        try {
            $tz  = app_timezone();
            $d   = (new \DateTimeImmutable($iso))->setTimezone($tz);
            $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone($tz);
        } catch (\Throwable $e) {
            return '';
        }
        $day = $d->format('Y-m-d');
        if ($day === $now->format('Y-m-d')) return t('projects.list.today', ['time' => $d->format('H:i')]);
        if ($day === $now->modify('-1 day')->format('Y-m-d')) return t('projects.list.yesterday', ['time' => $d->format('H:i')]);
        return fmt_date($iso);
    }

    /** One line of plain text from the HTML description (the caller escapes it). */
    public static function excerpt(?string $html, int $max = 200): string
    {
        $text = preg_replace('~<(?:br|/p|/li|/h[1-6]|/div)\b[^>]*>~i', '$0 ', (string)$html) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '');
        return mb_substr($text, 0, $max);
    }
}
