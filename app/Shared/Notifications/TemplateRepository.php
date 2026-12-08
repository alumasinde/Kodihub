<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use Closure;
use PDO;

/**
 * notification_templates first (exact locale, then English), then the default copy in config/messages.php.
 * Admins edit the table; developers edit the config.
 */
final class TemplateRepository implements TemplateSource
{
    /**
     * @param PDO|Closure(): PDO $db
     * @param array<string, string> $defaults config/messages.php (English SMS copy)
     */
    public function __construct(
        private PDO|Closure $db,
        private readonly array $defaults,
    ) {
    }

    public function find(string $code, string $channel, string $locale): ?Template
    {
        foreach (array_unique([$locale, 'en']) as $try) {
            $stmt = $this->db()->prepare(
                'SELECT t.id, t.body FROM notification_templates t
                 JOIN notification_channels c ON c.id = t.channel_id
                 WHERE t.code = :code AND c.code = :channel AND t.locale = :locale
                   AND t.is_active = 1 AND t.deleted_at IS NULL
                 LIMIT 1'
            );
            $stmt->execute(['code' => $code, 'channel' => $channel, 'locale' => $try]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return new Template((int) $row['id'], $code, (string) $row['body']);
            }
        }

        if ($channel === 'sms' && isset($this->defaults[$code])) {
            return new Template(null, $code, $this->defaults[$code]);
        }

        return null;
    }

    /**
     * The WhatsApp template for a code, exact locale first then English, only when Meta
     * approved it (as last synced by `whatsapp:templates`). Null means: send by SMS.
     *
     * @return array{id: int, name: string, language: string, body: string}|null
     */
    public function approvedWhatsApp(string $code, string $locale): ?array
    {
        foreach (array_unique([$locale, 'en']) as $try) {
            $stmt = $this->db()->prepare(
                "SELECT t.id, t.provider_template_name, t.provider_language, t.body FROM notification_templates t
                 JOIN notification_channels c ON c.id = t.channel_id
                 JOIN provider_template_statuses s ON s.id = t.provider_status_id
                 WHERE t.code = :code AND c.code = 'whatsapp' AND t.locale = :locale AND s.code = 'approved'
                   AND t.is_active = 1 AND t.deleted_at IS NULL
                   AND t.provider_template_name IS NOT NULL AND t.provider_language IS NOT NULL
                 LIMIT 1"
            );
            $stmt->execute(['code' => $code, 'locale' => $try]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['provider_template_name'],
                    'language' => (string) $row['provider_language'],
                    'body' => (string) $row['body'],
                ];
            }
        }

        return null;
    }

    /**
     * Records what Meta says about one template (from `whatsapp:templates`). Only an
     * approved one is active; a paused, rejected or vanished one stops being used at once.
     */
    public function syncWhatsApp(string $code, string $locale, string $name, string $language, string $status, string $body, \DateTimeImmutable $now): void
    {
        $known = ['approved', 'pending', 'rejected', 'paused', 'disabled'];
        $status = in_array($status, $known, true) ? $status : 'unknown';
        $this->db()->prepare(
            "INSERT INTO notification_templates
                (code, channel_id, locale, body, provider_template_name, provider_language, provider_status_id, provider_synced_at, is_active, created_at)
             SELECT :code, c.id, :locale, :body, :name, :language, s.id, :now, :active, :now2
             FROM notification_channels c, provider_template_statuses s
             WHERE c.code = 'whatsapp' AND s.code = :status
             ON DUPLICATE KEY UPDATE body = VALUES(body), provider_template_name = VALUES(provider_template_name),
                 provider_language = VALUES(provider_language), provider_status_id = VALUES(provider_status_id),
                 provider_synced_at = VALUES(provider_synced_at), is_active = VALUES(is_active), updated_at = VALUES(provider_synced_at)"
        )->execute([
            'code' => $code,
            'locale' => $locale,
            'body' => mb_substr($body, 0, 1024),
            'name' => $name,
            'language' => $language,
            'now' => \App\Shared\Support\Time::toDb($now),
            'now2' => \App\Shared\Support\Time::toDb($now),
            'active' => $status === 'approved' ? 1 : 0,
            'status' => $status,
        ]);
    }

    /** A configured template Meta no longer has: never used again until it reappears. */
    public function markWhatsAppMissing(string $code, string $locale, \DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            "UPDATE notification_templates t
             JOIN notification_channels c ON c.id = t.channel_id AND c.code = 'whatsapp'
             JOIN provider_template_statuses s ON s.code = 'unknown'
             SET t.is_active = 0, t.provider_status_id = s.id, t.provider_synced_at = :now
             WHERE t.code = :code AND t.locale = :locale"
        )->execute(['now' => \App\Shared\Support\Time::toDb($now), 'code' => $code, 'locale' => $locale]);
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
