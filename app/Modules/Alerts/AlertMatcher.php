<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Storage\Storage;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;

/**
 * `alerts:send` (every 5 minutes): listings that went live in the last day × active alerts.
 *
 * - One message per subscriber per run: one match → alert_match (with the listing's photo on
 *   WhatsApp), several → alert_matches (a count and the manage link).
 * - At most DAILY_MAX alert messages per subscriber a day, on top of the shared daily cap and
 *   quiet hours; whatever waits goes in a later run, while it is less than a day old.
 * - A run stops after $maxPerRun messages; the next run carries on.
 * - alert_deliveries is unique per (alert, listing): nothing is ever sent twice. Deliveries
 *   are written only for messages that were queued, so a capped message is tried again.
 */
final class AlertMatcher
{
    public const DAILY_MAX = 2;
    /** How far back a run looks: a listing that waited a whole day is not news any more. */
    private const LOOKBACK = '-24 hours';

    public function __construct(
        private readonly AlertRepository $alerts,
        private readonly AlertService $service,
        private readonly ListingRepository $listings,
        private readonly NotificationService $notifications,
        private readonly Storage $storage,
        private readonly Clock $clock,
        private readonly string $appUrl,
    ) {
    }

    /** @return array{matched: int, sent: int} */
    public function run(int $maxPerRun = 500): array
    {
        $now = $this->clock->now();
        $since = $now->modify(self::LOOKBACK);
        $runId = $this->alerts->startRun($now, $since);

        $rows = $this->alerts->matches($since, $now, $now->modify('-' . Listing::LIVE_DAYS . ' days'), 5000);
        $bySubscriber = [];
        foreach ($rows as $row) {
            $bySubscriber[$row['subscriber_id']][] = $row;
        }

        $sent = 0;
        foreach ($bySubscriber as $subscriberId => $matches) {
            if ($sent >= $maxPerRun) {
                break;
            }
            if ($this->alerts->sentSince($subscriberId, $now->modify('-24 hours')) >= self::DAILY_MAX) {
                continue;
            }
            $subscriber = $this->alerts->subscriberById($subscriberId);
            $phone = $subscriber === null ? null : Phone::tryParse($subscriber->phoneE164);
            if ($subscriber === null || $phone === null) {
                continue;
            }
            if ($this->send($subscriber, $phone, $matches)) {
                $sent++;
            }
        }

        $this->alerts->finishRun($runId, count($rows), $sent, $this->clock->now());

        return ['matched' => count($rows), 'sent' => $sent];
    }

    /** @param non-empty-list<array{alert_id: int, subscriber_id: int, label: string, listing_id: int}> $matches */
    private function send(AlertSubscriber $subscriber, Phone $phone, array $matches): bool
    {
        $listingIds = array_values(array_unique(array_column($matches, 'listing_id')));
        $to = Recipient::subscriber($phone, $subscriber->channel === 'whatsapp');
        $label = $matches[0]['label'];

        if (count($listingIds) === 1) {
            $listing = $this->listings->findById($listingIds[0]);
            if ($listing === null) {
                return false;
            }
            $outcome = $this->notifications->send($to, 'alert_match', [
                'unit' => $listing->categoryLabel . ' in ' . $listing->areaName,
                'rent' => 'KSh ' . number_format($listing->rent) . '/mo',
                'label' => $label,
                'link' => rtrim($this->appUrl, '/') . '/l/' . $listing->publicId,
                'photo' => $this->photoUrl($listing),
            ]);
        } else {
            $outcome = $this->notifications->send($to, 'alert_matches', [
                'count' => count($listingIds),
                'label' => $label,
                'link' => $this->service->manageUrl($this->service->token($subscriber)),
            ]);
        }
        if (!$outcome->queued()) {
            return false; // daily cap or opted out: try again in a later run
        }

        $now = $this->clock->now();
        foreach ($matches as $match) {
            $this->alerts->recordDelivery($match['alert_id'], $match['listing_id'], $outcome->notificationId, $now);
        }
        $this->alerts->markAlertSent($subscriber->id, $now);

        return true;
    }

    /** The first photo's public URL, for the WhatsApp header; '' when there is none. */
    private function photoUrl(Listing $listing): string
    {
        $key = $listing->firstPhoto();
        if ($key === null) {
            return '';
        }
        try {
            $url = $this->storage->url($key);
        } catch (\InvalidArgumentException) {
            return '';
        }

        return str_starts_with($url, '/') ? rtrim($this->appUrl, '/') . $url : $url;
    }
}
