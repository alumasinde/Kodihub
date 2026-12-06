<?php

declare(strict_types=1);

namespace App\Modules\FieldOps;

use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/** field_onboardings rows: one pending consent ask per agent onboarding. */
final class OnboardingRepository
{
    use Transactional;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    public function create(int $agentId, int $caretakerId, int $buildingId, int $listingId, string $phoneE164, DateTimeImmutable $now): Onboarding
    {
        $this->db()->prepare(
            'INSERT INTO field_onboardings
                (agent_user_id, caretaker_user_id, building_id, listing_id, phone_e164, status, created_at)
             VALUES (:agent, :caretaker, :building, :listing, :phone, :status, :now)'
        )->execute([
            'agent' => $agentId,
            'caretaker' => $caretakerId,
            'building' => $buildingId,
            'listing' => $listingId,
            'phone' => $phoneE164,
            'status' => Onboarding::AWAITING,
            'now' => Time::toDb($now),
        ]);

        $row = $this->find((int) $this->db()->lastInsertId());
        assert($row instanceof Onboarding);

        return $row;
    }

    /** The newest still-open ask for this phone — a bare YES always means the last question. */
    public function latestAwaitingForPhone(string $phoneE164): ?Onboarding
    {
        $stmt = $this->db()->prepare(
            'SELECT * FROM field_onboardings WHERE phone_e164 = :phone AND status = :awaiting ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['phone' => $phoneE164, 'awaiting' => Onboarding::AWAITING]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return list<Onboarding> */
    public function forAgent(int $agentId, int $limit = 50): array
    {
        $stmt = $this->db()->prepare(
            'SELECT o.*, b.name AS building_name, u.first_name AS c_first, u.last_name AS c_last,
                    l.public_id AS listing_public_id
             FROM field_onboardings o
             JOIN buildings b ON b.id = o.building_id
             JOIN users u ON u.id = o.caretaker_user_id
             JOIN listings l ON l.id = o.listing_id
             WHERE o.agent_user_id = :agent ORDER BY o.id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(['agent' => $agentId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function find(int $id): ?Onboarding
    {
        $stmt = $this->db()->prepare('SELECT * FROM field_onboardings WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function markConsented(int $id, int $consentId, int $inboundMessageId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE field_onboardings SET status = :status, consent_id = :consent,
                inbound_message_id = :inbound, updated_at = :now WHERE id = :id'
        )->execute([
            'status' => Onboarding::CONSENTED,
            'consent' => $consentId,
            'inbound' => $inboundMessageId,
            'now' => Time::toDb($now),
            'id' => $id,
        ]);
    }

    public function markDeclined(int $id, int $inboundMessageId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE field_onboardings SET status = :status, inbound_message_id = :inbound, updated_at = :now WHERE id = :id'
        )->execute([
            'status' => Onboarding::DECLINED,
            'inbound' => $inboundMessageId,
            'now' => Time::toDb($now),
            'id' => $id,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Onboarding
    {
        return new Onboarding(
            (int) $row['id'],
            (int) $row['agent_user_id'],
            (int) $row['caretaker_user_id'],
            (int) $row['building_id'],
            (int) $row['listing_id'],
            (string) $row['phone_e164'],
            (string) $row['status'],
            isset($row['consent_id']) ? (int) $row['consent_id'] : null,
            isset($row['inbound_message_id']) ? (int) $row['inbound_message_id'] : null,
            Time::fromDb((string) $row['created_at']),
            isset($row['updated_at']) ? Time::fromDb((string) $row['updated_at']) : null,
            (string) ($row['building_name'] ?? ''),
            trim((string) ($row['c_first'] ?? '') . ' ' . (string) ($row['c_last'] ?? '')),
            (string) ($row['listing_public_id'] ?? ''),
        );
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
