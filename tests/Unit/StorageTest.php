<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\LocalStorage;
use App\Shared\Storage\StorageKey;
use App\Shared\Storage\StorageManager;
use App\Shared\Storage\Uploads\UploadOwner;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kh-storage-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->root);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'traversal' => ['photos/../../.env'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'backslash' => ['photos\\..\\x'];
        yield 'double slash' => ['photos//x.webp'];
        yield 'dot file' => ['.htaccess'];
        yield 'empty' => [''];
        yield 'trailing slash' => ['photos/'];
        yield 'null byte' => ["photos/a\0.webp"];
        yield 'too long' => [str_repeat('a', 201)];
    }

    #[DataProvider('badKeys')]
    public function testBadKeysAreRefused(string $key): void
    {
        self::assertFalse(StorageKey::isValid($key));
        $this->expectException(InvalidArgumentException::class);
        (new LocalStorage($this->root))->put($key, 'x', 'text/plain');
    }

    public function testGeneratedKeysAreValid(): void
    {
        self::assertTrue(StorageKey::isValid(StorageKey::incoming()));
        self::assertSame('photos/01ARZ3NDEKTSV4RRFFQ69G5FAV_thumb.webp', StorageKey::photo('01ARZ3NDEKTSV4RRFFQ69G5FAV', true));
        self::assertNotSame(StorageKey::incoming(), StorageKey::incoming());
    }

    public function testLocalRoundTrip(): void
    {
        $storage = new LocalStorage($this->root);
        $storage->put('photos/a.webp', 'bytes', 'image/webp');

        self::assertTrue($storage->has('photos/a.webp'));
        self::assertSame('bytes', $storage->get('photos/a.webp'));
        self::assertSame('/files/photos/a.webp', $storage->url('photos/a.webp'));

        $storage->put('photos/a.webp', 'new', 'image/webp');
        self::assertSame('new', $storage->get('photos/a.webp'));
        self::assertSame(['a.webp'], array_values(array_diff((array) scandir($this->root . '/photos'), ['.', '..'])), 'no temp files left');

        $storage->delete('photos/a.webp');
        $storage->delete('photos/a.webp');
        self::assertFalse($storage->has('photos/a.webp'));

        $this->expectException(FileNotFound::class);
        $storage->get('photos/a.webp');
    }

    public function testManagerResolvesDriversOnce(): void
    {
        $built = 0;
        $manager = new StorageManager(['local' => function () use (&$built): LocalStorage {
            $built++;

            return new LocalStorage($this->root);
        }], 'local');

        self::assertSame($manager->default(), $manager->driver('local'));
        self::assertSame(1, $built);

        $this->expectException(InvalidArgumentException::class);
        new StorageManager(['local' => fn (): LocalStorage => new LocalStorage($this->root)], 's3');
    }

    public function testUploadOwnership(): void
    {
        $user = UploadOwner::user(7);
        self::assertTrue($user->owns(7, null));
        self::assertFalse($user->owns(8, null));
        self::assertFalse($user->owns(null, 'h'));

        $session = UploadOwner::session(str_repeat('a', 64));
        self::assertTrue($session->owns(null, str_repeat('a', 64)));
        self::assertFalse($session->owns(null, str_repeat('b', 64)));
        self::assertFalse($session->owns(7, str_repeat('a', 64)), 'a user-owned upload is never a session upload');
        self::assertFalse($session->owns(null, null));
    }
}
