<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\ActivityLogRepository;
use App\Repository\ProjectRepository;
use App\Repository\SettingsRepository;

/**
 * Archives projects that have been on hold (projects.status `on_hold`) for
 * MONTHS months, counted from status_changed_at — any status change, including
 * a return from pause or from the archive, starts the count again.
 *
 * There is no scheduler in the app, so the dashboard and the project list call
 * runIfStale(): at most one pass a day, and a failure never reaches the page.
 * bin/archive-paused-projects.php does the same from cron.
 *
 * Client projects are archived like any other. Only projects.status changes:
 * the pipeline stage, amounts and payments stay as they were, exactly as when
 * somebody archives the project by hand.
 *
 * History: activity_log.actor_id is NOT NULL with a FK to users and there is
 * no "system" user, so the row is filed under the project's creator (always
 * an existing user: projects.created_by has the same FK). The event type
 * `project.auto_archived` marks it as automatic and the feed shows "System"
 * instead of the person (DashboardController::formatActivity).
 */
final class ProjectAutoArchive
{
    public const MONTHS = 6;
    public const EVENT  = 'project.auto_archived';
    /** settings key: unix time of the last pass. */
    public const MARKER = 'projects_auto_archive_at';
    private const INTERVAL = 86400;

    public function __construct(
        private \PDO $db,
        private ProjectRepository $projects,
        private SettingsRepository $settings,
        private ActivityLogRepository $activity,
    ) {}

    /** Once-a-day check for page requests. Returns the number of archived projects. */
    public function runIfStale(?\DateTimeImmutable $now = null): int
    {
        try {
            $now ??= new \DateTimeImmutable('now');
            $last = (int)$this->settings->get(self::MARKER, '0');
            if ($now->getTimestamp() - $last < self::INTERVAL) return 0;
            return $this->run($now);
        } catch (\Throwable $e) {
            Log::error('projects', 'auto-archive failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /** The pass itself. Throws on failure (the CLI runner reports it). */
    public function run(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now');
        // Marked before the work: if the pass keeps failing, it is retried
        // once a day and not on every page view.
        $this->settings->set(self::MARKER, (string)$now->getTimestamp());

        $cutoff = self::cutoff($now);
        $count = 0;
        $failed = null;
        foreach ($this->projects->listOnHoldSince($cutoff) as $p) {
            $this->db->beginTransaction();
            try {
                if ($this->projects->archiveOnHold((int)$p['id'], $cutoff)) {
                    $since = (string)$p['status_changed_at'];
                    $this->activity->log([
                        'event'      => self::EVENT,
                        'actor_id'   => (int)$p['created_by'],
                        'project_id' => (int)$p['id'],
                        'summary'    => 'on hold since ' . substr($since, 0, 10),
                        'meta'       => ['system' => true, 'on_hold_since' => $since, 'months' => self::MONTHS],
                    ]);
                    $count++;
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                // One broken project must not block the ones after it.
                $this->db->rollBack();
                $failed ??= $e;
            }
        }
        if ($failed) throw $failed;
        return $count;
    }

    /**
     * Projects on hold since this moment or earlier are due. PHP overflows
     * month arithmetic (31 Aug − 6 months = 3 Mar), which would archive a few
     * days early; step back to the last day of the shorter month instead.
     */
    public static function cutoff(\DateTimeImmutable $now): string
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $c = $now->modify('-' . self::MONTHS . ' months');
        if ($c->format('j') !== $now->format('j')) $c = $c->modify('last day of previous month');
        return $c->format('Y-m-d\TH:i:s.u\Z');
    }
}
