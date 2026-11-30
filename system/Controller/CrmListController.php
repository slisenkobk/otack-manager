<?php
declare(strict_types=1);
namespace App\Controller;

use App\Repository\CrmProjectListQuery;
use App\Repository\CrmProjectTypeRepository;
use App\Repository\CrmStageRepository;
use App\Repository\UserRepository;
use App\Service\CrmFinanceStrip;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Pipeline list view (/crm?view=list, C6): the same page as the board, the
 * table body rendered on the server from the URL (filters, sort, page).
 * CrmBoardController::index() asks for content(); admin and manager only
 * (D2), money for admins only (D9).
 */
class CrmListController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private CrmProjectListQuery $query,
        private CrmStageRepository $stages,
        private CrmProjectTypeRepository $types,
        private UserRepository $users,
        private CrmFinanceStrip $strip,
    ) {
        parent::__construct($view, $user);
    }

    /** List page body (HTML) for the current viewer; $raw = the request's query params. */
    public function content(array $raw): string
    {
        $viewer = (array)$this->user;
        if (!RolePolicy::canUseCrm($viewer)) return '';
        $f = CrmProjectListQuery::normalize($viewer, $raw);
        $per = CrmProjectListQuery::PER_PAGE;
        $res = $this->query->listPage($viewer, $f, $f['sort'], $f['dir'], $per, ($f['page'] - 1) * $per);
        $pages = max(1, (int)ceil($res['total'] / $per));
        if ($f['page'] > $pages && $res['total'] > 0) { // page past the end → last page
            $f['page'] = $pages;
            $res = $this->query->listPage($viewer, $f, $f['sort'], $f['dir'], $per, ($pages - 1) * $per);
        }
        $extra = array_diff_key($raw, array_flip(['q', 'owner', 'type', 'stage', 'pay', 'deadline', 'sort', 'dir', 'page', 'view']));
        return $this->view->render('crm/list', [
            'rows'    => $res['rows'],
            'total'   => $res['total'],
            'f'       => $f,
            'pages'   => $pages,
            'active'  => CrmProjectListQuery::activeCount($f),
            'money'   => RolePolicy::canSeeCrmFinance($viewer),
            'strip'   => $this->strip->build($viewer),
            'locale'  => user_locale(),
            'stages'  => $this->stages->listAll(),
            'types'   => $this->types->listAll(),
            'owners'  => $this->ownerChoices(),
            'extra'   => array_filter($extra, 'is_scalar'),
        ]);
    }

    /** Approved admins and managers, by name. */
    private function ownerChoices(): array
    {
        $out = [];
        foreach ($this->users->listAll() as $u) {
            if (($u['status'] ?? '') !== 'approved' || !in_array($u['role'] ?? '', ['admin', 'manager'], true)) continue;
            $out[] = ['id' => (int)$u['id'], 'name' => (string)$u['name']];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }
}
