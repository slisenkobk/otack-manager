<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\FrameEmbed;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ActivityLogRepository;
use App\Repository\FormRepository;
use App\Repository\FormSubmissionRepository;
use App\Repository\ProjectRepository;
use App\Repository\SettingsRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskRepository;
use App\Service\EventBus;
use App\Service\FormContactBlock;
use App\Service\FormDefinition;
use App\Service\FormSpamGuard;
use App\Service\FormSubmissionValidator;
use App\Service\Log;
use App\View\Renderer;

/**
 * Public, unauthenticated form rendering / submission. No CSRF token —
 * routes are whitelisted in public/index.php to skip CSRF.
 */
final class PublicFormController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private FormRepository $forms,
        private FormSubmissionRepository $subs,
        private SettingsRepository $settings,
        private ProjectRepository $projects,
        private TaskColumnRepository $columns,
        private TaskRepository $tasks,
        private ActivityLogRepository $activity,
        private EventBus $events,
    ) {
        parent::__construct($view, $user);
    }

    /** Hash format expected from the public URL — base64url alphabet, length 8..24. */
    private const HASH_RE = '/^[A-Za-z0-9_-]{8,24}$/';

    /** Anti-spam window for anonymous POSTs. */
    private const RATE_LIMIT_PER_IP = 5;
    private const RATE_LIMIT_WINDOW = 600;

    public function show(Request $req, array $params): void {
        $form = $this->findOpenForm($params);
        if ($form) $this->renderForm($form);
    }

    /**
     * Published form by the hash in the URL; renders "not available" and returns
     * null otherwise. Found = every answer below may be framed by the form's sites.
     */
    private function findOpenForm(array $params): ?array {
        $hash = (string)($params['hash'] ?? '');
        $form = preg_match(self::HASH_RE, $hash) ? $this->forms->findByHash($hash) : null;
        if (!$form || $form['status'] === 'archived') {
            Response::html($this->view->render('public/form-not-found', [], null));
            return null;
        }
        FrameEmbed::allow($form);
        $this->applyFormLocale($form);
        return $form;
    }

    /**
     * Pin the request-scoped locale to whatever the form-author picked. The
     * visitor's Accept-Language and the admin's user.locale are deliberately
     * ignored here — the form is meant to be filled in the language the
     * author chose, not in whatever the visitor's browser happens to prefer.
     */
    private function applyFormLocale(array $form): void
    {
        $locale = (string)($form['locale'] ?? '');
        if ($locale !== '' && in_array($locale, available_locales(), true)) {
            $GLOBALS['__i18n_locale_resolved__'] = $locale;
            unset($GLOBALS['__i18n_catalog__'], $GLOBALS['__i18n_locale__']);
        }
    }

    public function submit(Request $req, array $params): void {
        $form = $this->findOpenForm($params);
        if (!$form) return;

        // Bots (honeypot filled, forged signature, sent within 2s of opening)
        // get a 200 "thanks" with nothing recorded — no signal back, no retry.
        $guard = FormSpamGuard::check($req->post, (string)$form['hash']);
        if ($guard === FormSpamGuard::BOT) {
            $this->renderThanks($form, false);
            return;
        }

        $def = FormDefinition::decode($form);
        $fields = $def['fields'];
        [$data, $codes] = FormSubmissionValidator::validate($fields, $def['steps'] ?? [], $req->post);

        // A real page left open for over an hour. Pretending it was saved would
        // cost the visitor their answers (and a promo code), so hand the form
        // back with everything filled in.
        if ($guard === FormSpamGuard::EXPIRED) {
            $this->renderForm($form, $data, $codes, t('public_form.notice.expired'));
            return;
        }

        // Anti-spam: throttle per IP. Behind a reverse proxy we trust
        // X-Forwarded-For's first hop; otherwise REMOTE_ADDR.
        $remoteIp = $this->resolveRemoteIp();
        if ($remoteIp !== '' && $this->subs->countRecentByIp($remoteIp, self::RATE_LIMIT_WINDOW) >= self::RATE_LIMIT_PER_IP) {
            $this->renderForm($form, $data, $codes, t('public_form.notice.limit'), 429);
            return;
        }

        if ($codes) {
            $this->renderForm($form, $data, $codes, t('public_form.notice.errors'));
            return;
        }

        // Submission no longer carries user-edited footer data — the contact
        // block on the public form is read-only display only.
        $submissionId = $this->subs->create((int)$form['id'], $data, [], $remoteIp !== '' ? $remoteIp : null);

        // Auto-create-task: if the form is attached to a project and the flag
        // is on, spawn a task in the leftmost non-backlog column. We render
        // the title template through FormTemplate, then attribute the task to
        // the form owner so an audit trail exists even though the visitor was
        // anonymous. Errors here must not break the public-facing submission —
        // we log and continue so the visitor still sees "thanks".
        $autoTaskId = null;
        if (!empty($form['auto_create_task']) && !empty($form['project_id'])) {
            try {
                $autoTaskId = $this->autoCreateTaskFromSubmission($form, $data, $submissionId);
            } catch (\Throwable $e) {
                Log::error('forms', 'auto-task create failed: ' . $e->getMessage());
            }
        }

        // Activity feed: external submissions don't have an actor_id, so we
        // attribute to the form owner (created_by) so admins/managers see it
        // in their scope. The "external" flag in meta keeps downstream code
        // honest about who really filed it.
        $ownerId = (int)$form['created_by'];
        $preview = mb_substr(implode(' · ', array_filter(array_map(
            fn($v) => is_array($v) ? implode(',', $v) : (string)$v,
            $data
        ), fn($s) => trim($s) !== '')), 0, 160);
        $activityMeta = ['form_id' => (int)$form['id'], 'submission_id' => $submissionId, 'external' => true];
        if ($autoTaskId !== null) $activityMeta['auto_task_id'] = $autoTaskId;
        $this->activity->log(
            'form.submitted',
            $ownerId,
            null,
            null,
            'new submission on "' . $form['title'] . '"' . ($preview !== '' ? ' — ' . $preview : ''),
            $activityMeta
        );

        // Fire the Telegram event with an IMPORTANT marker — these are
        // customer touchpoints, more urgent than internal task chatter.
        $this->events->fire('form.submitted', [
            'form_id'       => (int)$form['id'],
            'form_title'    => $form['title'],
            'submission_id' => $submissionId,
            'preview'       => $preview,
            'url'           => \configured_url('/forms-data/' . $submissionId),
        ]);

        $this->renderThanks($form, true, FormSubmissionValidator::answers($fields, $data));
    }

    /**
     * The form page. With $values it goes back to a visitor who already sent
     * it: answers in place, fresh spam tokens, the reason in $notice, and
     * openStep = the first step with an error, or the last one if all is well.
     *
     * @param array<string, string> $codes validator error codes by field key
     */
    private function renderForm(array $form, ?array $values = null, array $codes = [], ?string $notice = null, int $status = 200): void {
        $def   = FormDefinition::decode($form);
        $steps = $def['steps'] ?? [];
        $open  = FormSubmissionValidator::firstBadStep($def['fields'], $steps, $codes);
        if ($open === null && $values !== null && $steps) $open = end($steps)['id'];
        Response::html($this->view->render('public/form', [
            'honeypot' => FormSpamGuard::HONEYPOT_FIELD,
            'trap'     => FormSpamGuard::tokens((string)$form['hash'], $values !== null),
            'form'     => $this->withoutPromo($form),
            'fields'   => $def['fields'],
            'steps'    => $steps,
            'contact'  => FormContactBlock::resolve($form, $this->settings),
            'errors'   => array_map(FormSubmissionValidator::message(...), $codes),
            'values'   => $values ?? [],
            'openStep' => $open,
            'notice'   => $notice,
            'hasPromo' => $def['promo_code'] !== null,
            'sent'     => false,
        ], null), $status);
    }

    /** $saved = false: the submission was silently dropped, so no promo code and no embed event. */
    private function renderThanks(array $form, bool $saved, array $answers = []): void {
        $def = FormDefinition::decode($form);
        Response::html($this->view->render('public/form-thanks', [
            'form'        => $this->withoutPromo($form),
            'saved'       => $saved,
            'promo_code'  => $saved ? $def['promo_code'] : null,
            'promo_label' => $saved ? $def['promo_label'] : null,
            'answers'     => $answers,
            'contact'     => FormContactBlock::resolve($form, $this->settings),
        ], null));
    }

    /** Views get the row without the code, so a template cannot leak it before the form is sent. */
    private function withoutPromo(array $form): array {
        unset($form['promo_code'], $form['promo_label']);
        return $form;
    }

    /**
     * Best-effort visitor IP. Delegates to Request::clientIp() which respects
     * TRUSTED_PROXIES — XFF is ignored unless REMOTE_ADDR is in the allowlist.
     */
    private function resolveRemoteIp(): string {
        return \App\Http\Request::clientIp();
    }

    /**
     * Materialise a task from a public submission, using the form's title
     * template. Returns the new task id, or null when the project is missing
     * or has no non-backlog column to drop the task into. We attribute
     * `created_by` to the form owner so audit trails stay coherent.
     */
    private function autoCreateTaskFromSubmission(array $form, array $data, int $submissionId): ?int {
        $project = $this->projects->findById((int)$form['project_id']);
        if (!$project) return null;

        // Drop into the leftmost non-backlog column. If the project has no
        // non-backlog columns yet, give up rather than dumping the task into
        // the backlog — silent backlog landings would surprise the author who
        // explicitly turned auto-task on. Errors are caught one level up.
        $cols  = $this->columns->listForProject((int)$project['id']);
        $board = array_values(array_filter($cols, fn($c) => (int)($c['is_backlog'] ?? 0) === 0));
        usort($board, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
        $todoCol = $board[0] ?? null;
        if (!$todoCol) return null;

        $title = \App\Service\FormTemplate::renderTaskTitle(
            (string)($form['task_title_template'] ?? ''),
            $form,
            ['id' => $submissionId],
            $data
        );
        if ($title === '') $title = (string)$form['title'] . ' #' . $submissionId;

        $fields = FormDefinition::decode($form)['fields'];
        $description = \App\Service\HtmlSanitizer::clean(
            \App\Service\FormTemplate::renderTaskBody($form, $fields, $data, $submissionId)
        );

        $taskId = $this->tasks->create(
            (int)$project['id'],
            (int)$todoCol['id'],
            $title,
            (int)$form['created_by']
        );
        $this->tasks->update($taskId, ['description' => $description]);

        // Mark the submission as already converted so admins don't re-promote
        // it manually. The submission row keeps a pointer to the task.
        $this->subs->setStatus($submissionId, 'converted_task', $taskId, null);

        $this->activity->log(
            'task.created',
            (int)$form['created_by'],
            (int)$project['id'],
            $taskId,
            "auto-created task '$title' from form '{$form['title']}' submission #$submissionId",
            ['form_id' => (int)$form['id'], 'submission_id' => $submissionId, 'auto' => true]
        );
        return $taskId;
    }
}
