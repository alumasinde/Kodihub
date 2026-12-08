<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use App\Modules\Seo\Slug;
use App\Shared\Support\Geo\GeoPoint;
use DateTimeImmutable;

/**
 * A vacant unit (design §5). "Live" is never stored: it means status 'active' plus a
 * confirmation inside the last 7 days (design §6), so an expired listing disappears
 * on its own and a late renewal brings it back instantly.
 */
final class Listing
{
    /** Days a confirmation lasts before the listing drops off the map. */
    public const LIVE_DAYS = 7;

    /** Not yet approved: invisible to the public (404), previewable by the owner and moderators. */
    public const UNREVIEWED_STATUSES = ['draft', 'pending_review'];

    /** @param list<string> $photoKeys Storage keys, newest first. */
    public function __construct(
        public readonly int $id,
        public readonly string $publicId,
        public readonly int $buildingId,
        public readonly string $buildingName,
        public readonly int $areaId,
        public readonly string $areaName,
        public readonly ?string $areaSlug,
        public readonly GeoPoint $location,
        public readonly string $categoryCode,
        public readonly string $categoryLabel,
        public readonly string $kindCode,
        public readonly string $statusCode,
        public readonly ?string $floor,
        public readonly int $rent,
        public readonly int $depositMonths,
        public readonly int $waterDeposit,
        public readonly int $powerDeposit,
        public readonly int $agentFee,
        public readonly int $viewingFee,
        public readonly ?string $powerTypeCode,
        public readonly bool $hasThreePhase,
        public readonly ?float $frontageM,
        public readonly ?string $description,
        public readonly ?int $postedBy,
        public readonly ?DateTimeImmutable $lastVerifiedAt,
        public readonly ?DateTimeImmutable $fieldVerifiedAt,
        public readonly array $photoKeys,
        public readonly ?DateTimeImmutable $viewingFeeReportedAt = null,
    ) {
    }

    /** Total cash needed to move in (design: rent + deposit + water and power deposits + fees). */
    public function moveInCost(): int
    {
        return $this->rent * (1 + $this->depositMonths)
            + $this->waterDeposit + $this->powerDeposit + $this->agentFee;
    }

    /** On the map right now: active and confirmed within LIVE_DAYS. */
    public function isLive(DateTimeImmutable $now): bool
    {
        return $this->statusCode === 'active'
            && $this->lastVerifiedAt !== null
            && $this->lastVerifiedAt > $now->modify('-' . self::LIVE_DAYS . ' days');
    }

    /** Waiting for moderation, so nobody but the owner and moderators may see it. */
    public function isUnderReview(): bool
    {
        return in_array($this->statusCode, self::UNREVIEWED_STATUSES, true);
    }

    /** No agent in the middle (filter chip "Direct deals"). */
    public function isDirect(): bool
    {
        return $this->agentFee === 0;
    }

    /** Free viewing badge: no fee listed, and no renter has reported being charged one. */
    public function hasFreeViewing(): bool
    {
        return $this->viewingFee === 0 && $this->viewingFeeReportedAt === null;
    }

    /** "Verified 3 days ago". */
    public function verifiedAgo(DateTimeImmutable $now): ?string
    {
        if ($this->lastVerifiedAt === null) {
            return null;
        }
        $days = max(0, (int) $now->diff($this->lastVerifiedAt)->format('%a'));

        return $days === 0 ? 'Verified today' : 'Verified ' . $days . ($days === 1 ? ' day ago' : ' days ago');
    }

    /** "/l/{public_id}/{category-area-slug}" — the slug is decoration; the id is the address. */
    public function url(): string
    {
        return '/l/' . $this->publicId . '/' . $this->slug();
    }

    public function slug(): string
    {
        return Slug::make($this->categoryLabel . ' ' . $this->areaName);
    }

    public function firstPhoto(): ?string
    {
        return $this->photoKeys[0] ?? null;
    }

    /** @return array<string, mixed> */
    public function auditState(): array
    {
        return [
            'status' => $this->statusCode,
            'category' => $this->categoryCode,
            'floor' => $this->floor,
            'rent' => $this->rent,
            'deposit_months' => $this->depositMonths,
            'water_deposit' => $this->waterDeposit,
            'power_deposit' => $this->powerDeposit,
            'agent_fee' => $this->agentFee,
            'viewing_fee' => $this->viewingFee,
            'power_type' => $this->powerTypeCode,
            'has_three_phase' => $this->hasThreePhase,
            'frontage_m' => $this->frontageM,
            'description' => $this->description,
            'photos' => count($this->photoKeys),
        ];
    }
}
