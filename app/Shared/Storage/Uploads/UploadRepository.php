<?php

declare(strict_types=1);

namespace App\Shared\Storage\Uploads;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Storage\Image\ProcessedImage;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/** upload_sessions. Every status change is conditional on the expected current status. */
final class UploadRepository
{
    use Transactional;

    private const COLUMNS = 'u.id, u.public_id, u.user_id, u.session_hash, u.incoming_key, u.expires_at,
        u.storage_driver_id, u.status_id, u.result_key, u.thumb_key, u.width, u.height, u.bytes,
        LOWER(LPAD(CONV(u.phash, 10, 16), 16, \'0\')) AS phash_hex, u.gps_lat, u.gps_lng, u.failed_reason,
        u.declared_bytes, u.declared_mime';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    public function create(
        string $publicId,
        UploadOwner $owner,
        string $incomingKey,
        string $driver,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $now,
        ?int $declaredBytes = null,
        ?string $declaredMime = null,
    ): Upload {
        $this->db()->prepare(
            'INSERT INTO upload_sessions
                (public_id, user_id, session_hash, incoming_key, storage_driver_id, declared_bytes, declared_mime, status_id, expires_at, created_at)
             VALUES (:public_id, :user_id, :session_hash, :incoming_key, :driver_id, :declared_bytes, :declared_mime, :status_id, :expires_at, :created_at)'
        )->execute([
            'declared_bytes' => $declaredBytes,
            'declared_mime' => $declaredMime,
            'public_id' => $publicId,
            'user_id' => $owner->userId,
            'session_hash' => $owner->sessionHash,
            'incoming_key' => $incomingKey,
            'driver_id' => $this->lookups->id(LookupTable::STORAGE_DRIVERS, $driver),
            'status_id' => $this->statusId('pending'),
            'expires_at' => Time::toDb($expiresAt),
            'created_at' => Time::toDb($now),
        ]);

        $upload = $this->find($publicId);
        assert($upload !== null);

        return $upload;
    }

    public function find(string $publicId): ?Upload
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' FROM upload_sessions u WHERE u.public_id = :public_id');
        $stmt->execute(['public_id' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** Uploads by this owner in the window that still hold files and are not attached to a listing. */
    public function countOpen(UploadOwner $owner, DateTimeImmutable $since): int
    {
        $column = $owner->userId !== null ? 'user_id' : 'session_hash';
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) FROM upload_sessions
             WHERE {$column} = :owner AND created_at >= :since AND attached_at IS NULL AND status_id <> :failed"
        );
        $stmt->execute([
            'owner' => $owner->userId ?? $owner->sessionHash,
            'since' => Time::toDb($since),
            'failed' => $this->statusId('failed'),
        ]);

        return (int) $stmt->fetchColumn();
    }

    public function markUploaded(int $id, DateTimeImmutable $now): bool
    {
        return $this->transition($id, ['pending'], 'uploaded', ['uploaded_at' => Time::toDb($now)]);
    }

    public function markProcessing(int $id): bool
    {
        return $this->transition($id, ['uploaded'], 'processing', []);
    }

    public function markReady(int $id, string $resultKey, string $thumbKey, ProcessedImage $image, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE upload_sessions SET status_id = :ready, result_key = :result_key, thumb_key = :thumb_key,
                mime = :mime, bytes = :bytes, width = :width, height = :height,
                phash = CAST(CONV(:phash, 16, 10) AS UNSIGNED),
                gps_lat = :gps_lat, gps_lng = :gps_lng, taken_at = :taken_at, completed_at = :completed_at
             WHERE id = :id AND status_id = :processing'
        );
        $stmt->execute([
            'ready' => $this->statusId('ready'),
            'result_key' => $resultKey,
            'thumb_key' => $thumbKey,
            'mime' => $image->mime(),
            'bytes' => strlen($image->webp),
            'width' => $image->width,
            'height' => $image->height,
            'phash' => $image->phash,
            'gps_lat' => $image->exif->lat === null ? null : number_format($image->exif->lat, 7, '.', ''),
            'gps_lng' => $image->exif->lng === null ? null : number_format($image->exif->lng, 7, '.', ''),
            'taken_at' => $image->exif->takenAt === null ? null : Time::toDb($image->exif->takenAt),
            'completed_at' => Time::toDb($now),
            'id' => $id,
            'processing' => $this->statusId('processing'),
        ]);

        return $stmt->rowCount() > 0;
    }

    public function markFailed(int $id, string $reason): bool
    {
        return $this->transition($id, ['pending', 'uploaded', 'processing'], 'failed', ['failed_reason' => mb_substr($reason, 0, 255)]);
    }

    /** The result was copied into listing_photos; the upload row itself is kept for pruning. */
    public function markAttached(int $id, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE upload_sessions SET attached_at = :now WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'id' => $id]);
    }

    /**
     * Rows whose files should go: never finished and past expiry + grace, failed, or
     * processed but never attached to a listing within $unattachedBefore.
     *
     * @return list<Upload>
     */
    public function prunable(DateTimeImmutable $abandonedBefore, DateTimeImmutable $unattachedBefore, int $limit = 500): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM upload_sessions u
             WHERE u.attached_at IS NULL AND (
                   (u.status_id IN (:pending, :uploaded, :failed) AND u.expires_at < :abandoned)
                OR (u.status_id = :ready AND u.created_at < :unattached)
             )
             ORDER BY u.id LIMIT ' . max(1, min($limit, 5000))
        );
        $stmt->execute([
            'pending' => $this->statusId('pending'),
            'uploaded' => $this->statusId('uploaded'),
            'failed' => $this->statusId('failed'),
            'abandoned' => Time::toDb($abandonedBefore),
            'ready' => $this->statusId('ready'),
            'unattached' => Time::toDb($unattachedBefore),
        ]);

        return array_values(array_map(fn (array $row): Upload => $this->hydrate($row), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function delete(int $id): void
    {
        $this->db()->prepare('DELETE FROM upload_sessions WHERE id = :id')->execute(['id' => $id]);
    }

    /** storage:move: point an upload's files at another driver. */
    public function moveDriver(int $id, string $driver): void
    {
        $this->db()->prepare('UPDATE upload_sessions SET storage_driver_id = :driver WHERE id = :id')
            ->execute(['driver' => $this->lookups->id(LookupTable::STORAGE_DRIVERS, $driver), 'id' => $id]);
    }

    /** @return list<Upload> Ready uploads whose files are on $driver. */
    public function readyOn(string $driver, int $limit = 500): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM upload_sessions u
             WHERE u.status_id = :ready AND u.storage_driver_id = :driver ORDER BY u.id LIMIT ' . max(1, min($limit, 5000))
        );
        $stmt->execute([
            'ready' => $this->statusId('ready'),
            'driver' => $this->lookups->id(LookupTable::STORAGE_DRIVERS, $driver),
        ]);

        return array_values(array_map(fn (array $row): Upload => $this->hydrate($row), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param list<string> $from
     * @param array<string, string> $fields Column names are fixed by callers above, never user input.
     */
    private function transition(int $id, array $from, string $to, array $fields): bool
    {
        $set = 'status_id = :to_status';
        foreach (array_keys($fields) as $column) {
            $set .= ", {$column} = :{$column}";
        }
        $in = [];
        $params = $fields + ['to_status' => $this->statusId($to), 'id' => $id];
        foreach ($from as $i => $code) {
            $in[] = ':from' . $i;
            $params['from' . $i] = $this->statusId($code);
        }

        $stmt = $this->db()->prepare(
            "UPDATE upload_sessions SET {$set} WHERE id = :id AND status_id IN (" . implode(', ', $in) . ')'
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Upload
    {
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $float = static fn (mixed $v): ?float => $v === null ? null : (float) $v;
        $str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return new Upload(
            (int) $row['id'],
            (string) $row['public_id'],
            $int($row['user_id']),
            $str($row['session_hash']),
            (string) $row['incoming_key'],
            $this->lookups->code(LookupTable::STORAGE_DRIVERS, (int) $row['storage_driver_id']),
            $this->lookups->code(LookupTable::UPLOAD_STATUSES, (int) $row['status_id']),
            Time::fromDb((string) $row['expires_at']),
            $str($row['result_key']),
            $str($row['thumb_key']),
            $int($row['width']),
            $int($row['height']),
            $int($row['bytes']),
            $str($row['phash_hex']),
            $float($row['gps_lat']),
            $float($row['gps_lng']),
            $str($row['failed_reason']),
            $int($row['declared_bytes']),
            $str($row['declared_mime']),
        );
    }

    private function statusId(string $code): int
    {
        return $this->lookups->id(LookupTable::UPLOAD_STATUSES, $code);
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
