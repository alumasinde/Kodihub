<?php

declare(strict_types=1);

namespace App\Modules\Moderation;

use App\Shared\Storage\Image\PerceptualHash;
use DateTimeImmutable;

/**
 * Duplicate detection (design §8 anti-fraud #4): the same unit posted twice, and
 * the same photo reused across accounts. ListingService calls this while posting.
 */
final class DuplicateGuard
{
    /** Hamming distance at which two photos count as the same image. */
    public const PHASH_MAX_DISTANCE = 10;
    /** Pool of other accounts' photo hashes scanned per post. */
    private const PHASH_SCAN_LIMIT = 5000;

    public function __construct(private readonly ModerationRepository $repo)
    {
    }

    /**
     * Another account's open listing in this building already matches category,
     * rent and floor (design §8 #4). The poster's own identical units are not a
     * match: several identical vacancies in one building are normal.
     *
     * @return string|null The public id of the matching listing.
     */
    public function duplicate(int $buildingId, int $categoryId, int $rent, ?string $floor, int $posterId): ?string
    {
        $row = $this->repo->openDuplicate($buildingId, $categoryId, $rent, $floor, $posterId);

        return $row['public_id'] ?? null;
    }

    /**
     * Any of these photos already sits on another account's open listing.
     *
     * @param list<string> $phashHexes 16-hex dHashes of the photos being attached
     * @return string|null The public id of the listing sharing the photo.
     */
    public function photoReuse(array $phashHexes, int $posterId): ?string
    {
        if ($phashHexes === []) {
            return null;
        }
        foreach ($this->repo->otherPostersPhotoHashes($posterId, self::PHASH_SCAN_LIMIT) as $row) {
            foreach ($phashHexes as $hex) {
                if (PerceptualHash::distance($hex, $row['phash']) <= self::PHASH_MAX_DISTANCE) {
                    return $row['public_id'];
                }
            }
        }

        return null;
    }

    public function flag(int $listingId, string $code, string $detail, DateTimeImmutable $now): void
    {
        $this->repo->addFlag($listingId, $code, $detail, $now);
    }
}
