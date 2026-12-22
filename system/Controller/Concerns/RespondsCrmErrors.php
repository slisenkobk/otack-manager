<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

use App\Http\Response;
use App\Service\CrmFieldError;
use App\Service\CrmRuleViolation;

/**
 * JSON error answers of the CRM controllers: `{error, code[, field]}` with the
 * text from `crm.error.<code>` (falls back to `crm.error.invalid`). Exception
 * messages are English and never reach the UI.
 *
 *   CrmRuleViolation forbidden                                   → 403
 *   CrmRuleViolation last_lead_stage|stage_not_empty|crm_paid_payments|crm_payment_paid → 409
 *   other CrmRuleViolation codes                                 → 422
 *   CrmFieldError                                                → 422 + field
 *   any other InvalidArgumentException                           → 422 code `invalid`
 */
trait RespondsCrmErrors {
    protected function crmError(\Throwable $e): void {
        if ($e instanceof CrmFieldError) {
            $this->crmFail($e->errorCode, 422, $e->field);
        } elseif ($e instanceof CrmRuleViolation) {
            $this->crmFail($e->reason, match ($e->reason) {
                'forbidden' => 403,
                'last_lead_stage', 'stage_not_empty', 'crm_paid_payments', 'crm_payment_paid' => 409,
                default => 422,
            });
        } elseif ($e instanceof \InvalidArgumentException) {
            $this->crmFail('invalid', 422);
        } else {
            throw $e;
        }
    }

    protected function crmForbidden(): void { $this->crmFail('forbidden', 403); }

    protected function crmNotFound(): void { $this->crmFail('not_found', 404); }

    protected function crmFail(string $code, int $status, ?string $field = null): void {
        $payload = ['error' => $this->crmErrorText($code), 'code' => $code];
        if ($field !== null) $payload['field'] = $field;
        $this->crmRespond($payload, $status);
    }

    /** The single output point; tests override it to capture the status. */
    protected function crmRespond(array $payload, int $status): void {
        Response::json($payload, $status);
    }

    /** Static t() calls so the i18n usage test sees every key. */
    private function crmErrorText(string $code): string {
        return match ($code) {
            'forbidden'         => t('crm.error.forbidden'),
            'not_found'         => t('crm.error.not_found'),
            'name_required'     => t('crm.error.name_required'),
            'invalid_phase'     => t('crm.error.invalid_phase'),
            'invalid_color'     => t('crm.error.invalid_color'),
            'invalid_order'     => t('crm.error.invalid_order'),
            'invalid_stage'     => t('crm.error.invalid_stage'),
            'last_lead_stage'   => t('crm.error.last_lead_stage'),
            'stage_not_empty'   => t('crm.error.stage_not_empty'),
            'crm_paid_payments' => t('crm.error.crm_paid_payments'),
            'crm_payment_paid'  => t('crm.error.crm_payment_paid'),
            'invalid_client'    => t('crm.error.invalid_client'),
            'invalid_contact'   => t('crm.error.invalid_contact'),
            'invalid_type'      => t('crm.error.invalid_type'),
            'invalid_owner'     => t('crm.error.invalid_owner'),
            'invalid_currency'  => t('crm.error.invalid_currency'),
            'invalid_amount'    => t('crm.error.invalid_amount'),
            'invalid_date'      => t('crm.error.invalid_date'),
            'paid_date_future'  => t('crm.error.paid_date_future'),
            'invalid_url'       => t('crm.error.invalid_url'),
            'invalid_user'      => t('crm.error.invalid_user'),
            'text_required'     => t('crm.error.text_required'),
            default             => t('crm.error.invalid'),
        };
    }
}
