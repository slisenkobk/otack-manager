<?php
declare(strict_types=1);
namespace App\Repository;

use App\Database\TextSearch;

final class UserRepository {
    public function __construct(private \PDO $pdo) {}

    /** @return array<string,mixed>|null */
    public function findByEmail(string $email): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        return $stmt->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function create(string $email, string $hash, string $name): int {
        $this->pdo->beginTransaction();
        try {
            $count = (int)$this->pdo->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'];
            $role   = $count === 0 ? 'admin'    : 'member';
            $status = $count === 0 ? 'approved' : 'pending';
            $stmt = $this->pdo->prepare(
                'INSERT INTO users (email, password_hash, name, role, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $now = iso_now_utc();
            $stmt->execute([$email, $hash, $name, $role, $status, $now]);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function approve(int $id): void {
        $this->pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute(['approved', $id]);
    }

    public function block(int $id): void {
        $this->pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute(['blocked', $id]);
    }

    public function setRole(int $id, string $role): void {
        $this->pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
    }

    public function setTelegramChatId(int $id, ?string $chatId): void {
        $this->pdo->prepare('UPDATE users SET telegram_chat_id = ? WHERE id = ?')->execute([$chatId, $id]);
    }

    public function touchLastLogin(int $id): void {
        $now = iso_now_utc();
        $this->pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([$now, $id]);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array {
        return $this->pdo->query('SELECT * FROM users ORDER BY created_at DESC')->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function listPaged(int $limit, int $offset, string $query = ''): array {
        if ($query !== '') {
            $like = TextSearch::needle($query);
            $stmt = $this->pdo->prepare(
                'SELECT * FROM users WHERE ' . TextSearch::anyLike($this->pdo, ['name', 'email']) . '
                 ORDER BY created_at DESC LIMIT ? OFFSET ?'
            );
            $stmt->execute([$like, $like, $limit, $offset]);
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM users ORDER BY created_at DESC LIMIT ? OFFSET ?');
            $stmt->execute([$limit, $offset]);
        }
        return $stmt->fetchAll();
    }

    /**
     * Insert a wizard-created admin (role=admin, status=approved) directly.
     * Unlike create(), this does not depend on "first ever user" logic —
     * the install wizard may run against a database that has been re-seeded
     * with members but no admin (e.g. after an operator manually deleted the
     * only admin). Returns the new row's id; throws on duplicate email.
     */
    public function createAdmin(string $name, string $email, string $hash): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (email, password_hash, name, role, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $now = iso_now_utc();
        $stmt->execute([$email, $hash, $name, 'admin', 'approved', $now]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Return the earliest approved admin row (by created_at ASC, id ASC as
     * tie-breaker). Used by the install wizard's final summary screen to
     * surface the just-created sign-in email. Returns null when there is no
     * approved admin yet — the InstallGate predicate uses countApprovedAdmins()
     * for the boolean check; this method is the row accessor.
     *
     * @return array<string,mixed>|null
     */
    public function firstApprovedAdmin(): ?array {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM users WHERE role = 'admin' AND status = 'approved'
             ORDER BY created_at ASC, id ASC LIMIT 1"
        );
        $stmt->execute();
        return $stmt->fetch() ?: null;
    }

    /**
     * Count users whose role is 'admin' AND status is 'approved'.
     * Used by InstallGate to decide whether the wizard should fire.
     */
    public function countApprovedAdmins(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'approved'"
        );
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function countAll(string $query = ''): int {
        if ($query !== '') {
            $like = TextSearch::needle($query);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM users WHERE ' . TextSearch::anyLike($this->pdo, ['name', 'email']));
            $stmt->execute([$like, $like]);
            return (int)$stmt->fetch()['c'];
        }
        return (int)$this->pdo->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'];
    }

    public function delete(int $id): void {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    /**
     * True when a foreign key without ON DELETE still points at the user, so
     * the DELETE would fail, or when the user's own content would be lost or
     * orphaned: wiki pages and versions cascade, forms, polls and links have
     * no key. test_user_related_data.php compares this list with the live schema.
     */
    public function hasRelatedData(int $id): bool {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM projects WHERE created_by = ? '
           .'UNION ALL SELECT 1 FROM comments WHERE user_id = ? '
           .'UNION ALL SELECT 1 FROM attachments WHERE uploaded_by = ? '
           .'UNION ALL SELECT 1 FROM tasks WHERE created_by = ? '
           .'UNION ALL SELECT 1 FROM tasks WHERE assignee_id = ? '
           .'UNION ALL SELECT 1 FROM activity_log WHERE actor_id = ? '
           .'UNION ALL SELECT 1 FROM knowledge_pages WHERE author_id = ? '
           .'UNION ALL SELECT 1 FROM knowledge_page_versions WHERE snapshot_by = ? '
           .'UNION ALL SELECT 1 FROM forms WHERE created_by = ? '
           .'UNION ALL SELECT 1 FROM polls WHERE created_by = ? '
           .'UNION ALL SELECT 1 FROM short_links WHERE created_by = ? '
           .'LIMIT 1'
        );
        $stmt->execute(array_fill(0, 11, $id));
        return (bool)$stmt->fetch();
    }

    public function updatePassword(int $id, string $hash): void {
        $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $id]);
    }

    public function updateName(int $id, string $name): void {
        $this->pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $id]);
    }

    public function updateEmail(int $id, string $email): void {
        $this->pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, $id]);
    }

    public function updateAvatar(int $id, ?string $filename): void {
        $this->pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$filename, $id]);
    }

    public function updateLocale(int $id, string $locale): void {
        $this->pdo->prepare('UPDATE users SET locale = ? WHERE id = ?')->execute([$locale, $id]);
    }

    public function updateTheme(int $id, ?string $theme): void {
        $this->pdo->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $id]);
    }
}
