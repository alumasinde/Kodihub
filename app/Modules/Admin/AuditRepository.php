<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use Closure;
use PDO;

/**
 * Reads audit_logs for the back office (design §8 audit: append-only, so there
 * are no writes here). Rows come back with the actor's name joined on and the
 * JSON changes decoded for the template.
 */
final class AuditRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    /**
     * Newest first. Filters: 'action' (substring), 'entity_type', 'entity_id'
     * (exact) and 'actor' (name fragment, or a numeric user id).
     *
     * @param array{action?: string, entity_type?: string, entity_id?: string, actor?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function browse(array $filters, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $params = [];

        foreach (['action' => 'al.action LIKE :action', 'entity_type' => 'al.entity_type = :entity_type', 'entity_id' => 'al.entity_id = :entity_id'] as $key => $clause) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $where[] = $clause;
                $params[$key] = $key === 'action' ? '%' . $value . '%' : $value;
            }
        }
        $actor = trim((string) ($filters['actor'] ?? ''));
        if ($actor !== '') {
            $where[] = ctype_digit($actor)
                ? 'al.actor_user_id = :actor_id'
                : "CONCAT(COALESCE(au.first_name, ''), ' ', COALESCE(au.last_name, '')) LIKE :actor";
            $params[ctype_digit($actor) ? 'actor_id' : 'actor'] = ctype_digit($actor) ? (int) $actor : '%' . $actor . '%';
        }

        $from = 'FROM audit_logs al LEFT JOIN users au ON au.id = al.actor_user_id';
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $count = $this->db()->prepare('SELECT COUNT(*) ' . $from . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $page = max(1, $page);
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
     * Everything an account did plus everything done to it.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, int $limit = 30): array
    {
        $stmt = $this->db()->prepare(
            'SELECT al.id, al.actor_user_id, al.action, al.entity_type, al.entity_id,
                    al.ip_hash, al.user_agent, al.changes, al.created_at,
                    au.first_name AS actor_first, au.last_name AS actor_last
             FROM audit_logs al LEFT JOIN users au ON au.id = al.actor_user_id
             WHERE (al.entity_type = \'user\' AND al.entity_id = :uid) OR al.actor_user_id = :uid2
             ORDER BY al.id DESC LIMIT ' . max(1, min($limit, 100))
        );
        $stmt->execute(['uid' => (string) $userId, 'uid2' => $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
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
