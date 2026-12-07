<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Modules\Accounts\User;
use App\Shared\Lookups\LookupTable;
use Closure;
use PDO;

/**
 * "Needs action" counts for the staff sidebar. Each is a COUNT on an indexed
 * column, and only the counts the account has permission for are run.
 */
final class WorkspaceRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    /** @return array<string, int> section key => count */
    public function badges(User $user): array
    {
        $out = [];
        if ($user->hasPermission('listing.moderate')) {
            $out['review'] = $this->pendingReview() + self::count($this->db()->query('SELECT COUNT(*) FROM moderation_flags WHERE resolved_at IS NULL'));
        }
        if ($user->hasPermission('building.manage')) {
            $stmt = $this->db()->prepare("SELECT COUNT(*) FROM field_onboardings WHERE status = 'awaiting' AND agent_user_id = :agent");
            $stmt->execute(['agent' => $user->id]);
            $out['field'] = (int) $stmt->fetchColumn();
        }
        if ($user->hasPermission('content.manage')) {
            // A draft that is not (yet) the published text.
            $out['guides'] = self::count($this->db()->query(
                'SELECT COUNT(*) FROM area_guides WHERE published_revision_id IS NULL OR draft_revision_id <> published_revision_id'
            ));
        }

        return $out;
    }

    private function pendingReview(): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM listings l JOIN ' . LookupTable::LISTING_STATUSES . " s ON s.id = l.status_id
             WHERE s.code = 'pending_review' AND l.deleted_at IS NULL"
        );
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private static function count(\PDOStatement|false $stmt): int
    {
        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
