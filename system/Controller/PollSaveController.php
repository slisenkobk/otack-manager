<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsPollAccess;
use App\Http\FrameEmbed;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ActivityLogRepository;
use App\Repository\PollRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\SettingsRepository;
use App\Service\EventBus;
use App\View\Renderer;

/**
 * Writes of the poll body.
 *
 *   POST /polls           /polls/{id}    → save (create / update; update only when draft)
 *   POST /polls/{id}/copy
 *
 * Editing is gated server-side on status = draft so a stale browser tab can't
 * sneak edits past the lifecycle lock.
 */
final class PollSaveController extends BaseController
{
    use AssertsPollAccess;

    public const CONTACT_KINDS = [PollRepository::CONTACT_EMAIL, PollRepository::CONTACT_PHONE];

    public function __construct(
        Renderer $view,
        ?array $user,
        private PollRepository $polls,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private SettingsRepository $settings,
        private ActivityLogRepository $activity,
        private EventBus $events,
    ) {
        parent::__construct($view, $user);
        $this->requirePollManager();
    }

    public function save(Request $req, array $params = []): void
    {
        $data = $req->jsonBody([]);
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') { Response::json(['error' => t('polls.error.title_required')], 422); return; }

        $descriptionRaw = (string)($data['description'] ?? '');
        $description    = trim($descriptionRaw) === '' ? '' : \App\Service\HtmlSanitizer::clean($descriptionRaw);

        $locale = (string)($data['locale'] ?? '');
        if (!in_array($locale, available_locales(), true)) {
            $locale = (string)$this->settings->get('default_locale', 'en');
            if (!in_array($locale, available_locales(), true)) $locale = 'en';
        }

        $contactField = (string)($data['contact_field'] ?? PollRepository::CONTACT_EMAIL);
        if (!in_array($contactField, self::CONTACT_KINDS, true)) {
            $contactField = PollRepository::CONTACT_EMAIL;
        }

        $fields = $this->normaliseFields($data['fields'] ?? [], $contactField);
        if (!$this->fieldsHaveContactAndChoice($fields)) {
            Response::json(['error' => t('polls.error.fields_required')], 422);
            return;
        }
        if (!$this->choiceHasAtLeastTwoOptions($fields)) {
            Response::json(['error' => t('polls.error.two_options')], 422);
            return;
        }

        $projectId = !empty($data['project_id']) ? (int)$data['project_id'] : null;
        if ($projectId !== null && !$this->canAttachToProject($projectId)) $projectId = null;

        $successRaw     = trim((string)($data['success_message'] ?? ''));
        $successMessage = $successRaw === '' ? null : mb_substr($successRaw, 0, 2000);

        // A page opened before this field existed does not send it: the list stays.
        $domains = null;
        if (isset($data['embed_domains'])) {
            [$domains, $error] = FrameEmbed::parse($data['embed_domains']);
            if ($error) {
                $message = FrameEmbed::message($error);
                Response::json(['error' => $message, 'fields' => ['embed_domains' => $message]], 422);
                return;
            }
        }
        $embed = $domains === null ? [] : ['embed_domains' => $domains];

        if (!empty($params['id'])) {
            $id = (int)$params['id'];
            $existing = $this->polls->findById($id);
            if (!$existing) { Response::json(['error' => t('polls.error.not_found')], 404); return; }
            if (!$this->canManage($existing)) { Response::json(['error' => t('polls.error.forbidden')], 403); return; }
            if ($existing['status'] !== PollRepository::STATUS_DRAFT) {
                Response::json(['error' => t('polls.error.locked')], 409);
                return;
            }
            $this->polls->update($id, [
                'title'           => $title,
                'description'     => $description,
                'fields_json'     => json_encode($fields, JSON_UNESCAPED_UNICODE),
                'contact_field'   => $contactField,
                'locale'          => $locale,
                'project_id'      => $projectId,
                'success_message' => $successMessage,
            ] + array_map('json_encode', $embed));
            $this->activity->log('poll.updated', (int)$this->user['id'], null, null,
                "updated poll '$title'", ['poll_id' => $id]);
            $this->events->fire('poll.updated', [
                'poll_id' => $id, 'title' => $title, 'actor_name' => $this->user['name'],
            ]);
            Response::json(['ok' => true, 'id' => $id] + $embed);
            return;
        }

        $id = $this->polls->create(
            $title,
            $description !== '' ? $description : null,
            $fields,
            [],
            (int)$this->user['id'],
            $locale,
            $contactField,
            $projectId,
            $successMessage,
            $domains ?? []
        );
        $this->activity->log('poll.created', (int)$this->user['id'], null, null,
            "created poll '$title'", ['poll_id' => $id]);
        $this->events->fire('poll.created', [
            'poll_id' => $id, 'title' => $title, 'actor_name' => $this->user['name'],
        ]);
        Response::json(['ok' => true, 'id' => $id] + $embed);
    }

    public function copy(Request $req, array $params): void
    {
        $src = $this->loadOwn($params); if (!$src) return;
        $fields   = json_decode((string)$src['fields_json'], true) ?: [];
        $newTitle = mb_substr(t('polls.copy_title', ['title' => trim($src['title'])]), 0, 200);

        // The attached project may be unreachable for the current user → drop it
        // rather than silently transferring (same rule as Forms::copy).
        $projectId = !empty($src['project_id']) ? (int)$src['project_id'] : null;
        if ($projectId !== null && !$this->canAttachToProject($projectId)) $projectId = null;

        $newId = $this->polls->create(
            $newTitle,
            $src['description'] !== '' ? (string)$src['description'] : null,
            $fields,
            [],
            (int)$this->user['id'],
            (string)($src['locale'] ?? 'en'),
            (string)($src['contact_field'] ?? PollRepository::CONTACT_EMAIL),
            $projectId,
            !empty($src['success_message']) ? (string)$src['success_message'] : null,
            FrameEmbed::domains($src)
        );
        $this->activity->log('poll.created', (int)$this->user['id'], null, null,
            "duplicated poll '{$src['title']}' as '$newTitle'",
            ['poll_id' => $newId, 'source_poll_id' => (int)$src['id']]);
        Response::json(['ok' => true, 'id' => $newId, 'url' => '/polls/' . $newId]);
    }

    /**
     * Normalise the fields blob coming back from the builder.
     *
     * Rules specific to polls:
     *   - the first field must be a contact field of the matching type ('email' or 'tel');
     *     if missing we reinsert the locked default.
     *   - the second field must be a radio with key='choice'; if missing we
     *     reinsert the default radio.
     *   - extra fields are accepted but kept text-only (no nested forms).
     */
    private function normaliseFields(array $raw, string $contactKind): array
    {
        $defaults = PollRepository::defaultFields($contactKind);
        $contactField = null;
        $choiceField  = null;
        $extras = [];
        foreach ($raw as $f) {
            $key = (string)($f['key'] ?? '');
            if ($key === 'contact') {
                $contactField = $f;
            } elseif ($key === 'choice') {
                $choiceField = $f;
            } else {
                $extras[] = $f;
            }
        }
        // Force shape of the locked contact field.
        $contact = $defaults[0];
        if (is_array($contactField)) {
            $label = trim((string)($contactField['label'] ?? $contact['label']));
            if ($label !== '') $contact['label'] = mb_substr($label, 0, 200);
        }
        // Choice: keep label + options from the user; force key/type/required.
        $choice = $defaults[1];
        if (is_array($choiceField)) {
            $label = trim((string)($choiceField['label'] ?? $choice['label']));
            if ($label !== '') $choice['label'] = mb_substr($label, 0, 200);

            $opts = [];
            $usedKeys = [];
            foreach ((array)($choiceField['options'] ?? []) as $i => $opt) {
                if (is_array($opt)) {
                    $optKey   = (string)($opt['key'] ?? '');
                    $optLabel = trim((string)($opt['label'] ?? ''));
                } else {
                    $optKey   = '';
                    $optLabel = trim((string)$opt);
                }
                if ($optLabel === '') continue;
                $base = preg_replace('/[^a-z0-9_]+/', '_', strtolower($optKey)) ?: ('opt_' . ($i + 1));
                $key  = $base;
                $n = 2;
                while (isset($usedKeys[$key])) { $key = $base . '_' . $n; $n++; }
                $usedKeys[$key] = true;
                $opts[] = ['key' => $key, 'label' => mb_substr($optLabel, 0, 200)];
            }
            if ($opts) $choice['options'] = $opts;
        }
        return array_merge([$contact, $choice], $extras);
    }

    private function fieldsHaveContactAndChoice(array $fields): bool
    {
        $hasContact = $hasChoice = false;
        foreach ($fields as $f) {
            if (($f['key'] ?? '') === 'contact') $hasContact = true;
            if (($f['key'] ?? '') === 'choice')  $hasChoice  = true;
        }
        return $hasContact && $hasChoice;
    }

    private function choiceHasAtLeastTwoOptions(array $fields): bool
    {
        foreach ($fields as $f) {
            if (($f['key'] ?? '') === 'choice') {
                return count((array)($f['options'] ?? [])) >= 2;
            }
        }
        return false;
    }
}
