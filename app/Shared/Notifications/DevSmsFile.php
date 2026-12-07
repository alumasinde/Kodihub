<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Development only: every SMS is written to sms.txt (project root) the moment it is
 * created, so login codes and links can be read without running a queue worker.
 * Newest entries go at the bottom; the code, when the message has one, sits on the
 * first line. Never built in production (see services.php).
 */
final class DevSmsFile
{
    public function __construct(private readonly string $file)
    {
    }

    /** @param array<string, scalar> $params */
    public function write(string $phone, string $template, string $body, array $params, string $status, int $delaySeconds, DateTimeImmutable $now): void
    {
        $local = $now->setTimezone(new DateTimeZone('Africa/Nairobi'));
        $head = $local->format('Y-m-d H:i:s') . '  ' . $phone . '  ' . $template;

        $code = $params['code'] ?? null;
        if (is_scalar($code) && (string) $code !== '') {
            $head .= '  CODE ' . (string) $code;
        }
        if ($status !== 'queued') {
            $head .= '  (not sent: ' . $status . ')';
        } elseif ($delaySeconds > 0) {
            $head .= '  (quiet hours: sends at ' . $local->modify("+{$delaySeconds} seconds")->format('H:i') . ')';
        }

        $text = $head . "\n    " . str_replace(["\r\n", "\r", "\n"], "\n    ", $body) . "\n\n";

        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        // A dev convenience must never break a real send.
        @file_put_contents($this->file, $text, FILE_APPEND | LOCK_EX);
    }
}
