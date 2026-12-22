<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\AttachmentRepository;
use App\Repository\CrmClientRepository;
use App\Repository\CrmContactRepository;
use App\Repository\CrmPanelQuery;
use App\Repository\CrmPaymentRepository;
use App\Repository\CrmProjectQuery;
use App\Repository\CrmProjectTypeRepository;
use App\Repository\CrmReminderRepository;
use App\Repository\CrmStageHistoryRepository;
use App\Repository\CrmStageRepository;
use App\Repository\ProjectCrmRepository;
use App\View\Renderer;

/**
 * Server-rendered HTML of the pipeline side panel (C5): the whole panel and
 * the two sections that are re-rendered after a write (payments, reminders).
 * Callers have already checked CRM access to the project (A12). Money (D9)
 * is gathered only when the viewer can see finances, so for anyone else it
 * never enters the view data, not only the markup.
 */
final class CrmPanelRenderer
{
    public const HISTORY_LIMIT = 50; // one step of "show more"
    private const HISTORY_MAX = 1000;
    public const DONE_REMINDERS = 10;

    public function __construct(
        private Renderer $view,
        private ProjectCrmRepository $projectCrm,
        private CrmPanelQuery $panel,
        private CrmStageRepository $stages,
        private CrmProjectTypeRepository $types,
        private CrmClientRepository $clients,
        private CrmContactRepository $contacts,
        private CrmPaymentRepository $payments,
        private CrmReminderRepository $reminders,
        private CrmStageHistoryRepository $history,
        private AttachmentRepository $attachments,
    ) {}

    /** The whole panel, or null when the project is missing or not visible to $viewer. */
    public function panel(array $viewer, int $projectId, int $historyLimit = self::HISTORY_LIMIT): ?string
    {
        $project = $this->projectCrm->findForViewer($projectId, $viewer);
        if (!$project) return null;
        $counts = $this->panel->taskCounts($projectId);
        $history = $this->historyFeed($viewer, $projectId, $limit = max(self::HISTORY_LIMIT, min(self::HISTORY_MAX, $historyLimit)));
        $clientId = (int)($project['client_id'] ?? 0);
        return $this->view->render('crm/panel', [
            'project'     => $project,
            'money'       => RolePolicy::canSeeCrmFinance($viewer),
            'locale'      => user_locale(),
            'stages'      => $this->stages->listAll(),
            'types'       => $this->types->listAll(),
            'clients'     => $this->clients->listForViewer($viewer),
            'contacts'    => $clientId > 0 ? $this->contacts->listForClient($clientId) : [],
            'owners'      => $this->panel->owners($projectId),
            'currencies'  => ProjectCrmRepository::CURRENCIES,
            'tasks'       => $this->panel->tasks($projectId),
            'openTasks'   => $counts['open'],
            'allTasks'    => $counts['all'],
            'attachments' => $this->attachments->listFor('project', $projectId),
            'history'     => array_slice($history, 0, $limit),
            'historyNext' => count($history) > $limit && $limit < self::HISTORY_MAX ? $limit + self::HISTORY_LIMIT : 0,
            'meId'        => (int)($viewer['id'] ?? 0),
            'isAdmin'     => RolePolicy::isAdmin($viewer),
            'paymentsHtml'  => RolePolicy::canSeeCrmFinance($viewer) ? $this->paymentsHtml($viewer, $project) : '',
            'remindersHtml' => $this->remindersHtml($viewer, $project),
        ]);
    }

    /** Payments + totals section; '' for viewers without finance access. */
    public function payments(array $viewer, int $projectId): string
    {
        $project = RolePolicy::canSeeCrmFinance($viewer) ? $this->projectCrm->findForViewer($projectId, $viewer) : null;
        return $project ? $this->paymentsHtml($viewer, $project) : '';
    }

    public function reminders(array $viewer, int $projectId): string
    {
        $project = $this->projectCrm->findForViewer($projectId, $viewer);
        return $project ? $this->remindersHtml($viewer, $project) : '';
    }

    /** Label of a CRM field (static t() calls so the i18n usage test sees every key). */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'client_id'    => t('crm.panel.field.client'),
            'contact_id'   => t('crm.panel.field.contact'),
            'type_id'      => t('crm.panel.field.type'),
            'owner_id'     => t('crm.panel.field.owner'),
            'deadline'     => t('crm.panel.field.deadline'),
            'url_brief'    => t('crm.panel.field.url_brief'),
            'url_mockup'   => t('crm.panel.field.url_mockup'),
            'url_staging'  => t('crm.panel.field.url_staging'),
            'url_live'    => t('crm.panel.field.url_live'),
            'amount_minor', 'amount' => t('crm.panel.field.amount'),
            'currency'     => t('crm.panel.field.currency'),
            default        => $field,
        };
    }

    private function paymentsHtml(array $viewer, array $project): string
    {
        $pid = (int)$project['project_id'];
        $payments = $this->payments->listForProject($viewer, $pid);
        $amount = (int)$project['amount_minor'];
        $paid = CrmFinance::paidTotal($payments);
        $status = $amount > 0 && in_array((string)$project['phase'], ['active', 'won'], true)
            ? CrmFinance::paymentStatus($amount, $payments) : null;
        return $this->view->render('crm/panel-payments', [
            'project' => $project, 'payments' => $payments, 'locale' => user_locale(),
            'paid' => $paid, 'remaining' => CrmFinance::balance($amount, $payments),
            'payStatus' => $status, 'today' => CrmFinance::today(),
        ]);
    }

    private function remindersHtml(array $viewer, array $project): string
    {
        $pid = (int)$project['project_id'];
        $open = []; $done = [];
        foreach ($this->reminders->listForProject($pid) as $r) {
            if ($r['done_at'] === null) $open[] = $r; else $done[] = $r;
        }
        usort($done, fn($a, $b) => strcmp((string)$b['done_at'], (string)$a['done_at']));
        $today = CrmFinance::today();
        foreach ($open as &$r) $r['urgency'] = CrmProjectQuery::urgency($r, $today);
        return $this->view->render('crm/panel-reminders', [
            'project' => $project, 'open' => $open, 'done' => array_slice($done, 0, self::DONE_REMINDERS),
            'assignees' => $this->panel->assignees($pid), 'meId' => (int)($viewer['id'] ?? 0), 'today' => $today,
        ]);
    }

    /**
     * Stage moves (crm_stage_history, the single source — also covers
     * "entered the pipeline") merged with CRM activity rows, newest first.
     *
     * @return list<array{at:string, actor:string, text:string}>
     */
    private function historyFeed(array $viewer, int $projectId, int $limit): array
    {
        $names = [];
        foreach ($this->stages->listAll() as $s) $names[(int)$s['id']] = (string)$s['name'];
        $rows = [];
        foreach (array_reverse($this->history->listForProject($projectId)) as $h) {
            $to = (string)$h['to_stage_name'];
            $text = $h['from_stage_id'] === null
                ? t('crm.panel.history.entered', ['stage' => $to])
                : t('crm.panel.history.moved', ['from' => $names[(int)$h['from_stage_id']] ?? '—', 'to' => $to]);
            $rows[] = ['at' => (string)$h['created_at'], 'actor' => (string)($h['actor_name'] ?? ''), 'text' => $text];
        }
        $finance = RolePolicy::canSeeCrmFinance($viewer);
        foreach ($this->panel->activity($projectId, $finance, $limit + 2) as $a) {
            if ($a['event'] === 'crm.project_added') continue;
            $rows[] = ['at' => (string)$a['created_at'], 'actor' => (string)($a['actor_name'] ?? ''), 'text' => $this->eventText($a)];
        }
        $ts = fn(string $iso) => (float)(new \DateTimeImmutable($iso))->format('U.u');
        usort($rows, fn($x, $y) => $ts($y['at']) <=> $ts($x['at'])); // stable: equal times keep newest-first source order
        foreach ($rows as &$r) $r['at'] = (new \DateTimeImmutable($r['at']))->format('c');
        return array_slice($rows, 0, $limit + 1); // one extra row tells that there is more
    }

    /** Amounts never reach the text (they live in meta only, D9). */
    private function eventText(array $a): string
    {
        $text = t('activity.' . $a['event']);
        if ($a['event'] === 'crm.updated') {
            $labels = array_map([self::class, 'fieldLabel'], array_keys((array)($a['meta']['changes'] ?? [])));
            return $labels ? $text . ': ' . implode(', ', $labels) : $text;
        }
        if (str_starts_with($a['event'], 'crm.reminder_') || str_starts_with($a['event'], 'crm.finance.payment_')) {
            return $a['summary'] !== '' ? $text . ': ' . $a['summary'] : $text;
        }
        return $text;
    }
}
