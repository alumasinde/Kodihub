<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Area guides (S3, design §15). Every save is a new, never-updated revision; the
 * guide row points at the latest draft and at the published revision (NULL =
 * unpublished), so publish state needs no status column. Text already in
 * areas.guide becomes each area's first published revision.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE area_guide_revisions (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    area_id          INT UNSIGNED    NOT NULL,
    intro            TEXT            NULL,
    getting_around   TEXT            NULL,
    water_power      TEXT            NULL,
    shops_schools    TEXT            NULL,
    rent_notes       TEXT            NULL,
    meta_description VARCHAR(160)    NULL,
    word_count       INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at       DATETIME        NOT NULL,
    created_by       BIGINT UNSIGNED NULL,
    INDEX idx_area (area_id, id),
    CONSTRAINT fk_agr_area FOREIGN KEY (area_id) REFERENCES areas (id),
    CONSTRAINT fk_agr_user FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $db->exec(<<<'SQL'
CREATE TABLE area_guides (
    area_id               INT UNSIGNED    NOT NULL PRIMARY KEY,
    draft_revision_id     BIGINT UNSIGNED NOT NULL,
    published_revision_id BIGINT UNSIGNED NULL,
    published_at          DATETIME        NULL,
    published_by          BIGINT UNSIGNED NULL,
    version               INT UNSIGNED    NOT NULL DEFAULT 1,
    created_at            DATETIME        NOT NULL,
    updated_at            DATETIME        NULL,
    created_by            BIGINT UNSIGNED NULL,
    updated_by            BIGINT UNSIGNED NULL,
    INDEX idx_published (published_revision_id),
    CONSTRAINT fk_ag_area FOREIGN KEY (area_id) REFERENCES areas (id),
    CONSTRAINT fk_ag_draft FOREIGN KEY (draft_revision_id) REFERENCES area_guide_revisions (id),
    CONSTRAINT fk_ag_pub FOREIGN KEY (published_revision_id) REFERENCES area_guide_revisions (id),
    CONSTRAINT fk_ag_pub_by FOREIGN KEY (published_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        // Carry hand-written areas.guide text over as published intros.
        $rows = $db->query("SELECT id, guide FROM areas WHERE guide IS NOT NULL AND TRIM(guide) <> ''");
        $now = gmdate('Y-m-d H:i:s');
        $rev = $db->prepare(
            'INSERT INTO area_guide_revisions (area_id, intro, word_count, created_at) VALUES (:area, :intro, :words, :now)'
        );
        $guide = $db->prepare(
            'INSERT INTO area_guides (area_id, draft_revision_id, published_revision_id, published_at, created_at)
             VALUES (:area, :rev, :rev2, :now, :now2)'
        );
        foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $text = trim((string) $row['guide']);
            $rev->execute(['area' => $row['id'], 'intro' => $text, 'words' => str_word_count($text), 'now' => $now]);
            $id = (int) $db->lastInsertId();
            $guide->execute(['area' => $row['id'], 'rev' => $id, 'rev2' => $id, 'now' => $now, 'now2' => $now]);
        }
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS area_guides');
        $db->exec('DROP TABLE IF EXISTS area_guide_revisions');
    }
};
