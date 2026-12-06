<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Support\FrozenClock;
use PDOException;

/** Writes happen inside a transaction that is rolled back: the real table is append-only. */
final class AuditLogDatabaseTest extends DatabaseTestCase
{
    public function testRowIsWrittenWithMaskedChanges(): void
    {
        $db = $this->db();
        $logger = new AuditLogger($db, new FrozenClock('2026-12-06 09:00:00'));

        $db->beginTransaction();
        try {
            $logger->record('user.updated', 'user', 'ABC123', AuditLogger::diff(
                ['phone_e164' => '+254712345678', 'trust_score' => 0],
                ['phone_e164' => '+254712345678', 'trust_score' => 5],
            ), new AuditActor(7, str_repeat('a', 64), 'test-agent'));

            $stmt = $db->prepare('SELECT * FROM audit_logs WHERE id = ?');
            $stmt->execute([(int) $db->lastInsertId()]);
            $row = $stmt->fetch();
            self::assertIsArray($row);
            self::assertSame('user.updated', $row['action']);
            self::assertSame('ABC123', $row['entity_id']);
            self::assertSame(7, (int) $row['actor_user_id']);
            self::assertSame('2026-12-06 09:00:00', $row['created_at']);
            // MySQL's JSON type reorders keys, so compare without order; the phone did not change and is absent.
            self::assertEquals(['trust_score' => ['from' => 0, 'to' => 5]], json_decode((string) $row['changes'], true));
        } finally {
            $db->rollBack();
        }
    }

    public function testRowsCannotBeUpdatedOrDeleted(): void
    {
        $db = $this->db();
        $logger = new AuditLogger($db, new FrozenClock('2026-12-06 09:00:00'));

        $db->beginTransaction();
        try {
            $logger->record('user.suspended', 'user', 1);
            $id = (int) $db->lastInsertId();

            foreach (["UPDATE audit_logs SET action = 'user.unsuspended' WHERE id = {$id}", "DELETE FROM audit_logs WHERE id = {$id}"] as $sql) {
                try {
                    $db->exec($sql);
                    self::fail("Allowed: {$sql}");
                } catch (PDOException $e) {
                    self::assertStringContainsString('append-only', $e->getMessage());
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    public function testAuditRollsBackWithTheChangeItDescribes(): void
    {
        $db = $this->db();
        $logger = new AuditLogger($db, new FrozenClock('2026-12-06 09:00:00'));
        $marker = 'rollback_' . bin2hex(random_bytes(6));

        $db->beginTransaction();
        $logger->record('listing.status_changed', 'listing', $marker);
        $db->rollBack();

        $stmt = $db->prepare('SELECT COUNT(*) FROM audit_logs WHERE entity_id = ?');
        $stmt->execute([$marker]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }
}
