<?php

declare(strict_types=1);

use App\Core\Migration;

/** areas.guide moved to area_guides in 0057 (S3); the old free-text column goes. */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec('ALTER TABLE areas DROP COLUMN guide');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE areas ADD COLUMN guide TEXT NULL AFTER radius_m');
    }
};
