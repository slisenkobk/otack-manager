<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\ProjectMemberRepository;
use App\Repository\TaskParticipantRepository;

/**
 * Replace-the-set logic for task participants, shared by the web endpoint
 * (TaskParticipantController) and the API v1 task handlers.
 *
 * Rules: ids are ints >= 1, every id must belong to a member of the task's
 * project, the current assignee is dropped silently (they are already on the
 * task as the responsible person), and `task.participants_changed` fires only
 * when the set really changes.
 */
final class TaskParticipants
{
    public const ERR_SHAPE       = 'shape';
    public const ERR_NOT_MEMBERS = 'not_members';

    public function __construct(
        private ProjectMemberRepository $members,
        private TaskParticipantRepository $participants,
        private DomainEvents $domainEvents,
    ) {}

    /**
     * Validate a raw client value against a project.
     *
     * @return array{ids: array<int,int>}|array{error: string, invalid: list<int>}
     */
    public function parse(int $projectId, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return ['error' => self::ERR_SHAPE, 'invalid' => []];
        }
        $ids = [];
        foreach ($raw as $v) {
            $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($n === false) return ['error' => self::ERR_SHAPE, 'invalid' => []];
            $ids[$n] = $n;
        }
        $memberIds = array_map('intval', array_column($this->members->list($projectId), 'id'));
        $invalid = array_values(array_diff($ids, $memberIds));
        if ($invalid) return ['error' => self::ERR_NOT_MEMBERS, 'invalid' => $invalid];
        return ['ids' => $ids];
    }

    /**
     * Write an already validated id set (from parse()) and notify on change.
     *
     * @param array<int,int> $ids
     * @return list<array{user_id:int, name:string, avatar:?string}> the stored set
     */
    public function apply(array $actor, array $task, array $ids): array
    {
        $id = (int)$task['id'];
        unset($ids[(int)($task['assignee_id'] ?? 0)]);

        $before = $this->participants->listForTask($id);
        $diff = $this->participants->set($id, array_values($ids));
        $list = $this->participants->listForTask($id);
        if ($diff['added'] || $diff['removed']) {
            // Names for added/removed ids (removed ones are gone from $list).
            $byId = [];
            foreach (array_merge($before, $list) as $p) $byId[(int)$p['user_id']] = (string)$p['name'];
            $diff['added_names']   = array_map(fn($u) => $byId[$u] ?? ('#' . $u), $diff['added']);
            $diff['removed_names'] = array_map(fn($u) => $byId[$u] ?? ('#' . $u), $diff['removed']);
            $this->domainEvents->taskParticipantsChanged($actor, $task, $list, $diff);
        }
        return $list;
    }

    /**
     * parse() + apply() in one go.
     *
     * @return array{participants: list<array>}|array{error: string, invalid: list<int>}
     */
    public function replace(array $actor, array $task, mixed $raw): array
    {
        $parsed = $this->parse((int)$task['project_id'], $raw);
        if (isset($parsed['error'])) return $parsed;
        return ['participants' => $this->apply($actor, $task, $parsed['ids'])];
    }

    /**
     * Quietly remove one user from the set (they became the assignee). No
     * event: the assignee change itself is what gets announced.
     */
    public function dropUser(int $taskId, int $userId): void
    {
        $current = $this->participants->userIds($taskId);
        if (!in_array($userId, $current, true)) return;
        $this->participants->set($taskId, array_values(array_diff($current, [$userId])));
    }
}
