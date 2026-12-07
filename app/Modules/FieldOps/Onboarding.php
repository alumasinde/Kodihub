<?php

declare(strict_types=1);

namespace App\Modules\FieldOps;

use DateTimeImmutable;

/**
 * One field onboarding: an agent pinned a building, listed a unit for a
 * caretaker and asked their consent by SMS. The listing stays pending until
 * the caretaker replies YES (design §10 flow A).
 */
final class Onboarding
{
    public const AWAITING = 'awaiting';
    public const CONSENTED = 'consented';
    public const DECLINED = 'declined';

    public function __construct(
        public readonly int $id,
        public readonly int $agentUserId,
        public readonly int $caretakerUserId,
        public readonly int $buildingId,
        public readonly int $listingId,
        public readonly string $phoneE164,
        public readonly string $status,
        public readonly ?int $consentId,
        public readonly ?int $inboundMessageId,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
        /** Joined for the dashboard; empty when not selected. */
        public readonly string $buildingName = '',
        public readonly string $caretakerName = '',
        public readonly string $listingPublicId = '',
    ) {
    }
}
