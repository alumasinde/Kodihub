<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Session;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    private string $dir;
    private FileSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kh-test-session-' . bin2hex(random_bytes(4));
        $this->store = new FileSessionStore($this->dir);
    }

    public function testWriteReadRoundTrip(): void
    {
        $session = new Session($this->store, $this->store->newId(), [], 3600, false);
        $session->set('user_id', 7);
        $session->save();

        $record = $this->store->read($session->id());

        self::assertNotNull($record);
        self::assertSame(7, $record['data']['user_id']);
    }

    public function testExpiredRecordReadsNull(): void
    {
        $id = $this->store->newId();
        $this->store->write($id, ['x' => 1], -1); // already expired

        self::assertNull($this->store->read($id));
    }

    public function testRegenerateKeepsDataUnderNewId(): void
    {
        $session = new Session($this->store, $this->store->newId(), [], 3600, false);
        $session->set('user_id', 7);
        $session->save();

        $old = $session->id();
        $session->regenerate();
        $session->save();

        self::assertNotSame($old, $session->id());
        self::assertNull($this->store->read($old));

        $record = $this->store->read($session->id());
        self::assertNotNull($record);
        self::assertSame(7, $record['data']['user_id']);
    }

    public function testCsrfTokenIsStableWithinSession(): void
    {
        $session = new Session($this->store, $this->store->newId(), [], 3600, false);

        self::assertSame($session->csrfToken(), $session->csrfToken());
        self::assertTrue($session->isDirty());
    }
}
