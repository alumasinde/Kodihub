<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Notifications\SendResult;
use App\Shared\Support\Clock;
use RuntimeException;

/**
 * Development gateway: one line per message in var/notifications.log.
 * Login codes and renewal links are read from there. Refused in production (see services.php).
 */
final class LogGateway implements SmsGateway
{
    public function __construct(
        private readonly string $file,
        private readonly Clock $clock,
    ) {
    }

    public function send(string $to, string $body): SendResult
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        $ref = 'log-' . bin2hex(random_bytes(8));
        $line = sprintf(
            "%s sms %s %s | %s\n",
            $this->clock->now()->format('Y-m-d\TH:i:s\Z'),
            $to,
            $ref,
            str_replace(["\r\n", "\r", "\n"], ' ⏎ ', $body),
        );

        if (file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            return SendResult::retryLater("Cannot write {$this->file}.");
        }

        return SendResult::sent($ref, '0');
    }
}
