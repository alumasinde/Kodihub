<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * S0 done: every building points at an area, and the free-text column goes (design §15).
 * Rows still unlinked are matched by name (case and spacing ignored) to a town or estate.
 * Anything left stops the migration before any change: add the area or fix the building,
 * then run migrate again. Nothing is ever guessed.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(
            "UPDATE buildings b
             JOIN areas a ON LOWER(a.name) = LOWER(TRIM(b.area)) OR a.slug = LOWER(REPLACE(TRIM(b.area), ' ', '-'))
             JOIN area_levels l ON l.id = a.area_level_id AND l.code IN ('town', 'estate')
             SET b.area_id = a.id
             WHERE b.area_id IS NULL"
        );

        $stmt = $db->query('SELECT area, COUNT(*) AS n FROM buildings WHERE area_id IS NULL GROUP BY area');
        $left = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($left !== []) {
            $list = implode(', ', array_map(static fn (array $r): string => "'{$r['area']}' ({$r['n']})", $left));
            throw new RuntimeException(
                "Buildings without an area: {$list}. Run `php bin/console seed`, add the missing areas or fix those buildings, then migrate again."
            );
        }

        $db->exec('ALTER TABLE buildings DROP FOREIGN KEY fk_buildings_area');
        $db->exec('ALTER TABLE buildings MODIFY area_id INT UNSIGNED NOT NULL, DROP INDEX idx_area, DROP COLUMN area');
        $db->exec('ALTER TABLE buildings ADD CONSTRAINT fk_buildings_area FOREIGN KEY (area_id) REFERENCES areas (id)');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE buildings ADD COLUMN area VARCHAR(80) NULL AFTER location');
        $db->exec('UPDATE buildings b JOIN areas a ON a.id = b.area_id SET b.area = a.name');
        $db->exec('ALTER TABLE buildings DROP FOREIGN KEY fk_buildings_area');
        $db->exec('ALTER TABLE buildings MODIFY area VARCHAR(80) NOT NULL, ADD INDEX idx_area (area), MODIFY area_id INT UNSIGNED NULL');
        $db->exec('ALTER TABLE buildings ADD CONSTRAINT fk_buildings_area FOREIGN KEY (area_id) REFERENCES areas (id)');
    }
};
