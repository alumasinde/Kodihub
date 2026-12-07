<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Notifications\DevSmsFile;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class DevSmsFileTest extends TestCase
{
    public function testCodeOnTheFirstLineInNairobiTime(): void
    {
        $file = sys_get_temp_dir() . '/kh-sms-' . bin2hex(random_bytes(4)) . '/sms.txt';
        $file_ = new DevSmsFile($file);
        $now = new DateTimeImmutable('2026-12-07 06:00:00', new DateTimeZone('UTC'));

        $file_->write('+254712345678', 'login_code', 'KodiHub: your login code is 042913.', ['code' => '042913'], 'queued', 0, $now);
        $file_->write('+254700000001', 'renewal_check', "Still vacant?\nReply 1", [], 'queued', 3600, $now);
        $file_->write('+254700000002', 'consent', 'x', [], 'opted_out', 0, $now);

        $text = (string) file_get_contents($file);
        self::assertStringContainsString("2026-12-07 09:00:00  +254712345678  login_code  CODE 042913\n    KodiHub: your login code is 042913.\n\n", $text);
        self::assertStringContainsString("renewal_check  (quiet hours: sends at 10:00)\n    Still vacant?\n    Reply 1\n", $text);
        self::assertStringContainsString('consent  (not sent: opted_out)', $text);

        unlink($file);
        rmdir(dirname($file));
    }
}
