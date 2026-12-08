<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\UploadedFile;
use App\Shared\Storage\Image\ImageProcessor;
use App\Shared\Storage\LocalStorage;
use App\Shared\Storage\MysqlStorage;
use App\Shared\Storage\Storage;
use App\Shared\Storage\StorageManager;
use App\Shared\Storage\Uploads\UploadError;
use App\Shared\Storage\Uploads\UploadOwner;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Storage\Uploads\UploadService;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\PublicId;
use App\Tests\Fakes\ExifJpeg;
use App\Tests\Fakes\FakeDirectStorage;
use PDO;

/** Database work is rolled back; files go to a temp directory that is removed afterwards. */
final class UploadsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private PDO $pdo;
    private FrozenClock $clock;
    private string $root;
    private UploadRepository $repo;
    private LocalStorage $local;
    private UploadOwner $owner;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->pdo = $this->db();
        $this->pdo->beginTransaction();
        $this->clock = new FrozenClock('2026-12-06 09:00:00');
        $this->root = sys_get_temp_dir() . '/kh-uploads-' . bin2hex(random_bytes(4));
        $this->local = new LocalStorage($this->root);
        $this->repo = new UploadRepository($this->pdo, $this->lookups($this->pdo));
        $this->owner = UploadOwner::session(hash('sha256', random_bytes(8)));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        if (isset($this->root) && is_dir($this->root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->root);
        }
    }

    private function service(?Storage $storage = null, int $maxOpen = 20): UploadService
    {
        $storage ??= $this->local;

        return new UploadService(
            $this->repo,
            new StorageManager([$storage->driver() => static fn (): Storage => $storage], $storage->driver()),
            new ImageProcessor(),
            $this->queue($this->pdo, $this->clock),
            $this->audit($this->pdo, $this->clock),
            new PublicId($this->clock),
            $this->clock,
            300,
            $maxOpen,
        );
    }

    private function file(string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'khup');
        file_put_contents($path, $bytes);
        $this->tmp[] = $path;

        return new UploadedFile($path, strlen($bytes));
    }

    private function expectUploadError(int $status, callable $step): void
    {
        try {
            $step();
            self::fail("expected HTTP {$status}");
        } catch (UploadError $e) {
            self::assertSame($status, $e->status);
        }
    }

    public function testFullFlowProducesCleanWebpAndKeepsGps(): void
    {
        $service = $this->service();
        $upload = $service->sign($this->owner);
        self::assertSame('pending', $upload->status);
        self::assertSame('local', $upload->driver);
        self::assertStringStartsWith('incoming/', $upload->incomingKey);

        $service->receive($this->owner, $upload->publicId, $this->file(ExifJpeg::make(1600, 1200, ['lat' => -1.2085, 'lng' => 36.788])));
        self::assertTrue($this->local->has($upload->incomingKey));

        self::assertSame('processing', $service->complete($this->owner, $upload->publicId)->status);
        self::assertSame('processing', $service->complete($this->owner, $upload->publicId)->status, 'double-click is harmless');
        $job = $this->lastJob($this->pdo);
        self::assertSame(['photo.process', ['upload' => $upload->publicId]], [$job->name, $job->data]);

        $service->process($upload->publicId);
        $service->process($upload->publicId);

        $done = $service->status($this->owner, $upload->publicId);
        self::assertSame('ready', $done->status);
        self::assertSame([1280, 960], [$done->width, $done->height]);
        self::assertEqualsWithDelta(-1.2085, $done->gpsLat, 0.0000001);
        self::assertEqualsWithDelta(36.788, $done->gpsLng, 0.0000001);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $done->phash);
        self::assertSame('/files/photos/' . $upload->publicId . '.webp', $service->url($done, (string) $done->resultKey));

        self::assertFalse($this->local->has($upload->incomingKey), 'the original is deleted');
        $webp = $this->local->get((string) $done->resultKey);
        self::assertStringStartsWith('RIFF', $webp);
        self::assertStringNotContainsString('Exif', $webp);
        self::assertTrue($this->local->has((string) $done->thumbKey));
    }

    public function testPhashRoundTripsThroughBigintUnsigned(): void
    {
        $service = $this->service();
        $upload = $service->sign($this->owner);
        $service->receive($this->owner, $upload->publicId, $this->file(ExifJpeg::make(800, 600)));
        $service->complete($this->owner, $upload->publicId);
        $service->process($upload->publicId);

        $hash = (string) $this->repo->find($upload->publicId)?->phash;
        // Hashes with the top bit set overflow a signed PHP int; CONV keeps them exact.
        $this->pdo->prepare("UPDATE upload_sessions SET phash = CAST(CONV('f00000000000000f', 16, 10) AS UNSIGNED) WHERE public_id = ?")->execute([$upload->publicId]);
        self::assertSame('f00000000000000f', $this->repo->find($upload->publicId)?->phash);
        self::assertSame(16, strlen($hash));
    }

    public function testOtherOwnersSeeNothing(): void
    {
        $service = $this->service();
        $upload = $service->sign($this->owner);
        $stranger = UploadOwner::session(hash('sha256', 'someone else'));

        $this->expectUploadError(404, fn () => $service->status($stranger, $upload->publicId));
        $this->expectUploadError(404, fn () => $service->receive($stranger, $upload->publicId, $this->file(ExifJpeg::make())));
        $this->expectUploadError(404, fn () => $service->complete(UploadOwner::user(1), $upload->publicId));
        $this->expectUploadError(404, fn () => $service->status($this->owner, 'not-a-ulid'));
    }

    public function testExpiredDuplicateAndOutOfOrderSteps(): void
    {
        $service = $this->service();

        $late = $service->sign($this->owner);
        $this->clock->advance('+301 seconds');
        $this->expectUploadError(410, fn () => $service->receive($this->owner, $late->publicId, $this->file(ExifJpeg::make())));

        $upload = $service->sign($this->owner);
        $this->expectUploadError(409, fn () => $service->complete($this->owner, $upload->publicId));
        $service->receive($this->owner, $upload->publicId, $this->file(ExifJpeg::make()));
        $this->expectUploadError(409, fn () => $service->receive($this->owner, $upload->publicId, $this->file(ExifJpeg::make())));
    }

    public function testRejectedFileIsAuditedAndNeverStored(): void
    {
        $service = $this->service();
        $upload = $service->sign($this->owner);

        $this->expectUploadError(422, fn () => $service->receive($this->owner, $upload->publicId, $this->file(str_repeat('not an image ', 50))));

        $failed = $service->status($this->owner, $upload->publicId);
        self::assertSame(['failed', 'Only JPEG, PNG and WebP photos are accepted.'], [$failed->status, $failed->failedReason]);
        self::assertFalse($this->local->has($upload->incomingKey));
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'upload.rejected' AND entity_id = ?");
        $stmt->execute([$upload->publicId]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testDamagedFileFailsInTheWorkerWithoutRetrying(): void
    {
        $service = $this->service();
        $upload = $service->sign($this->owner);
        // Passes the header check, breaks while decoding.
        $jpeg = ExifJpeg::make(400, 300);
        $service->receive($this->owner, $upload->publicId, $this->file(substr($jpeg, 0, (int) (strlen($jpeg) * 0.5))));
        $service->complete($this->owner, $upload->publicId);

        $service->process($upload->publicId);

        self::assertSame('failed', $service->status($this->owner, $upload->publicId)->status);
        self::assertFalse($this->local->has($upload->incomingKey));
    }

    public function testOpenUploadsAreCapped(): void
    {
        $service = $this->service(maxOpen: 2);
        $service->sign($this->owner);
        $service->sign($this->owner);

        $this->expectUploadError(429, fn () => $service->sign($this->owner));
        self::assertSame('pending', $service->sign(UploadOwner::session(hash('sha256', 'other')))->status, 'the cap is per owner');
    }

    public function testPruneRemovesAbandonedAndUnattachedButKeepsFresh(): void
    {
        $service = $this->service();
        $abandoned = $service->sign($this->owner);
        $service->receive($this->owner, $abandoned->publicId, $this->file(ExifJpeg::make()));

        $old = $service->sign($this->owner);
        $service->receive($this->owner, $old->publicId, $this->file(ExifJpeg::make()));
        $service->complete($this->owner, $old->publicId);
        $service->process($old->publicId);
        $oldResult = (string) $this->repo->find($old->publicId)?->resultKey;

        $this->clock->advance('+3 days');
        $fresh = $service->sign($this->owner);

        // Other rows in a shared dev database may be prunable too; check ours.
        $result = $service->prune(3600, 2);
        self::assertSame(0, $result['errors']);
        self::assertGreaterThanOrEqual(2, $result['deleted']);
        self::assertNull($this->repo->find($abandoned->publicId));
        self::assertNull($this->repo->find($old->publicId));
        self::assertNotNull($this->repo->find($fresh->publicId));
        self::assertFalse($this->local->has($abandoned->incomingKey));
        self::assertFalse($this->local->has($oldResult));
    }

    public function testMysqlDriverRunsTheSameFlow(): void
    {
        $mysql = new MysqlStorage($this->pdo, $this->clock);
        $service = $this->service($mysql);

        $upload = $service->sign($this->owner);
        $service->receive($this->owner, $upload->publicId, $this->file(ExifJpeg::make(640, 480)));
        $service->complete($this->owner, $upload->publicId);
        $service->process($upload->publicId);

        $done = $service->status($this->owner, $upload->publicId);
        self::assertSame(['ready', 'mysql'], [$done->status, $done->driver]);
        self::assertStringStartsWith('RIFF', $mysql->get((string) $done->resultKey));
        self::assertFalse($mysql->has($upload->incomingKey));

        $stmt = $this->pdo->prepare('SELECT mime, bytes FROM files WHERE storage_key = ?');
        $stmt->execute([$done->resultKey]);
        self::assertSame(['mime' => 'image/webp', 'bytes' => strlen($mysql->get((string) $done->resultKey))], array_map(
            static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v,
            (array) $stmt->fetch(PDO::FETCH_ASSOC),
        ));
    }

    /** R2 (design §7): the browser PUTs to the bucket itself; the server signs exactly what was declared and checks what arrived. */
    public function testDirectUploadSignsTheDeclaredFileAndChecksWhatArrived(): void
    {
        $r2 = new FakeDirectStorage();
        $service = $this->service($r2);
        $jpeg = ExifJpeg::make(800, 600);

        $this->expectUploadError(422, fn () => $service->sign($this->owner));
        $this->expectUploadError(422, fn () => $service->sign($this->owner, 9 * 1048576, 'image/jpeg'));
        $this->expectUploadError(422, fn () => $service->sign($this->owner, 100, 'image/svg+xml'));

        $upload = $service->sign($this->owner, strlen($jpeg), 'image/jpeg');
        self::assertSame(['r2', strlen($jpeg), 'image/jpeg'], [$upload->driver, $upload->declaredBytes, $upload->declaredMime]);
        $target = $service->target($upload);
        self::assertTrue($target['direct']);
        self::assertSame('PUT', $target['method']);
        self::assertSame([['key' => $upload->incomingKey, 'mime' => 'image/jpeg', 'bytes' => strlen($jpeg), 'ttl' => 300]], $r2->presigned);

        $this->expectUploadError(409, fn () => $service->receive($this->owner, $upload->publicId, $this->file($jpeg)));
        $this->expectUploadError(409, fn () => $service->complete($this->owner, $upload->publicId));

        $r2->browserPut($upload->incomingKey, $jpeg, 'image/jpeg');
        self::assertSame('processing', $service->complete($this->owner, $upload->publicId)->status);
        self::assertSame('processing', $service->complete($this->owner, $upload->publicId)->status, 'double-click is harmless');
        $service->process($upload->publicId);
        $done = $service->status($this->owner, $upload->publicId);
        self::assertSame('ready', $done->status);
        self::assertSame('https://files.test/photos/' . $upload->publicId . '.webp', $service->url($done, (string) $done->resultKey));
        self::assertFalse($r2->has($upload->incomingKey));

        // Something other than what was signed in the bucket: deleted, failed, audited.
        $other = $service->sign($this->owner, strlen($jpeg), 'image/jpeg');
        $r2->browserPut($other->incomingKey, $jpeg . 'extra', 'image/jpeg');
        $this->expectUploadError(422, fn () => $service->complete($this->owner, $other->publicId));
        self::assertFalse($r2->has($other->incomingKey));
        self::assertSame('failed', $service->status($this->owner, $other->publicId)->status);

        // Too late to complete.
        $late = $service->sign($this->owner, strlen($jpeg), 'image/jpeg');
        $r2->browserPut($late->incomingKey, $jpeg, 'image/jpeg');
        $this->clock->advance('+16 minutes');
        $this->expectUploadError(410, fn () => $service->complete($this->owner, $late->publicId));
    }
}
