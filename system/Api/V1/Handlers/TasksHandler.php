<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers;

use App\Api\V1\Handlers\Tasks\{TaskActions, TaskReads, TaskSerialization, TaskWrites};

/**
 * Tasks API. Split by responsibility into traits under Handlers/Tasks/ —
 * the kernel still dispatches every route to "Tasks" + action, so routes,
 * activity event names and auth behaviour are unchanged.
 */
final class TasksHandler extends BaseHandler
{
    use TaskReads, TaskWrites, TaskActions, TaskSerialization;

    /**
     * Phases owned by the external agent bridge. Kept as a closed set so a
     * typo in an automated client surfaces as 422 instead of silently
     * parking a task in a state nothing will ever pick up.
     */
    private const AGENT_STATES = ['researching', 'awaiting_approval', 'implementing', 'review', 'blocked'];
}
