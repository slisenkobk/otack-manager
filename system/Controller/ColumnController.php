<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\TaskColumnRepository;
use App\Repository\ProjectRepository;
use App\Repository\ProjectMemberRepository;
use App\Service\ColumnRuleViolation;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
use App\View\Renderer;

/** Board columns. Rights are the API's: RolePolicy::canEditProject (admin, or a manager who owns the project). */
final class ColumnController extends BaseController {
    public function __construct(
        Renderer $view,
        ?array $user,
        private TaskColumnRepository $cols,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private EntityLifecycle $lifecycle,
    ) {
        parent::__construct($view, $user);
    }

    /** False = the 404/403 response has been sent. */
    private function canEdit(int $projectId): bool {
        $project = $this->projects->findById($projectId);
        if (!$project) { Response::json(['error' => 'Not found'], 404); return false; }
        if (!RolePolicy::canEditProject($this->user, $project, $this->members)) {
            Response::json(['error' => 'Forbidden'], 403); return false;
        }
        return true;
    }

    /** Error text for a column name/color that can't be stored, null when fine. */
    private static function inputError(?string $name, ?string $color): ?string {
        if ($name === '') return t('columns.error.name_required');
        if ($name !== null && mb_strlen($name) > TaskColumnRepository::NAME_MAX) {
            return t('columns.error.name_too_long', ['max' => TaskColumnRepository::NAME_MAX]);
        }
        if ($color !== null && mb_strlen($color) > TaskColumnRepository::COLOR_MAX) return t('columns.error.color_invalid');
        return null;
    }

    public function create(Request $req, array $params = []): void {
        $data = $req->jsonBody([]);
        $projectId = (int)($data['project_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $color = (string)($data['color'] ?? '#8B7C68');
        if (!$projectId) {
            Response::json(['error' => 'project_id and name required'], 422); return;
        }
        if (!$this->canEdit($projectId)) return;
        if ($err = self::inputError($name, $color)) { Response::json(['error' => $err], 422); return; }
        $id = $this->cols->create($projectId, $name, $color);
        Response::json(['ok' => true, 'column' => ['id' => $id, 'name' => $name, 'color' => $color]]);
    }

    public function update(Request $req, array $params): void {
        $id = (int)$params['id'];
        $col = $this->cols->findById($id);
        if (!$col) { Response::json(['error' => 'Not found'], 404); return; }
        if (!$this->canEdit((int)$col['project_id'])) return;
        $data = $req->jsonBody([]);
        $fields = [];
        if (isset($data['name'])) $fields['name'] = trim((string)$data['name']);
        if (isset($data['color'])) $fields['color'] = (string)$data['color'];
        if (isset($data['position'])) $fields['position'] = (int)$data['position'];
        if ($err = self::inputError($fields['name'] ?? null, $fields['color'] ?? null)) {
            Response::json(['error' => $err], 422); return;
        }
        $this->cols->update($id, $fields);
        Response::json(['ok' => true]);
    }

    public function delete(Request $req, array $params): void {
        $id = (int)$params['id'];
        $col = $this->cols->findById($id);
        if (!$col) { Response::json(['error' => 'Not found'], 404); return; }
        if (!$this->canEdit((int)$col['project_id'])) return;
        $data = $req->jsonBody([]);
        $moveTo = isset($data['move_to']) && $data['move_to'] !== '' ? (int)$data['move_to'] : null;

        // Shared with the API (ColumnsHandler::destroy).
        try {
            $this->lifecycle->deleteColumn($col, $moveTo);
        } catch (ColumnRuleViolation $e) {
            $body = ['error' => match ($e->reason) {
                'last_done'       => t('columns.error.last_done'),
                'last_backlog'    => t('columns.error.last_backlog'),
                'move_to_foreign' => t('columns.error.move_to_foreign'),
                'has_tasks'       => t('columns.error.has_tasks'),
            }, 'code' => $e->reason];
            // kanban-columns.js opens the "move tasks to" modal on this flag.
            if ($e->reason === 'has_tasks') $body['has_tasks'] = true;
            Response::json($body, 422); return;
        }
        Response::json(['ok' => true]);
    }

    public function reorder(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        if (!$this->canEdit($projectId)) return;
        $data = $req->jsonBody([]);
        $orderedIds = array_values(array_map('intval', $data['ids'] ?? []));
        if (!$orderedIds) {
            Response::json(['error' => 'ids[] required'], 422); return;
        }
        $this->cols->reorder($projectId, $orderedIds);
        Response::json(['ok' => true]);
    }
}
