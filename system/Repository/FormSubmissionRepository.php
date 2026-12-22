<?php
declare(strict_types=1);
namespace App\Repository;

use App\Database\TextSearch;

final class FormSubmissionRepository
{
    public const STATUSES = ['new', 'in_progress', 'rejected', 'done', 'converted_task', 'converted_project'];

    public function __construct(private \PDO $pdo) {}

    public function create(int $formId, array $data, array $footer, ?string $remoteIp = null): int {
        $now = iso_now_utc();
        $stmt = $this->pdo->prepare(
            'INSERT INTO form_submissions (form_id, data_json, footer_json, status, remote_ip, created_at, updated_at)
             VALUES (?, ?, ?, "new", ?, ?, ?)'
        );
        $stmt->execute([
            $formId,
            json_encode($data, JSON_UNESCAPED_UNICODE),
            json_encode($footer, JSON_UNESCAPED_UNICODE),
            $remoteIp,
            $now,
            $now,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Count submissions from a given IP within the last $windowSeconds.
     * Used by PublicFormController to throttle anonymous spam.
     */
    public function countRecentByIp(string $remoteIp, int $windowSeconds): int {
        $since = (new \DateTimeImmutable('-' . max(1, $windowSeconds) . ' seconds'))
            ->format('Y-m-d\TH:i:s.u\Z');
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM form_submissions WHERE remote_ip = ? AND created_at >= ?'
        );
        $stmt->execute([$remoteIp, $since]);
        return (int)$stmt->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM form_submissions WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Submissions newest first, filtered by form_id, status and a free-text
     * query. The query searches the submission JSON (what was typed in) and
     * the form title, ignoring case for Cyrillic too.
     *
     * $ownerId limits the result to forms that user created — what a manager
     * may open (FormDataController::canManage); null = every form (admin).
     *
     * $beforeId is the API cursor: only rows with a smaller id.
     *
     * @return list<array<string,mixed>>
     */
    public function listAll(
        ?int $formId = null, ?string $status = null, string $query = '',
        ?int $ownerId = null, ?int $limit = null, int $offset = 0, ?int $beforeId = null
    ): array {
        [$where, $args] = $this->filterSql($formId, $status, $query, $ownerId);
        if ($beforeId !== null) { $where .= ' AND s.id < ?'; $args[] = $beforeId; }
        $sql = 'SELECT s.*, f.title AS form_title, f.hash AS form_hash
                FROM form_submissions s
                INNER JOIN forms f ON f.id = s.form_id
                WHERE ' . $where . ' ORDER BY s.created_at DESC, s.id DESC';
        if ($limit !== null) {
            $sql .= ' LIMIT ? OFFSET ?';
            array_push($args, $limit, $offset);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** Total for listAll() with the same filters. */
    public function countAll(?int $formId = null, ?string $status = null, string $query = '', ?int $ownerId = null): int {
        [$where, $args] = $this->filterSql($formId, $status, $query, $ownerId);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM form_submissions s INNER JOIN forms f ON f.id = s.form_id WHERE ' . $where
        );
        $stmt->execute($args);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{0:string, 1:list<int|string>} */
    private function filterSql(?int $formId, ?string $status, string $query, ?int $ownerId): array {
        $sql  = '1=1';
        $args = [];
        if ($ownerId !== null) { $sql .= ' AND f.created_by = ?'; $args[] = $ownerId; }
        if ($formId !== null) { $sql .= ' AND s.form_id = ?'; $args[] = $formId; }
        if ($status !== null && $status !== '') { $sql .= ' AND s.status = ?'; $args[] = $status; }
        if ($query !== '') {
            // CAST: data_json is a JSON column on MySQL, LOWER() needs a string.
            $sql .= ' AND ' . TextSearch::anyLike($this->pdo, ['CAST(s.data_json AS CHAR)', 'f.title']);
            array_push($args, TextSearch::needle($query), TextSearch::needle($query));
        }
        return [$sql, $args];
    }

    public function setStatus(int $id, string $status, ?int $taskId = null, ?int $projectId = null): void {
        if (!in_array($status, self::STATUSES, true)) return;
        $now = iso_now_utc();
        if ($taskId !== null || $projectId !== null) {
            $this->pdo->prepare(
                'UPDATE form_submissions SET status = ?, converted_task_id = ?, converted_project_id = ?, updated_at = ? WHERE id = ?'
            )->execute([$status, $taskId, $projectId, $now, $id]);
        } else {
            $this->pdo->prepare('UPDATE form_submissions SET status = ?, updated_at = ? WHERE id = ?')
                ->execute([$status, $now, $id]);
        }
    }

    public function delete(int $id): void {
        $this->pdo->prepare('DELETE FROM form_submissions WHERE id = ?')->execute([$id]);
    }

    /**
     * Detach any submissions converted into the given project/task. Resets
     * their status back to 'new' so the user can re-convert them.
     */
    public function detachConverted(string $kind, int $entityId): int {
        // Hard-coded column literals via match — no $col interpolation, no
        // chance a future $kind value introduces SQL injection.
        [$sqlUpdate, $sqlWhere] = match ($kind) {
            'project' => ['converted_project_id = NULL', 'converted_project_id = ?'],
            'task'    => ['converted_task_id    = NULL', 'converted_task_id    = ?'],
            default   => [null, null],
        };
        if ($sqlUpdate === null) return 0;
        $now = iso_now_utc();
        $stmt = $this->pdo->prepare(
            "UPDATE form_submissions
                SET $sqlUpdate, status = 'new', updated_at = ?
              WHERE $sqlWhere"
        );
        $stmt->execute([$now, $entityId]);
        return (int)$stmt->rowCount();
    }

    /**
     * @param ?int $ownerId see listAll()
     * @return array<string,int>
     */
    public function countByStatus(?int $ownerId = null): array {
        [$where, $args] = $this->filterSql(null, null, '', $ownerId);
        $stmt = $this->pdo->prepare(
            'SELECT s.status, COUNT(*) AS c FROM form_submissions s
             INNER JOIN forms f ON f.id = s.form_id WHERE ' . $where . ' GROUP BY s.status'
        );
        $stmt->execute($args);
        $out = [];
        foreach ($stmt->fetchAll() as $r) { $out[$r['status']] = (int)$r['c']; }
        return $out;
    }

    /**
     * Brand-new submissions awaiting first triage — status 'new' only. As
     * soon as an admin moves a lead into 'in_progress' (or converts/closes
     * it) it's being handled, so it drops off the sidebar badge: the badge
     * answers "how many untouched leads are there?", not "how many are open".
     *
     * @param ?int $ownerId see listAll()
     */
    public function countNew(?int $ownerId = null): int {
        return $this->countAll(null, 'new', '', $ownerId);
    }
}
