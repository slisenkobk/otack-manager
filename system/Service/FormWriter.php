<?php
declare(strict_types=1);
namespace App\Service;

use App\Http\FrameEmbed;
use App\Repository\ActivityLogRepository;
use App\Repository\FormRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\SettingsRepository;

/**
 * Saves a form or quiz: payload → stored columns, activity log, events.
 *
 * One path for the builder and the REST API, so both sanitise HTML, check
 * project access and notify the same way. The caller checks who may edit the
 * form; `$actor` is the acting user row.
 */
final class FormWriter
{
    /** Footer switches and plain-text lines; `note` is HTML and handled apart. */
    public const FOOTER_FLAGS = ['show_company', 'show_email', 'show_phone', 'show_address', 'show_note'];
    public const FOOTER_TEXTS = ['company_name', 'email', 'phone', 'address'];

    public function __construct(
        private FormRepository $forms,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private SettingsRepository $settings,
        private ActivityLogRepository $activity,
        private EventBus $events,
    ) {}

    /**
     * @param array    $data full payload; `title` and `embed_domains` are checked by the caller.
     *                       Without `embed_domains` an existing form keeps its list.
     * @param int|null $id   null = create
     * @return array{id:int, definition:array} definition as FormDefinition::normalise() returns it
     */
    public function save(array $actor, array $data, ?int $id = null): array
    {
        $title  = trim((string)$data['title']);
        $locale = $this->locale($data['locale'] ?? '');
        // Description is Quill HTML — same allow-list as task/project descriptions.
        $description = self::html($data['description'] ?? '');
        $definition  = FormDefinition::normalise($data, $locale);
        $footer      = self::footer($data['footer'] ?? null);
        [$projectId, $autoCreateTask, $taskTpl] = $this->integration($actor, $data);
        // NULL = the localized default on the public "thanks" page.
        $success = mb_substr(trim((string)($data['success_message'] ?? '')), 0, 2000);
        $success = $success === '' ? null : $success;

        $domains = FrameEmbed::parse($data['embed_domains'] ?? [])[0];

        if ($id !== null) {
            $this->forms->update($id, [
                'title'               => $title,
                'description'         => $description,
                'fields_json'         => json_encode($definition['fields'], JSON_UNESCAPED_UNICODE),
                'footer_json'         => json_encode($footer, JSON_UNESCAPED_UNICODE),
                'locale'              => $locale,
                'project_id'          => $projectId,
                'auto_create_task'    => $autoCreateTask ? 1 : 0,
                'task_title_template' => $taskTpl,
                'success_message'     => $success,
                'kind'                => $definition['kind'],
                'steps_json'          => $definition['steps'] === null ? null : json_encode($definition['steps'], JSON_UNESCAPED_UNICODE),
                'promo_code'          => $definition['promo_code'],
                'promo_label'         => $definition['promo_label'],
            ] + (isset($data['embed_domains']) ? ['embed_domains' => json_encode($domains)] : []));
            $this->record('updated', $actor, $id, $title);
        } else {
            $id = $this->forms->create(
                $title, $description !== '' ? $description : null, $definition['fields'], $footer,
                (int)$actor['id'], $locale, $projectId, $autoCreateTask, $taskTpl, $success, $definition, $domains
            );
            $this->record('created', $actor, $id, $title);
        }
        return ['id' => $id, 'definition' => $definition];
    }

    /** Admin: any project. Manager: only projects they're a member of. */
    public function canAttachToProject(array $actor, int $projectId): bool
    {
        if (!$this->projects->findById($projectId)) return false;
        return RolePolicy::isAdmin($actor) || $this->members->isMember($projectId, (int)$actor['id']);
    }

    private function record(string $what, array $actor, int $id, string $title): void
    {
        $this->activity->log("form.$what", (int)$actor['id'], null, null, "$what form '$title'", ['form_id' => $id]);
        $this->events->fire("form.$what", [
            'form_id' => $id, 'title' => $title, 'actor_name' => $actor['name'], 'url' => \abs_url('/forms/' . $id),
        ]);
    }

    private function locale(mixed $wanted): string
    {
        foreach ([$wanted, $this->settings->get('default_locale', 'en')] as $code) {
            if (in_array($code, available_locales(), true)) return $code;
        }
        return 'en';
    }

    /**
     * A project the actor cannot reach is dropped, and auto-task goes with it.
     *
     * @return array{0:?int,1:bool,2:?string}
     */
    private function integration(array $actor, array $data): array
    {
        $projectId = !empty($data['project_id']) ? (int)$data['project_id'] : null;
        if ($projectId !== null && !$this->canAttachToProject($actor, $projectId)) $projectId = null;
        $tpl = mb_substr(trim((string)($data['task_title_template'] ?? '')), 0, 500);
        return [$projectId, $projectId !== null && !empty($data['auto_create_task']), $tpl !== '' ? $tpl : null];
    }

    /** `note` is printed as raw HTML on the public page, hence the sanitiser. */
    private static function footer(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = [];
        foreach (self::FOOTER_FLAGS as $k) $out[$k] = !empty($raw[$k]);
        foreach (self::FOOTER_TEXTS as $k) $out[$k] = trim((string)($raw[$k] ?? ''));
        $out['note'] = self::html($raw['note'] ?? '');
        return $out;
    }

    private static function html(mixed $raw): string
    {
        $raw = (string)$raw;
        return trim($raw) === '' ? '' : HtmlSanitizer::clean($raw);
    }
}
