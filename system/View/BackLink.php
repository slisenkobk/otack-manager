<?php
declare(strict_types=1);
namespace App\View;

/**
 * Where the arrow in the header leads: one level up from an inner page.
 * Section pages have no arrow. A page whose parent is not in its address
 * (a task) passes `back` to the topbar itself.
 */
final class BackLink
{
    /** @return array{href:string,label:string}|null */
    public static function forPath(string $path): ?array
    {
        $path = rtrim($path, '/');
        if (preg_match('~^/knowledge/([^/]+)/versions/[^/]+$~', $path, $m)) {
            return ['href' => "/knowledge/$m[1]/versions", 'label' => t('knowledge.versions')];
        }
        if (preg_match('~^/knowledge/([^/]+)/(edit|versions)$~', $path, $m)) {
            return ['href' => "/knowledge/$m[1]", 'label' => t('knowledge.title')];
        }
        if (preg_match('~^(/projects/\d+)/edit$~', $path, $m)) {
            return ['href' => $m[1], 'label' => t('nav.projects')];
        }
        foreach ([
            '/projects'   => fn(): string => t('nav.projects'),
            '/forms'      => fn(): string => t('forms.all_forms_link'),
            '/forms-data' => fn(): string => t('forms_data.all_submissions'),
            '/polls'      => fn(): string => t('polls.all_polls_link'),
            '/links'      => fn(): string => t('links.all_links'),
            '/users'      => fn(): string => t('nav.users'),
            '/knowledge'  => fn(): string => t('knowledge.title'),
        ] as $section => $label) {
            if (str_starts_with($path, $section . '/')) return ['href' => $section, 'label' => $label()];
        }
        if ($path === '/admin/knowledge/categories') return ['href' => '/knowledge', 'label' => t('knowledge.title')];
        if (str_starts_with($path, '/admin/compass')) return ['href' => '/admin/settings', 'label' => t('compass.back_to_settings')];
        if (str_starts_with($path, '/profile/')) return ['href' => '/profile', 'label' => t('nav.profile')];
        return null;
    }
}
