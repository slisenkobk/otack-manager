<?php
declare(strict_types=1);
namespace App\Controller;

use App\Repository\CrmAnalyticsQuery;
use App\Repository\CrmPaymentRepository;
use App\Repository\CrmStageRepository;
use App\Service\CrmAnalytics;
use App\Service\CrmFinance;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Pipeline analytics view (/crm?view=analytics, C7). Admin only: the page
 * carries money (D9). CrmBoardController::index() answers 403 to everyone
 * else and asks for content(); the body is server-rendered from ?period=.
 */
class CrmAnalyticsController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private CrmAnalyticsQuery $query,
        private CrmStageRepository $stages,
        private CrmPaymentRepository $payments,
    ) {
        parent::__construct($view, $user);
    }

    /** Page body (HTML); '' for anyone who may not see finance. @param array $raw the request's query params */
    public function content(array $raw): string
    {
        $viewer = (array)$this->user;
        if (!RolePolicy::canSeeCrmFinance($viewer)) return '';
        $data = CrmAnalytics::build(
            $this->stages->listAll(), $this->query->history($viewer), $this->query->projects($viewer),
            $this->payments->listAllForFinance($viewer),
            CrmAnalytics::normalizePeriod($raw['period'] ?? null), CrmFinance::today(), \app_timezone(),
        );
        return $this->view->render('crm/analytics', [
            'd'      => $data,
            'locale' => user_locale(),
            'extra'  => array_filter(array_diff_key($raw, ['view' => 1, 'period' => 1, 'new' => 1, 'project' => 1]), 'is_scalar'),
        ]);
    }
}
