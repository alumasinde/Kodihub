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

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
