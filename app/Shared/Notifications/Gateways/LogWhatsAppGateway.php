<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Notifications\SendResult;
use App\Shared\Notifications\WhatsAppTemplateMessage;
use App\Shared\Support\Clock;
use RuntimeException;

/**
 * Development WhatsApp: one line per message in var/notifications.log, marked "whatsapp".
 * Refused in production (see services.php). It knows no Meta templates: `whatsapp:templates`
 * approves the configured ones locally instead.
 */
final class LogWhatsAppGateway implements WhatsAppGateway
{
    public function __construct(
        private readonly string $file,
        private readonly Clock $clock,
    ) {
    }

    public function send(string $to, WhatsAppTemplateMessage $message): SendResult
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        $ref = 'wamid.log-' . bin2hex(random_bytes(8));
        $line = sprintf(
            "%s whatsapp %s %s | %s [%s] %s%s\n",
            $this->clock->now()->format('Y-m-d\TH:i:s\Z'),
            $to,
            $ref,
            $message->name,
            $message->language,
            implode(' | ', $message->params),
            $message->urlSuffix === null ? '' : ' | button: ' . $message->urlSuffix,
        );
        if (file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            return SendResult::retryLater("Cannot write {$this->file}.");
        }

        return SendResult::sent($ref);
    }

    public function templates(): array
    {
        return [];
    }
}
