<?php

declare(strict_types=1);

namespace App\Shared\Audit;

use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use App\Shared\Support\Time;
use Closure;
use InvalidArgumentException;
use PDO;

/**
 * Writes audit_logs rows. Called inside the caller's transaction, the audit row commits or
 * rolls back with the change it describes. A failed audit write throws: an action that
 * cannot be audited does not happen. The table rejects UPDATE and DELETE (migration 0044).
 *
 * $audit->record('listing.status_changed', 'listing', $publicId, AuditLogger::diff($before, $after), $actor);
 */
final class AuditLogger
{
    private const MAX_CHANGES_BYTES = 16384;

    /** Values never stored, whatever they hold. */
    private const SECRET_KEYS = [
        'password', 'secret', 'token', 'api_key', 'login_code', 'code_hash',
        'totp_secret', 'totp_secret_enc', 'renew_token', 'token_hash', '_token',
    ];

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $action      What happened, dotted: 'user.suspended', 'listing.status_changed'.
     * @param string $entityType  What it happened to: 'user', 'listing'.
     * @param array<string, mixed> $changes Usually AuditLogger::diff(); secrets and contact details are masked.
     */
    public function record(
        string $action,
        string $entityType,
        string|int|null $entityId,
        array $changes = [],
        ?AuditActor $actor = null,
    ): void {
        $row = self::prepare($action, $entityType, $entityId, $changes, $actor ?? AuditActor::system());

        $this->db()->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, ip_hash, user_agent, changes, created_at)
             VALUES (:actor_user_id, :action, :entity_type, :entity_id, :ip_hash, :user_agent, :changes, :created_at)'
        )->execute($row + ['created_at' => Time::toDb($this->clock->now())]);
    }

    /**
     * Validates and cleans a row before it is written. Public for tests.
     *
     * @param array<string, mixed> $changes
     * @return array{actor_user_id: ?int, action: string, entity_type: string, entity_id: ?string, ip_hash: ?string, user_agent: ?string, changes: ?string}
     */
    public static function prepare(string $action, string $entityType, string|int|null $entityId, array $changes, AuditActor $actor): array
    {
        if (strlen($action) > 80 || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $action) !== 1) {
            throw new InvalidArgumentException("Audit action '{$action}' must look like 'entity.verb'.");
        }
        if (strlen($entityType) > 60 || preg_match('/^[a-z][a-z0-9_]*$/', $entityType) !== 1) {
            throw new InvalidArgumentException("Audit entity type '{$entityType}' is not valid.");
        }
        $entityId = $entityId === null ? null : (string) $entityId;
        if ($entityId !== null && strlen($entityId) > 64) {
            throw new InvalidArgumentException('Audit entity id is longer than 64 characters.');
        }

        $json = null;
        if ($changes !== []) {
            $json = json_encode(self::redact($changes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (strlen($json) > self::MAX_CHANGES_BYTES) {
                $json = json_encode(['_truncated' => true, '_bytes' => strlen($json), 'keys' => array_keys($changes)], JSON_THROW_ON_ERROR);
            }
        }

        return [
            'actor_user_id' => $actor->userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'ip_hash' => $actor->ipHash,
            'user_agent' => $actor->userAgent,
            'changes' => $json,
        ];
    }

    /**
     * Fields that differ between two versions of a record.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            if ($from !== $to) {
                $changes[(string) $key] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    /**
     * Masks phones and emails, drops secrets. Keys are matched at any depth.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function redact(array $data, ?string $parentKey = null): array
    {
        foreach ($data as $key => $value) {
            // Inside {"from":…, "to":…} the field name is the parent key.
            $field = is_string($key) && !in_array($key, ['from', 'to'], true) ? strtolower($key) : $parentKey;

            if (is_array($value)) {
                $data[$key] = self::redact($value, $field);
            } elseif ($field !== null && $value !== null) {
                $data[$key] = self::mask($field, $value);
            }
        }

        return $data;
    }

    private static function mask(string $field, mixed $value): mixed
    {
        if (in_array($field, self::SECRET_KEYS, true) || str_ends_with($field, '_secret') || str_ends_with($field, '_token')) {
            return '[redacted]';
        }
        if (str_contains($field, 'phone')) {
            $phone = is_string($value) ? Phone::tryParse($value) : null;

            return $phone?->masked() ?? '[redacted]';
        }
        if (str_contains($field, 'email') && is_string($value) && str_contains($value, '@')) {
            [$local, $domain] = explode('@', $value, 2);

            return mb_substr($local, 0, 1) . '***@' . $domain;
        }

        return $value;
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
