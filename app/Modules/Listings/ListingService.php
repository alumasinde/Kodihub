<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use App\Core\Http\HttpException;
use App\Modules\Accounts\User;
use App\Modules\Buildings\Building;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Seo\Slug;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;

/**
 * Listing writes. Same rule as buildings: the caretaker owns the building the unit
 * is in, staff need building.manage (design §8).
 *
 * Status rules (design §8): a field-verified post goes straight to 'active'; every
 * other post lands in 'pending_review' until moderation (M16) or a renewal proves
 * it. Duplicate checks can also push a trusted post back into review.
 * last_verified_at stamps when it went live.
 */
final class ListingService
{
    /** Posts per rolling 24 hours (design §8): probation, then trusted. Staff are not capped. */
    public const PROBATION_DAILY_LIMIT = 5;
    public const TRUSTED_DAILY_LIMIT = 50;
    /** Approved listings that end probation (design §8). */
    public const TRUSTED_SCORE = 3;

    public function __construct(
        private readonly ListingRepository $listings,
        private readonly UploadRepository $uploads,
        private readonly DuplicateGuard $duplicates,
        private readonly LookupService $lookups,
        private readonly PublicId $publicIds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    public function create(User $actor, Building $building, ListingData $data, AuditActor $auditActor): Listing
    {
        $this->assertCanList($actor, $building);
        $now = $this->clock->now();

        // Staff posts go live at once; a caretaker earns auto-live at 3 approved
        // listings (design §8 probation). Everyone else waits for review.
        $fieldVerified = $actor->hasPermission('listing.verify');
        $status = $fieldVerified || $actor->trustScore >= self::TRUSTED_SCORE ? 'active' : 'pending_review';

        return $this->listings->transaction(function () use ($building, $data, $actor, $now, $fieldVerified, $status, $auditActor): Listing {
            if (!$fieldVerified) {
                $this->assertUnderDailyCap($actor, $status === 'pending_review', $now);
            }
            $categoryId = $this->lookups->id(LookupTable::PROPERTY_CATEGORIES, $data->categoryCode);

            // Anti-fraud #4 (M16): another account's identical unit or reused
            // photos push this post into the review queue.
            $flags = [];
            if (($dup = $this->duplicates->duplicate($building->id, $categoryId, $data->rent, $data->floor, $actor->id)) !== null) {
                $flags[] = ['duplicate', 'Matches ' . $dup];
            }

            $listing = $this->listings->create(
                $this->publicIds->generate(), $building->id, $categoryId, $status, $data, $actor->id, $now, $fieldVerified,
            );
            $phashes = $this->attachPhotos($listing->id, $actor->id, $data->photoIds, $now);
            if (($reuse = $this->duplicates->photoReuse($phashes, $actor->id)) !== null) {
                $flags[] = ['photo_reuse', 'Same photo as ' . $reuse];
            }
            if ($flags !== []) {
                if ($status === 'active') {
                    $status = 'pending_review';
                    $this->listings->setStatus($listing->id, $status, $actor->id, $now);
                }
                foreach ($flags as [$code, $detail]) {
                    $this->duplicates->flag($listing->id, $code, $detail, $now);
                }
                $this->audit->record('listing.flagged', 'listing', $listing->publicId, [
                    'flags' => array_column($flags, 0),
                ], $auditActor);
            }
            $this->audit->record('listing.created', 'listing', $listing->publicId, [
                'building_id' => $building->id,
                'category' => $data->categoryCode,
                'status' => $status,
                'rent' => $data->rent,
                'move_in_cost' => $listing->moveInCost(),
            ], $auditActor);

            return $this->listings->findByPublicId($listing->publicId) ?? $listing;
        });
    }

    /**
     * Same fields as the post form except the building — a unit can't move buildings.
     * Status rules (design §8): editing a 'rejected' listing resubmits it to the
     * queue; a probation caretaker's edit of a live listing goes back to review so
     * approved content can't be swapped for something else; fraud flags pull a live
     * listing down the same way they hold a new post. Everything else stays put.
     */
    public function update(User $actor, Listing $listing, Building $building, ListingData $data, AuditActor $auditActor): Listing
    {
        $this->assertCanList($actor, $building);
        $now = $this->clock->now();
        $trusted = $actor->hasPermission('listing.verify') || $actor->trustScore >= self::TRUSTED_SCORE;

        return $this->listings->transaction(function () use ($actor, $listing, $building, $data, $now, $trusted, $auditActor): Listing {
            $before = $listing->auditState();
            $categoryId = $this->lookups->id(LookupTable::PROPERTY_CATEGORIES, $data->categoryCode);
            $fresh = $this->listings->update($listing, $categoryId, $data, $actor->id, $now);

            $removed = $this->listings->removePhotos($fresh->id, $data->removePhotoIds);
            $phashes = $this->attachPhotos($fresh->id, $actor->id, $data->photoIds, $now, count($fresh->photoKeys) - $removed);

            // Same checks as create: the edited unit may now be a clone of another
            // account's listing, and the new photos may be reused.
            $flags = [];
            if (($dup = $this->duplicates->duplicate($building->id, $categoryId, $data->rent, $data->floor, $actor->id)) !== null) {
                $flags[] = ['duplicate', 'Matches ' . $dup];
            }
            if (($reuse = $this->duplicates->photoReuse($phashes, $actor->id)) !== null) {
                $flags[] = ['photo_reuse', 'Same photo as ' . $reuse];
            }
            foreach ($flags as [$code, $detail]) {
                $this->duplicates->flag($fresh->id, $code, $detail, $now);
            }

            $status = $fresh->statusCode;
            $toReview = $status === 'rejected'
                || ($status === 'active' && (!$trusted || $flags !== []));
            if ($toReview) {
                $this->listings->setStatus($fresh->id, 'pending_review', $actor->id, $now);
            }
            $fresh = $this->listings->findByPublicId($fresh->publicId) ?? $fresh;

            $diff = AuditLogger::diff($before, $fresh->auditState());
            if ($diff !== []) {
                $this->audit->record('listing.updated', 'listing', $fresh->publicId, $diff, $auditActor);
            }
            if ($flags !== []) {
                $this->audit->record('listing.flagged', 'listing', $fresh->publicId, [
                    'flags' => array_column($flags, 0),
                ], $auditActor);
            }

            return $fresh;
        });
    }

    /**
     * Ready uploads from photos[] — must belong to the actor and be unattached.
     *
     * @param list<string> $photoIds
     * @param int          $sortBase Photos already on the unit (edit appends after them).
     * @return list<string> The attached photos' perceptual hashes (for the reuse check).
     */
    public function attachPhotos(int $listingId, int $actorId, array $photoIds, \DateTimeImmutable $now, int $sortBase = 0): array
    {
        $phashes = [];
        $sort = $sortBase;
        foreach ($photoIds as $publicId) {
            $upload = $this->uploads->find($publicId);
            if ($upload === null || $upload->userId !== $actorId || $upload->status !== 'ready' || $upload->resultKey === null) {
                throw HttpException::badRequest('One of the photos is not ready or not yours.');
            }
            $driverId = $this->lookups->id(LookupTable::STORAGE_DRIVERS, $upload->driver);
            $this->listings->addPhoto(
                $listingId, $driverId, $upload->resultKey, $upload->width, $upload->height,
                $upload->bytes, $upload->phash, $upload->gpsLat, $upload->gpsLng, $sort++, $now,
            );
            $this->uploads->markAttached($upload->id, $now);
            if ($upload->phash !== null) {
                $phashes[] = $upload->phash;
            }
        }

        return $phashes;
    }

    /**
     * The database is the source of truth for the cap (the route limiter is a cheap
     * first line that a cache flush resets). The poster row is locked first, so
     * parallel submits queue up and each one sees the others' inserts.
     */
    private function assertUnderDailyCap(User $actor, bool $onProbation, \DateTimeImmutable $now): void
    {
        $limit = $onProbation ? self::PROBATION_DAILY_LIMIT : self::TRUSTED_DAILY_LIMIT;
        $this->listings->lockPoster($actor->id);
        $posted = $this->listings->postedSince($actor->id, $now->modify('-1 day'));
        if ($posted['count'] < $limit) {
            return;
        }

        // Retry once the oldest post in the window is 24 hours old.
        $retryAfter = $posted['oldest'] !== null
            ? $posted['oldest']->modify('+1 day')->getTimestamp() - $now->getTimestamp()
            : 3600;

        throw HttpException::tooMany($retryAfter, $onProbation
            ? 'New accounts can post ' . self::PROBATION_DAILY_LIMIT . ' listings a day while the first ones are reviewed. Try again tomorrow.'
            : 'You have reached ' . self::TRUSTED_DAILY_LIMIT . ' listings today. Try again tomorrow.');
    }

    /** Own the building, or staff with building.manage. */
    private function assertCanList(User $actor, Building $building): void
    {
        if ($building->caretakerUserId === $actor->id || $actor->hasPermission('building.manage')) {
            return;
        }

        throw HttpException::forbidden('You can only list units in your own buildings.');
    }

    /** The public detail URL (slug is decorative; wrong slugs 301 to it). */
    public static function canonicalPath(Listing $listing): string
    {
        return '/l/' . $listing->publicId . '/' . Slug::make($listing->categoryLabel . ' ' . $listing->areaName);
    }
}
