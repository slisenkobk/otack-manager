<?php
declare(strict_types=1);

// Shared harness for test_crm_*.php: a migrated temp DB (via _de_setup) with
// one user per role and every CRM repository.

require_once __DIR__ . '/domain_events_helpers.php';

use App\Repository\{CrmClientRepository, CrmContactRepository, CrmPaymentRepository,
    CrmProjectTypeRepository, CrmReminderRepository, CrmStageHistoryRepository, CrmStageRepository,
    ProjectCrmRepository};
use App\Service\{CrmEvents, CrmProjects};

/** @return array<string,mixed> _de_setup() + manager/manager2/employee rows + crm repos */
function _crm_setup(): array
{
    $s = _de_setup();
    $pdo = $s['pdo'];
    $users = $s['services']['users'];
    foreach (['manager' => 'manager', 'manager2' => 'manager', 'employee' => 'employee'] as $key => $role) {
        $id = $users->create($key . '@x', 'h', ucfirst($key));
        $pdo->prepare('UPDATE users SET role = ?, status = ? WHERE id = ?')->execute([$role, 'approved', $id]);
        $s[$key] = $users->findById($id);
    }
    $s['stages']   = new CrmStageRepository($pdo);
    $s['types']    = new CrmProjectTypeRepository($pdo);
    $s['clients']  = new CrmClientRepository($pdo);
    $s['contacts'] = new CrmContactRepository($pdo);
    $s['crm']      = new ProjectCrmRepository($pdo);
    $s['payments'] = $s['services']['crm_payments'];
    $s['reminders']= new CrmReminderRepository($pdo);
    $s['history']  = new CrmStageHistoryRepository($pdo);
    $s['crm_events'] = new CrmEvents($s['services']['activity'] ?? new \App\Repository\ActivityLogRepository($pdo));
    $x = $s['services'];
    $s['crm_projects'] = new CrmProjects($x['projects'], $x['members'], $x['columns'], $s['crm']);
    return $s;
}

/** Seeded stage row by phase (first in board order). */
function _crm_stage(array $s, string $phase): array
{
    foreach ($s['stages']->listAll() as $st) if ($st['phase'] === $phase) return $st;
    throw new RuntimeException("no stage of phase $phase");
}

/** A plain project enrolled into the pipeline; returns its id. */
function _crm_project(array $s, string $name, ?int $stageId = null, array $fields = []): int
{
    $x = $s['services'];
    $pid = $x['projects']->create($name, null, (int)$s['admin']['id']);
    $x['members']->add($pid, (int)$s['admin']['id'], 'owner');
    $s['crm']->enroll($pid, $fields, $stageId, (int)$s['admin']['id']);
    return $pid;
}

/** Statements a migration would run on MySQL, captured instead of executed. */
final class _CrmRecordingPdo extends \PDO
{
    /** @var list<string> */
    public array $sql = [];
    public function __construct() { parent::__construct('sqlite::memory:'); }
    public function exec(string $statement): int|false { $this->sql[] = $statement; return 0; }
}
