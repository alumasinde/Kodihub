<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Like;
use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;
use PDOStatement;

/**
 * Back-office reads: dashboard counters and the user search the admin pages run.
 * Writes (suspend, roles) live in UserRepository/AdminService — this class only queries.
 */
final class AdminRepository
{
    /** Deep pages cost a full scan for nothing: nobody reads page 10,000. */
    public const MAX_PAGE = 1000;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    /**
     * Counters for the admin landing page. 'live' listings come from
     * ListingRepository::liveCount — same definition as the public map.
     *
     * @return array{pending_review: int, open_flags: int, disputed: int, suspended: int,
     *               signups_7d: int, open_reports: int}
     */
    public function counts(DateTimeImmutable $cutoff): array
    {
        $db = $this->db();
        $signups = $db->prepare('SELECT COUNT(*) FROM users WHERE created_at >= :cutoff AND deleted_at IS NULL');
        $signups->execute(['cutoff' => Time::toDb($cutoff)]);

        return [
            'pending_review' => $this->listingsWithStatus($db, 'pending_review'),
            'open_flags' => self::count($db->query('SELECT COUNT(*) FROM moderation_flags WHERE resolved_at IS NULL')),
            'disputed' => $this->listingsWithStatus($db, 'disputed'),
            'suspended' => self::count($db->query('SELECT COUNT(*) FROM users WHERE suspended_at IS NOT NULL AND deleted_at IS NULL')),
            'signups_7d' => (int) $signups->fetchColumn(),
            'open_reports' => self::count($db->query('SELECT COUNT(*) FROM reports WHERE resolved_at IS NULL')),
        ];
    }

    private function listingsWithStatus(PDO $db, string $code): int
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM listings l JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE s.code = :code AND l.deleted_at IS NULL'
        );
        $stmt->execute(['code' => $code]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Accounts, newest first. $q matches a phone fragment or a name fragment;
     * $role is a role code; $status is one of suspended|probation|trusted.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function searchUsers(?string $q, ?string $role, ?string $status, int $page, int $perPage): array
    {
        $where = ['u.deleted_at IS NULL'];
        $params = [];

        $q = $q === null ? null : trim($q);
        if ($q !== null && $q !== '') {
            $where[] = '(u.phone_e164 LIKE :q OR CONCAT(u.first_name, \' \', u.last_name) LIKE :q2 OR u.email LIKE :q3)';
            $params['q'] = $params['q2'] = $params['q3'] = Like::contains($q);
        }
        if ($role !== null && $role !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                        WHERE ur.user_id = u.id AND r.code = :role)';
            $params['role'] = $role;
        }
        if ($status === 'suspended') {
            $where[] = 'u.suspended_at IS NOT NULL';
        } elseif ($status === 'probation') {
            // Probation matches the posting rule: trusted at 3 approved listings.
            $where[] = 'u.suspended_at IS NULL AND u.trust_score < 3';
        } elseif ($status === 'trusted') {
            $where[] = 'u.trust_score >= 3';
        }

        $from = 'FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id';
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $count = $this->db()->prepare('SELECT COUNT(DISTINCT u.id) ' . $from . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $page = max(1, min($page, self::MAX_PAGE));
        $stmt = $this->db()->prepare(
            'SELECT u.id, u.public_id, u.first_name, u.last_name, u.phone_e164, u.email,
                    u.trust_score, u.suspended_at, u.created_at,
                    u.phone_verified_at IS NOT NULL AS verified, u.totp_secret_enc IS NOT NULL AS totp,
                    GROUP_CONCAT(r.code ORDER BY r.sort_order SEPARATOR \',\') AS role_codes
             ' . $from . $whereSql . '
             GROUP BY u.id
             ORDER BY u.id DESC
             LIMIT ' . max(1, min($perPage, 200)) . ' OFFSET ' . (($page - 1) * max(1, min($perPage, 200)))
        );
        $stmt->execute($params);

        return ['rows' => array_values($stmt->fetchAll(PDO::FETCH_ASSOC)), 'total' => $total];
    }

    private static function count(PDOStatement|false $stmt): int
    {
        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * Recent listings an account posted, for the detail page.
     *
     * @return list<array<string, mixed>>
     */
    public function userListings(int $userId, int $limit = 10): array
    {
        $stmt = $this->db()->prepare(
            'SELECT l.public_id, c.label AS category, b.name AS building, s.code AS status,
                    l.rent, l.created_at
             FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             JOIN ' . LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
             JOIN buildings b ON b.id = l.building_id
             WHERE l.posted_by = :user AND l.deleted_at IS NULL
             ORDER BY l.id DESC LIMIT ' . max(1, min($limit, 50))
        );
        $stmt->execute(['user' => $userId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * What an account touches: buildings it caretakes, listings by status,
     * unresolved flags and reports against those listings.
     *
     * @return array{buildings: int, listings: array<string, int>, open_flags: int, open_reports: int}
     */
    public function userSummary(int $userId): array
    {
        $db = $this->db();

        $listings = [];
        $stmt = $db->prepare(
            'SELECT s.code, COUNT(*) AS n FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE l.posted_by = :user AND l.deleted_at IS NULL GROUP BY s.code'
        );
        $stmt->execute(['user' => $userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $listings[(string) $row['code']] = (int) $row['n'];
        }

        $flags = $db->prepare(
            'SELECT COUNT(*) FROM moderation_flags f JOIN listings l ON l.id = f.listing_id
             WHERE l.posted_by = :user AND f.resolved_at IS NULL AND l.deleted_at IS NULL'
        );
        $flags->execute(['user' => $userId]);
        $reports = $db->prepare(
            'SELECT COUNT(*) FROM reports r JOIN listings l ON l.id = r.listing_id
             WHERE l.posted_by = :user AND r.resolved_at IS NULL AND l.deleted_at IS NULL'
        );
        $reports->execute(['user' => $userId]);
        $buildings = $db->prepare('SELECT COUNT(*) FROM buildings WHERE caretaker_user_id = :user AND deleted_at IS NULL');
        $buildings->execute(['user' => $userId]);

        return [
            'buildings' => (int) $buildings->fetchColumn(),
            'listings' => $listings,
            'open_flags' => (int) $flags->fetchColumn(),
            'open_reports' => (int) $reports->fetchColumn(),
        ];
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
