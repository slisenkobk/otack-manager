<?php
declare(strict_types=1);
namespace App\Service;

/**
 * A CRM write was refused because one field is invalid. `$field` is the
 * request field (client_id, amount_minor, due_date, name, ...) and `$errorCode`
 * (not `$code`: Exception::$code is taken) a stable machine code (invalid_client, invalid_amount, name_required, ...)
 * whose text lives in `crm.error.<code>`. Still an InvalidArgumentException,
 * so callers that only know the base class keep answering 422.
 */
final class CrmFieldError extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, public readonly string $errorCode, ?string $message = null)
    {
        parent::__construct($message ?? "$field: $errorCode");
    }
}
