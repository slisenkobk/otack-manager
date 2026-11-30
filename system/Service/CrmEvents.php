<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\ActivityLogRepository;
use App\Repository\ProjectCrmRepository;

/**
 * activity_log rows for pipeline (CRM) edits other than stage moves — those
 * go through DomainEvents::projectStageChanged (A6, A11). Same contract as
 * DomainEvents: callers persist first, then call the matching method once.
 * Activity only — no EventBus/Telegram events for these.
 *
 * Money (D9): events carrying amounts are named `crm.finance.*`;
 * ActivityLogRepository::recentForUser hides that prefix from non-admins and
 * every crm.* row from users without CRM access (D2); summaries never
 * contain amounts (those live in meta only).
 */
final class CrmEvents
{
    public const FINANCE_PREFIX = 'crm.finance.';

    public function __construct(private ActivityLogRepository $activity) {}

    /** A project entered the pipeline (new client project or an existing one added). */
    public function projectEnrolled(array $actor, int $projectId, array $stage): void
    {
        $this->log($actor, 'crm.project_added', $projectId, (string)$stage['name'], ['stage_id' => (int)$stage['id']]);
    }

    /**
     * CRM fields changed (ProjectCrmRepository::update result). Money fields
     * go to a separate crm.finance.amount_changed row.
     *
     * @param array<string, array{0:mixed, 1:mixed}> $changes
     */
    public function fieldsChanged(array $actor, int $projectId, array $changes): void
    {
        $finance = array_intersect_key($changes, array_flip(ProjectCrmRepository::FINANCE_FIELDS));
        $plain   = array_diff_key($changes, $finance);
        if ($plain) {
            $this->log($actor, 'crm.updated', $projectId, implode(', ', array_keys($plain)), ['changes' => $plain]);
        }
        if ($finance) {
            $this->log($actor, self::FINANCE_PREFIX . 'amount_changed', $projectId, '', ['changes' => $finance]);
        }
    }

    /** @param string $action added | updated | paid | unpaid | deleted */
    public function payment(array $actor, string $action, array $payment): void
    {
        if (!in_array($action, ['added', 'updated', 'paid', 'unpaid', 'deleted'], true)) {
            throw new \InvalidArgumentException("Unknown payment action: $action");
        }
        $this->log($actor, self::FINANCE_PREFIX . 'payment_' . $action, (int)$payment['project_id'], (string)$payment['label'], [
            'payment_id'   => (int)$payment['id'],
            'amount_minor' => (int)$payment['amount_minor'],
            'planned_date' => $payment['planned_date'] ?? null,
            'paid_date'    => $payment['paid_date'] ?? null,
        ]);
    }

    /** @param string $action added | done | reopened | deleted */
    public function reminder(array $actor, string $action, array $reminder): void
    {
        if (!in_array($action, ['added', 'done', 'reopened', 'deleted'], true)) {
            throw new \InvalidArgumentException("Unknown reminder action: $action");
        }
        $this->log($actor, 'crm.reminder_' . $action, (int)$reminder['project_id'], (string)$reminder['text'], [
            'reminder_id' => (int)$reminder['id'],
            'user_id'     => (int)$reminder['user_id'],
            'due_date'    => (string)$reminder['due_date'],
        ]);
    }

    private function log(array $actor, string $event, int $projectId, string $summary, array $meta): void
    {
        $this->activity->log([
            'event'      => $event,
            'actor_id'   => (int)$actor['id'],
            'project_id' => $projectId,
            'summary'    => mb_substr($summary, 0, 200),
            'meta'       => $meta,
        ]);
    }
}
