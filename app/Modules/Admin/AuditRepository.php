<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Shared\Support\Like;
use Closure;
use PDO;

/**
 * Reads audit_logs for the back office (design §8 audit: append-only, so there
 * are no writes here). Rows come back with the actor's name joined on and the
 * JSON changes decoded for the template.
 */
final class AuditRepository
{
    public const MAX_PAGE = 1000;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    /**
     * Newest first. Filters: 'action' (substring), 'entity_type', 'entity_id'
     * (exact), 'actor' (name fragment, or a numeric user id) and 'user' (a
     * public id: by or about that account).
     *
     * @param array{action?: string, entity_type?: string, entity_id?: string, actor?: string, user?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function browse(array $filters, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $params = [];

        // A user is audited by public id (sign-ins) or numeric id (older writers): a
        // public id in the filter matches both.
        $entityId = 'al.entity_id IN (:entity_id, :entity_pid)';
        foreach (['action' => 'al.action LIKE :action', 'entity_type' => 'al.entity_type = :entity_type', 'entity_id' => $entityId] as $key => $clause) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $where[] = $clause;
                $params[$key] = $key === 'action' ? Like::contains($value) : mb_substr($value, 0, 100);
                if ($key === 'entity_id') {
                    $params['entity_pid'] = $this->userIdFor($params[$key]) ?? $params[$key];
                }
            }
        }
        // 'user' (a public id): everything the account did plus everything done to it.
        $person = trim((string) ($filters['user'] ?? ''));
        if ($person !== '') {
            $id = $this->userIdFor($person);
            $where[] = "((al.entity_type = 'user' AND al.entity_id IN (:user_pid, :user_id)) OR al.actor_user_id = :user_actor)";
            $params['user_pid'] = $person;
            $params['user_id'] = $id ?? '';
            $params['user_actor'] = $id === null ? 0 : (int) $id;
        }
        $actor = trim((string) ($filters['actor'] ?? ''));
        if ($actor !== '' && ctype_digit($actor) && strlen($actor) <= 18) {
            $where[] = 'al.actor_user_id = :actor_id';
            $params['actor_id'] = (int) $actor;
        } elseif ($actor !== '') {
            $where[] = "CONCAT(COALESCE(au.first_name, ''), ' ', COALESCE(au.last_name, '')) LIKE :actor";
            $params['actor'] = Like::contains($actor);
        }

        $from = 'FROM audit_logs al LEFT JOIN users au ON au.id = al.actor_user_id';
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $count = $this->db()->prepare('SELECT COUNT(*) ' . $from . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $page = max(1, min($page, self::MAX_PAGE));
        $perPage = max(1, min($perPage, 200));
        $stmt = $this->db()->prepare(
            'SELECT al.id, al.actor_user_id, al.action, al.entity_type, al.entity_id,
                    al.ip_hash, al.user_agent, al.changes, al.created_at,
                    au.first_name AS actor_first, au.last_name AS actor_last
             ' . $from . $whereSql . '
             ORDER BY al.id DESC
             LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage)
        );
        $stmt->execute($params);

        return ['rows' => array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC))), 'total' => $total];
    }

    /**
     * Everything an account did plus everything done to it. Audit rows name a
     * user by public id (sign-ins, credentials, roles) or by numeric id, so
     * both are matched.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, string $publicId, int $limit = 30): array
    {
        $stmt = $this->db()->prepare(
            'SELECT al.id, al.actor_user_id, al.action, al.entity_type, al.entity_id,
                    al.ip_hash, al.user_agent, al.changes, al.created_at,
                    au.first_name AS actor_first, au.last_name AS actor_last
             FROM audit_logs al LEFT JOIN users au ON au.id = al.actor_user_id
             WHERE (al.entity_type = \'user\' AND al.entity_id IN (:uid, :pid)) OR al.actor_user_id = :uid2
             ORDER BY al.id DESC LIMIT ' . max(1, min($limit, 100))
        );
        $stmt->execute(['uid' => (string) $userId, 'pid' => $publicId, 'uid2' => $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** The numeric id (as audit rows store it) of the user with this public id. */
    private function userIdFor(string $publicId): ?string
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/', $publicId) !== 1) {
            return null;
        }
        $stmt = $this->db()->prepare('SELECT id FROM users WHERE public_id = :pid');
        $stmt->execute(['pid' => $publicId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    /** @return list<string> Entity types seen so far, for the filter select. */
    public function entityTypes(): array
    {
        $stmt = $this->db()->prepare('SELECT DISTINCT entity_type FROM audit_logs ORDER BY entity_type');
        $stmt->execute();

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $changes = [];
        if (is_string($row['changes']) && $row['changes'] !== '') {
            $decoded = json_decode($row['changes'], true);
            $changes = is_array($decoded) ? $decoded : [];
        }
        $row['changes'] = $changes;
        $row['actor_name'] = trim(((string) ($row['actor_first'] ?? '')) . ' ' . ((string) ($row['actor_last'] ?? '')));

        return $row;
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
