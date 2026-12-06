<?php

declare(strict_types=1);

namespace App\Shared\Storage\Uploads;

use App\Core\Http\UploadedFile;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Queue\Queue;
use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\Image\ImageProcessor;
use App\Shared\Storage\Image\ImageRejected;
use App\Shared\Storage\StorageKey;
use App\Shared\Storage\StorageManager;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;
use RuntimeException;
use Throwable;

/**
 * Photo uploads (design §7), the same four steps for every driver:
 *   sign      -> an upload session with a random incoming/ key, valid for a few minutes
 *   send file -> local/MySQL: POST to /uploads/{id}/file (S3 later: straight to the bucket)
 *   complete  -> queues ProcessPhoto
 *   process   -> worker re-encodes to WebP under photos/, deletes the incoming file
 * The incoming file is never served: only processed photos/ keys are.
 */
final class UploadService
{
    public const JOB = 'photo.process';

    public function __construct(
        private readonly UploadRepository $repo,
        private readonly StorageManager $storage,
        private readonly ImageProcessor $images,
        private readonly Queue $queue,
        private readonly AuditLogger $audit,
        private readonly PublicId $ids,
        private readonly Clock $clock,
        private readonly int $ttlSeconds = 300,
        private readonly int $maxOpen = 20,
    ) {
    }

    public function sign(UploadOwner $owner): Upload
    {
        $now = $this->clock->now();
        if ($this->repo->countOpen($owner, $now->modify('-24 hours')) >= $this->maxOpen) {
            throw UploadError::tooMany("You have {$this->maxOpen} photos waiting. Add them to a listing or wait a day.");
        }

        return $this->repo->create(
            $this->ids->generate(),
            $owner,
            StorageKey::incoming(),
            $this->storage->default()->driver(),
            $now->modify("+{$this->ttlSeconds} seconds"),
            $now,
        );
    }

    /** Local and MySQL drivers: the file comes through PHP and is checked before it is stored. */
    public function receive(UploadOwner $owner, string $publicId, UploadedFile $file): Upload
    {
        $upload = $this->owned($owner, $publicId);
        if ($upload->status !== 'pending') {
            throw UploadError::conflict('A file was already sent for this upload.');
        }
        if ($this->clock->now() > $upload->expiresAt) {
            throw UploadError::expired();
        }
        if ($file->isTooLarge()) {
            throw UploadError::rejected('The file is too large.');
        }
        if (!$file->isOk()) {
            throw UploadError::rejected('The file did not arrive. Try again.');
        }

        try {
            $info = $this->images->inspect($file->path);
        } catch (ImageRejected $e) {
            $this->reject($upload, $e->getMessage());
            throw UploadError::rejected($e->getMessage());
        }

        $contents = file_get_contents($file->path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read the uploaded file.');
        }

        $storage = $this->storage->driver($upload->driver);
        $storage->put($upload->incomingKey, $contents, $info->mime);

        if (!$this->repo->markUploaded($upload->id, $this->clock->now())) {
            $storage->delete($upload->incomingKey); // lost a race with a parallel request
            throw UploadError::conflict('A file was already sent for this upload.');
        }

        return $this->status($owner, $publicId);
    }

    public function complete(UploadOwner $owner, string $publicId): Upload
    {
        $upload = $this->owned($owner, $publicId);
        if (in_array($upload->status, ['processing', 'ready'], true)) {
            return $upload; // a double-click; nothing to do
        }
        if ($upload->status !== 'uploaded') {
            throw UploadError::conflict('Send the file before completing the upload.');
        }

        $this->repo->transaction(function () use ($upload): void {
            if ($this->repo->markProcessing($upload->id)) {
                $this->queue->push(self::JOB, ['upload' => $upload->publicId], 'default');
            }
        });

        return $this->status($owner, $publicId);
    }

    public function status(UploadOwner $owner, string $publicId): Upload
    {
        return $this->owned($owner, $publicId);
    }

    /** Public URL of a processed file, from the driver that holds it. */
    public function url(Upload $upload, string $key): string
    {
        return $this->storage->driver($upload->driver)->url($key);
    }

    /**
     * Worker step. Re-running is safe: results go to fixed keys and only a 'processing'
     * row moves to 'ready'. A bad image fails for good; a storage error is retried.
     */
    public function process(string $publicId): void
    {
        $upload = $this->repo->find($publicId);
        if ($upload === null || $upload->status !== 'processing') {
            return;
        }

        $storage = $this->storage->driver($upload->driver);
        try {
            $contents = $storage->get($upload->incomingKey);
        } catch (FileNotFound) {
            $this->repo->markFailed($upload->id, 'The uploaded file is missing.');

            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'khimg');
        if ($tmp === false || file_put_contents($tmp, $contents) !== strlen($contents)) {
            throw new RuntimeException('Cannot write a temp file for image processing.');
        }
        unset($contents);

        try {
            $image = $this->images->process($tmp);
        } catch (ImageRejected $e) {
            $this->reject($upload, $e->getMessage());
            $storage->delete($upload->incomingKey);

            return;
        } finally {
            @unlink($tmp);
        }

        $resultKey = StorageKey::photo($upload->publicId);
        $thumbKey = StorageKey::photo($upload->publicId, true);
        $storage->put($resultKey, $image->webp, $image->mime());
        $storage->put($thumbKey, $image->thumb, $image->mime());

        $this->repo->markReady($upload->id, $resultKey, $thumbKey, $image, $this->clock->now());
        $storage->delete($upload->incomingKey);
    }

    /**
     * Deletes files and rows of abandoned, failed and never-attached uploads.
     *
     * @return array{deleted: int, errors: int}
     */
    public function prune(int $graceSeconds = 3600, int $unattachedDays = 2): array
    {
        $now = $this->clock->now();
        $deleted = 0;
        $errors = 0;

        foreach ($this->repo->prunable($now->modify("-{$graceSeconds} seconds"), $now->modify("-{$unattachedDays} days")) as $upload) {
            try {
                $storage = $this->storage->driver($upload->driver);
                foreach ([$upload->incomingKey, $upload->resultKey, $upload->thumbKey] as $key) {
                    if ($key !== null) {
                        $storage->delete($key);
                    }
                }
                $this->repo->delete($upload->id);
                $deleted++;
            } catch (Throwable) {
                $errors++;
            }
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    private function owned(UploadOwner $owner, string $publicId): Upload
    {
        $upload = PublicId::isValid($publicId) ? $this->repo->find($publicId) : null;

        // Someone else's upload looks exactly like a missing one.
        if ($upload === null || !$owner->owns($upload->userId, $upload->sessionHash)) {
            throw UploadError::notFound();
        }

        return $upload;
    }

    /** Rejected files are audited: repeated rejections from one account are worth a look. */
    private function reject(Upload $upload, string $reason): void
    {
        $this->repo->markFailed($upload->id, $reason);
        $this->audit->record('upload.rejected', 'upload', $upload->publicId, ['reason' => $reason], new AuditActor($upload->userId, null, 'system:uploads'));
    }
}
