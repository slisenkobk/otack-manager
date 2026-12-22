<?php
declare(strict_types=1);
namespace App\Repository;

final class ProjectRepository {
    public function __construct(private \PDO $pdo) {}

    /** Longest name the column takes (VARCHAR(255) on MySQL); callers answer 422 above it. */
    public const NAME_MAX = 255;
    /** projects.slug is VARCHAR(100): the rest is room for the uniqueness suffix. */
    private const SLUG_BASE_MAX = 90;
    /** Pinned first, then the most recently active. */
    private const LIST_ORDER = '(p.pinned_at IS NULL), p.pinned_at DESC, COALESCE(p.last_activity_at, p.updated_at) DESC';

    public const PALETTE = [
        '#EA580C', '#5A4E3F', '#2563EB', '#CA8A04', '#4D6840',
        '#6D28D9', '#DC2626', '#0891B2', '#9333EA', '#0F766E',
    ];

    public function create(string $name, ?string $description, int $createdBy, ?string $color = null): int {
        // TaskPromotion creates the project inside its own transaction.
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $slug = $this->slugify($name);
            $now = iso_now_utc();
            if (!$color || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $color = self::PALETTE[array_rand(self::PALETTE)];
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO projects (name, slug, description, color, status, created_by, created_at, updated_at, last_activity_at, status_changed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$name, $slug, $description, $color, 'active', $createdBy, $now, $now, $now, $now]);
            $id = (int)$this->pdo->lastInsertId();
            if ($own) $this->pdo->commit();
            return $id;
        } catch (\Throwable $e) { if ($own) $this->pdo->rollBack(); throw $e; }
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM projects WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findBySlug(string $slug): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM projects WHERE slug = ?');
        $stmt->execute([$slug]);
        return $stmt->fetch() ?: null;
    }

    public function update(int $id, array $fields): void {
        $allowed = ['name', 'description', 'status', 'color', 'repo_url', 'default_branch', 'dev_branch', 'dev_url', 'agent_instructions'];
        $set = [];
        $vals = [];
        foreach ($fields as $k => $v) {
            if (!in_array($k, $allowed, true)) continue;
            $set[] = "$k = ?"; $vals[] = $v;
        }
        if (!$set) return;
        $now = iso_now_utc();
        if (array_key_exists('status', $fields)) {
            // A real change only: saving the same status again must not restart
            // the on-hold countdown. First in SET on purpose — MySQL applies
            // assignments left to right, so after `status = ?` the comparison
            // would see the new value.
            array_unshift($set, 'status_changed_at = CASE WHEN status <> ? THEN ? ELSE status_changed_at END');
            array_unshift($vals, $fields['status'], $now);
        }
        array_push($set, 'updated_at = ?', 'last_activity_at = ?');
        array_push($vals, $now, $now, $id);
        $this->pdo->prepare('UPDATE projects SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    /** @return list<array<string,mixed>> */
    public function listForUser(int $userId, bool $isAdmin): array {
        if ($isAdmin) {
            return $this->pdo->query('SELECT * FROM projects p ORDER BY ' . self::LIST_ORDER)->fetchAll();
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.* FROM projects p
             INNER JOIN project_members pm ON pm.project_id = p.id
             WHERE pm.user_id = ?
             ORDER BY ' . self::LIST_ORDER
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    // ─── Spun off from a task (TaskPromotion) ────────────────────────────

    /** @return array<string,mixed>|null */
    public function findBySourceTask(int $taskId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM projects WHERE source_task_id = ?');
        $stmt->execute([$taskId]);
        return $stmt->fetch() ?: null;
    }

    public function setSourceTask(int $id, int $taskId): void {
        $this->pdo->prepare('UPDATE projects SET source_task_id = ? WHERE id = ?')->execute([$taskId, $id]);
    }

    /** The task is gone: the project it became must not link to a 404. */
    public function detachSourceTask(int $taskId): void {
        $this->pdo->prepare('UPDATE projects SET source_task_id = NULL WHERE source_task_id = ?')->execute([$taskId]);
    }

    // ─── Auto-archive of paused projects (ProjectAutoArchive) ────────────

    /** @return list<array<string,mixed>> projects on hold since $cutoff or earlier */
    public function listOnHoldSince(string $cutoff): array {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM projects WHERE status = 'on_hold' AND status_changed_at IS NOT NULL AND status_changed_at <= ? ORDER BY id ASC"
        );
        $stmt->execute([$cutoff]);
        return $stmt->fetchAll();
    }

    /**
     * Archive one project if it is still on hold since $cutoff or earlier.
     * False when it no longer is — another request got there first, or somebody
     * resumed it meanwhile. Not project activity: nobody worked on it.
     */
    public function archiveOnHold(int $id, string $cutoff): bool {
        $now  = iso_now_utc();
        $stmt = $this->pdo->prepare(
            "UPDATE projects SET status = 'archived', status_changed_at = ?, updated_at = ?
             WHERE id = ? AND status = 'on_hold' AND status_changed_at <= ?"
        );
        $stmt->execute([$now, $now, $id, $cutoff]);
        return $stmt->rowCount() === 1;
    }

    public function delete(int $id): void {
        $this->pdo->prepare('DELETE FROM projects WHERE id = ?')->execute([$id]);
    }

    public function setPinned(int $id, bool $pinned): void {
        if ($pinned) {
            $now = iso_now_utc();
            $this->pdo->prepare('UPDATE projects SET pinned_at = ? WHERE id = ?')->execute([$now, $id]);
        } else {
            $this->pdo->prepare('UPDATE projects SET pinned_at = NULL WHERE id = ?')->execute([$id]);
        }
    }

    public function countAllForUser(int $userId, bool $isAdmin, ?string $status = null, string $query = ''): int {
        $where = '';
        $args  = [];
        if ($status !== null) { $where .= ' AND p.status = ?'; $args[] = $status; }
        if ($query !== '')    { $where .= ' AND LOWER(p.name) LIKE ?'; $args[] = '%' . mb_strtolower($query) . '%'; }
        if ($isAdmin) {
            $sql = 'SELECT COUNT(*) AS c FROM projects p WHERE 1=1' . $where;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($args);
        } else {
            $sql = 'SELECT COUNT(*) AS c FROM projects p
                    INNER JOIN project_members pm ON pm.project_id = p.id
                    WHERE pm.user_id = ?' . $where;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([$userId], $args));
        }
        return (int)$stmt->fetch()['c'];
    }

    /** @return list<array<string,mixed>> */
    public function listForUserPaged(int $userId, bool $isAdmin, ?string $status, int $limit, int $offset, string $query = ''): array {
        $where = '';
        $args  = [];
        if ($status !== null) { $where .= ' AND p.status = ?'; $args[] = $status; }
        if ($query !== '')    { $where .= ' AND LOWER(p.name) LIKE ?'; $args[] = '%' . mb_strtolower($query) . '%'; }
        if ($isAdmin) {
            $sql = 'SELECT * FROM projects p WHERE 1=1' . $where . ' ORDER BY ' . self::LIST_ORDER . ' LIMIT ? OFFSET ?';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($args, [$limit, $offset]));
        } else {
            $sql = 'SELECT p.* FROM projects p
                    INNER JOIN project_members pm ON pm.project_id = p.id
                    WHERE pm.user_id = ?' . $where . '
                    ORDER BY ' . self::LIST_ORDER . ' LIMIT ? OFFSET ?';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([$userId], $args, [$limit, $offset]));
        }
        return $stmt->fetchAll();
    }

    public function countOpenForUser(int $userId, bool $isAdmin): int {
        if ($isAdmin) {
            $row = $this->pdo->query("SELECT COUNT(*) AS c FROM projects WHERE status = 'active'")->fetch();
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) AS c FROM projects p
                 INNER JOIN project_members pm ON pm.project_id = p.id
                 WHERE pm.user_id = ? AND p.status = 'active'"
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
        }
        return (int)$row['c'];
    }

    /** @return list<array<string,mixed>> */
    public function recentForUser(int $userId, bool $isAdmin, int $limit = 3): array {
        if ($isAdmin) {
            $stmt = $this->pdo->prepare('SELECT * FROM projects p ORDER BY ' . self::LIST_ORDER . ' LIMIT ?');
            $stmt->execute([$limit]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT p.* FROM projects p
                 INNER JOIN project_members pm ON pm.project_id = p.id
                 WHERE pm.user_id = ?
                 ORDER BY ' . self::LIST_ORDER . ' LIMIT ?'
            );
            $stmt->execute([$userId, $limit]);
        }
        return $stmt->fetchAll();
    }

    public function slugify(string $name): string {
        // Cyrillic -> latin (basic Ukrainian + Russian)
        $tr = [
            'а'=>'a','б'=>'b','в'=>'v','г'=>'h','ґ'=>'g','д'=>'d','е'=>'e','є'=>'ie','ж'=>'zh','з'=>'z',
            'и'=>'y','і'=>'i','ї'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p',
            'р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch',
            'ь'=>'','ю'=>'iu','я'=>'ia','ы'=>'y','э'=>'e','ъ'=>'','ё'=>'e',
        ];
        $lower = mb_strtolower($name, 'UTF-8');
        $lower = strtr($lower, $tr);
        $slug = preg_replace('/[^a-z0-9]+/u', '-', $lower);
        $slug = rtrim(substr(trim($slug, '-'), 0, self::SLUG_BASE_MAX), '-');
        if ($slug === '') $slug = 'project';

        // Uniqueness
        $base = $slug;
        $n = 2;
        while ($this->findBySlug($slug)) {
            $slug = $base . '-' . $n;
            $n++;
        }
        return $slug;
    }
}
