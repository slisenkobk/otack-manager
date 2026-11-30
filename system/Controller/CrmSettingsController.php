<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\CrmProjectTypeRepository;
use App\Repository\CrmStageRepository;
use App\Service\CrmRuleViolation;
use App\Service\RolePolicy;
use App\View\Renderer;

/**
 * Settings → Pipeline tab (admin only, D10): renders the tab body for
 * SettingsController and serves its JSON endpoints under /api/admin/crm/*.
 * Every endpoint answers 403 JSON to non-admins (no exit, so it is testable).
 */
final class CrmSettingsController extends BaseController
{
    public function __construct(
        Renderer $view,
        ?array $user,
        private CrmStageRepository $stages,
        private CrmProjectTypeRepository $types,
    ) {
        parent::__construct($view, $user);
    }

    /** Tab body (HTML) embedded by admin/settings.php; caller already gated on admin. */
    public function renderTab(): string
    {
        $counts = $this->stages->projectCounts();
        $stages = [];
        foreach ($this->stages->listAll() as $st) {
            $st['project_count'] = $counts[(int)$st['id']] ?? 0;
            $stages[] = $st;
        }
        return $this->view->render('crm/settings-tab', [
            'stages' => $stages,
            'types'  => $this->types->listAll(),
            'phases' => self::phaseLabels(),
        ]);
    }

    /** @return array<string,string> phase code → translated label (static t() calls: i18n usage test) */
    public static function phaseLabels(): array
    {
        return [
            'lead'    => t('crm_settings.phase.lead'),
            'active'  => t('crm_settings.phase.active'),
            'won'     => t('crm_settings.phase.won'),
            'lost'    => t('crm_settings.phase.lost'),
            'on_hold' => t('crm_settings.phase.on_hold'),
        ];
    }

    // ── stages ───────────────────────────────────────────────────────────

    public function stageCreate(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $d = $req->jsonBody([]);
        $name = trim((string)($d['name'] ?? ''));
        $phase = $d['phase'] ?? 'lead';
        $color = $d['color'] ?? '#8B7C68';
        if ($name === '') { $this->fail('name_required', 422); return; }
        if (!is_string($phase) || !in_array($phase, CrmStageRepository::PHASES, true)) { $this->fail('invalid_phase', 422); return; }
        if (!is_string($color) || !self::validColor($color)) { $this->fail('invalid_color', 422); return; }
        try {
            $id = $this->stages->create($name, $phase, $color);
        } catch (\InvalidArgumentException $e) { $this->fail('invalid', 422); return; }
        Response::json(['ok' => true, 'stage' => $this->stagePayload($id)]);
    }

    public function stageUpdate(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        if (!$this->stages->findById($id)) { $this->fail('not_found', 404); return; }
        $d = $req->jsonBody([]);
        $fields = [];
        if (array_key_exists('name', $d)) {
            if (!is_string($d['name']) || trim($d['name']) === '') { $this->fail('name_required', 422); return; }
            $fields['name'] = $d['name'];
        }
        if (array_key_exists('phase', $d)) {
            if (!is_string($d['phase']) || !in_array($d['phase'], CrmStageRepository::PHASES, true)) { $this->fail('invalid_phase', 422); return; }
            $fields['phase'] = $d['phase'];
        }
        if (array_key_exists('color', $d)) {
            if (!is_string($d['color']) || !self::validColor($d['color'])) { $this->fail('invalid_color', 422); return; }
            $fields['color'] = $d['color'];
        }
        if (!$fields) { $this->fail('invalid', 422); return; }
        try {
            $this->stages->update($id, $fields);
        } catch (CrmRuleViolation $e) { $this->violation($e); return; }
        catch (\InvalidArgumentException $e) { $this->fail('invalid', 422); return; }
        Response::json(['ok' => true, 'stage' => $this->stagePayload($id)]);
    }

    public function stageReorder(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $ids = $this->orderedIds($req, array_column($this->stages->listAll(), 'id'));
        if ($ids === null) { $this->fail('invalid_order', 422); return; }
        $this->stages->reorder($ids);
        Response::json(['ok' => true]);
    }

    public function stageDelete(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        if (!$this->stages->findById($id)) { $this->fail('not_found', 404); return; }
        $d = $req->jsonBody([]);
        $moveTo = isset($d['move_to']) && $d['move_to'] !== '' ? (int)$d['move_to'] : null;
        try {
            $moved = $this->stages->delete($id, $moveTo, (int)($this->user['id'] ?? 0) ?: null);
        } catch (CrmRuleViolation $e) { $this->violation($e); return; }
        Response::json(['ok' => true, 'moved' => $moved]);
    }

    // ── project types ────────────────────────────────────────────────────

    public function typeCreate(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $name = trim((string)($req->jsonBody([])['name'] ?? ''));
        if ($name === '') { $this->fail('name_required', 422); return; }
        $id = $this->types->create($name);
        Response::json(['ok' => true, 'type' => $this->types->findById($id)]);
    }

    public function typeRename(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        if (!$this->types->findById($id)) { $this->fail('not_found', 404); return; }
        $name = $req->jsonBody([])['name'] ?? '';
        if (!is_string($name) || trim($name) === '') { $this->fail('name_required', 422); return; }
        $this->types->rename($id, $name);
        Response::json(['ok' => true, 'type' => $this->types->findById($id)]);
    }

    public function typeReorder(Request $req, array $params = []): void
    {
        if (!$this->allowed()) return;
        $ids = $this->orderedIds($req, array_column($this->types->listAll(), 'id'));
        if ($ids === null) { $this->fail('invalid_order', 422); return; }
        $this->types->reorder($ids);
        Response::json(['ok' => true]);
    }

    public function typeDelete(Request $req, array $params): void
    {
        if (!$this->allowed()) return;
        $id = (int)$params['id'];
        if (!$this->types->findById($id)) { $this->fail('not_found', 404); return; }
        $this->types->delete($id);
        Response::json(['ok' => true]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function allowed(): bool
    {
        if ($this->user && RolePolicy::canManageCrmSettings($this->user)) return true;
        $this->fail('forbidden', 403);
        return false;
    }

    private function fail(string $code, int $status): void
    {
        $msg = match ($code) {
            'forbidden'       => t('crm_settings.error.forbidden'),
            'not_found'       => t('crm_settings.error.not_found'),
            'name_required'   => t('crm_settings.error.name_required'),
            'invalid_phase'   => t('crm_settings.error.invalid_phase'),
            'invalid_color'   => t('crm_settings.error.invalid_color'),
            'invalid_order'   => t('crm_settings.error.invalid_order'),
            'last_lead_stage' => t('crm_settings.error.last_lead_stage'),
            'stage_not_empty' => t('crm_settings.error.stage_not_empty'),
            'invalid_stage'   => t('crm_settings.error.invalid_stage'),
            default           => t('crm_settings.error.invalid'),
        };
        Response::json(['error' => $msg, 'code' => $code], $status);
    }

    private function violation(CrmRuleViolation $e): void
    {
        match ($e->reason) {
            'last_lead_stage' => $this->fail('last_lead_stage', 409),
            'stage_not_empty' => $this->fail('stage_not_empty', 409),
            'forbidden'       => $this->fail('forbidden', 403),
            default           => $this->fail('invalid_stage', 422),
        };
    }

    /** @return list<int>|null the posted `ids` when they are exactly the existing ids, else null */
    private function orderedIds(Request $req, array $existing): ?array
    {
        $ids = $req->jsonBody([])['ids'] ?? null;
        if (!is_array($ids)) return null;
        $ids = array_map('intval', array_values($ids));
        $have = array_map('intval', $existing);
        sort($have);
        $sorted = $ids;
        sort($sorted);
        return $sorted === $have ? $ids : null;
    }

    private static function validColor(string $c): bool
    {
        return (bool)preg_match('/^#[0-9a-fA-F]{6}$/', $c);
    }

    /** @return array<string,mixed> */
    private function stagePayload(int $id): array
    {
        $st = $this->stages->findById($id) ?? [];
        $st['project_count'] = $this->stages->projectCounts()[$id] ?? 0;
        return $st;
    }
}
