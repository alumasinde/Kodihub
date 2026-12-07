<?php

declare(strict_types=1);

namespace App\Modules\Renewals;

use DateTimeImmutable;

/** One "is it still vacant?" question, with the listing facts the answer page needs. */
final class Renewal
{
    public const VACANT = 'vacant';
    public const TAKEN = 'taken';
    public const ANSWERS = [self::VACANT, self::TAKEN];

    public function __construct(
        public readonly int $id,
        public readonly int $listingId,
        public readonly string $listingPublicId,
        public readonly string $categoryLabel,
        public readonly string $buildingName,
        public readonly ?int $caretakerUserId,
        public readonly string $listingStatus,
        public readonly bool $listingDeleted,
        public readonly DateTimeImmutable $sentAt,
        public readonly ?DateTimeImmutable $answeredAt,
        public readonly ?string $answerCode,
    ) {
    }

    public function isAnswered(): bool
    {
        return $this->answeredAt !== null;
    }

    /** Only an active or disputed, undeleted listing can be confirmed or marked taken. */
    public function listingIsOpen(): bool
    {
        return !$this->listingDeleted && in_array($this->listingStatus, ['active', 'disputed'], true);
    }

    /** Renters reported it taken (M14): the question settles the dispute. */
    public function isDispute(): bool
    {
        return $this->listingStatus === 'disputed';
    }

    public function linkExpired(DateTimeImmutable $now, int $ttlDays): bool
    {
        return $this->sentAt < $now->modify("-{$ttlDays} days");
    }

    /** "1 Bedroom at Palm Court", for the SMS and the page. ASCII ellipsis: "…" would force a UCS-2 SMS. */
    public function unit(): string
    {
        $building = mb_strlen($this->buildingName) > 30 ? rtrim(mb_substr($this->buildingName, 0, 27)) . '...' : $this->buildingName;

        return $this->categoryLabel . ' at ' . $building;
    }
}
