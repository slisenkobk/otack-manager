<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\CrmPaymentRepository;
use App\Repository\ProjectCrmRepository;

/**
 * Data of the finance strip above the pipeline (A4): CrmFinance::summary over
 * the finance reads. Admin only (D9) — for anyone else build() returns null,
 * so nothing is read and nothing reaches the view.
 */
final class CrmFinanceStrip
{
    public function __construct(private ProjectCrmRepository $projects, private CrmPaymentRepository $payments) {}

    /** @return array<string,mixed>|null CrmFinance::summary() shape */
    public function build(array $viewer, ?string $today = null): ?array
    {
        if (!RolePolicy::canSeeCrmFinance($viewer)) return null;
        return CrmFinance::summary(
            $this->projects->listForFinance($viewer),
            $this->payments->listAllForFinance($viewer),
            $today ?? CrmFinance::today()
        );
    }
}
