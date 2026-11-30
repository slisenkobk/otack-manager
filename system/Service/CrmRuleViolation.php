<?php
declare(strict_types=1);
namespace App\Service;

/**
 * A pipeline (CRM) business rule refused a write. `$reason` is a stable
 * machine code the web and API layers map to an HTTP status and a
 * translated message; nothing was written when this is thrown.
 *
 * Codes:
 *   crm_paid_payments — project delete refused: it has received payments
 *                       (D8, archive it instead)
 *   last_lead_stage   — the last stage of phase `lead` can't be deleted or
 *                       moved to another phase
 *   stage_not_empty   — stage delete without a target stage for its cards
 *   invalid_stage     — unknown stage / target equals the deleted stage
 *   forbidden         — the acting user may not do this (finance data for a
 *                       non-admin, reminder outside one's projects) → 403
 */
final class CrmRuleViolation extends \DomainException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
