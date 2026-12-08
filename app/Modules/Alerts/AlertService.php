<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use DateInterval;

/**
 * Renter alerts (design §16): sign-up with a double opt-in, YES to confirm, the manage page's
 * actions, and expiry. Every refusal that could tell a stranger something about a number
 * (already asked, opted out, too many unanswered asks) looks exactly like success.
 */
final class AlertService
{
    /** A repeat sign-up within this many minutes updates the pending ask and sends nothing. */
    public const REPEAT_MINUTES = 10;
    /** A YES counts for a sign-up this recent. */
    public const CONFIRM_HOURS = 48;
    /** After this many unanswered asks in 30 days, that number gets no more. */
    public const MAX_UNANSWERED = 3;
    public const MAX_ACTIVE = 3;
    public const LIFETIME_DAYS = 60;

    public const ACTIONS = ['pause', 'resume', 'extend', 'stop'];

    public function __construct(
        private readonly AlertRepository $alerts,
        private readonly NotificationService $notifications,
        private readonly NotificationRepository $notificationRepo,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly string $appUrl,
        #[\SensitiveParameter] private readonly string $appKey,
    ) {
    }

    /**
     * POST /alerts. Always ends in "check your phone"; whether a message went is not said.
     *
     * @param 'sms'|'whatsapp' $channel
     */
    public function subscribe(string $firstName, string $lastName, Phone $phone, string $channel, AlertCriteria $criteria, AuditActor $actor): void
    {
        $now = $this->clock->now();
        $e164 = $phone->e164();
        if ($this->notificationRepo->isSuppressed('sms', $e164)) {
            return; // replied STOP: a new sign-up from the web must not reach them
        }

        $ask = $this->alerts->transaction(function () use ($firstName, $lastName, $e164, $channel, $criteria, $now): ?int {
            $subscriberId = $this->alerts->upsertSubscriber($firstName, $lastName, $e164, $channel, $now);
            $subscriber = $this->alerts->subscriberByPhone($e164, true);
            assert($subscriber instanceof AlertSubscriber);

            if ($this->alerts->unansweredSince($subscriberId, $now->modify('-30 days')) >= self::MAX_UNANSWERED) {
                return null;
            }
            $recent = $now->modify('-' . self::REPEAT_MINUTES . ' minutes');
            $pending = $this->alerts->pendingAlert($subscriberId, $recent);
            if ($pending !== null && $subscriber->confirmSentAt !== null && $subscriber->confirmSentAt >= $recent) {
                $this->alerts->replacePending($pending->id, $criteria, $now);

                return null;
            }

            $this->alerts->endPending($subscriberId, $now);
            $alertId = $this->alerts->createAlert($subscriberId, $criteria, $now);
            $this->alerts->markConfirmSent($subscriberId, $now);

            return $alertId;
        });

        $this->audit->record('alert.signup', 'alert', (string) ($ask ?? 0), [
            'phone' => AlertSubscriber::mask($e164),
            'asked' => $ask !== null,
            'label' => $criteria->label,
        ], $actor);
        if ($ask === null) {
            return;
        }

        // After commit. On WhatsApp the ask has a "Yes, alert me" button; by SMS, reply YES.
        $this->notifications->send(
            Recipient::subscriber($phone, $channel === 'whatsapp'),
            'alert_confirm',
            ['label' => $criteria->label, 'ref' => $ask],
        );
    }

    /**
     * YES by text (the phone's newest pending ask) or the WhatsApp button (that ask exactly).
     * True when the reply was about alerts.
     */
    public function confirm(Phone $from, int $inboundId, ?int $alertId = null): bool
    {
        $now = $this->clock->now();
        $subscriber = $this->alerts->subscriberByPhone($from->e164());
        if ($subscriber === null) {
            return false;
        }
        $since = $now->modify('-' . self::CONFIRM_HOURS . ' hours');
        if ($alertId === null) {
            $alert = $this->alerts->pendingAlert($subscriber->id, $since);
        } else {
            $alert = $this->alerts->findAlert($alertId);
            if ($alert === null || $alert->subscriberId !== $subscriber->id) {
                return false;
            }
            if ($alert->confirmedAt !== null || $alert->endedAt !== null || $alert->createdAt < $since) {
                return true; // an old or repeated tap: nothing to do, no help text
            }
        }
        if ($alert === null) {
            return false;
        }
        $recipient = Recipient::subscriber($from, $subscriber->channel === 'whatsapp');
        $token = $this->token($subscriber);

        if ($this->alerts->activeCount($subscriber->id, $now) >= self::MAX_ACTIVE) {
            $this->alerts->end($alert->id, $now);
            $this->notifications->send($recipient, 'alert_full', ['link' => $this->manageUrl($token)]);

            return true;
        }

        $channel = $this->notificationRepo->inboundChannel($inboundId) ?? 'sms';
        $confirmed = $this->alerts->transaction(function () use ($subscriber, $alert, $from, $channel, $token, $now): bool {
            $consentId = $this->alerts->activeConsentId($subscriber->id) ?? $this->alerts->insertConsent($from->e164(), $channel, $now);
            $this->alerts->confirmSubscriber($subscriber->id, $consentId, self::hash($token), $now);

            return $this->alerts->confirmAlert($alert->id, $now, $now->add(new DateInterval('P' . self::LIFETIME_DAYS . 'D')));
        });
        if (!$confirmed) {
            return true;
        }

        $this->audit->record('alert.confirmed', 'alert', (string) $alert->id, [
            'phone' => AlertSubscriber::mask($from->e164()),
            'channel' => $channel,
            'inbound' => $inboundId,
        ], AuditActor::system($channel));
        $this->notifications->send($recipient, 'alert_on', ['label' => $alert->label, 'link' => $this->manageUrl($token)]);

        return true;
    }

    public function subscriberForToken(string $token): ?AlertSubscriber
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $subscriber = $this->alerts->subscriberByTokenHash(self::hash($token));
        // The stored hash is of the token we derive: a match is constant-time by construction.
        return $subscriber !== null && hash_equals($this->token($subscriber), $token) ? $subscriber : null;
    }

    /** Pause, resume, extend 60 days, or stop one alert from the manage page. */
    public function change(AlertSubscriber $subscriber, int $alertId, string $action, AuditActor $actor): bool
    {
        if (!in_array($action, self::ACTIONS, true)) {
            return false;
        }
        $now = $this->clock->now();
        if ($action === 'resume' || $action === 'extend') {
            // Only while consent stands: STOP ends alerts, and the web cannot undo a STOP.
            if ($this->alerts->activeConsentId($subscriber->id) === null) {
                return false;
            }
        }
        $changed = $this->alerts->change($alertId, $subscriber->id, $action, $now, $now->add(new DateInterval('P' . self::LIFETIME_DAYS . 'D')));
        if ($changed) {
            $this->audit->record('alert.' . $action, 'alert', (string) $alertId, ['via' => 'manage_page'], $actor);
        }

        return $changed;
    }

    /** Ends alerts whose 60 days are up, with one alert_ended message each. */
    public function expire(int $limit): int
    {
        $now = $this->clock->now();
        $ended = 0;
        foreach ($this->alerts->dueToExpire($now, $limit) as $due) {
            if (!$this->alerts->end($due['id'], $now)) {
                continue;
            }
            $ended++;
            $subscriber = $this->alerts->subscriberById($due['subscriber_id']);
            $phone = $subscriber === null ? null : Phone::tryParse($subscriber->phoneE164);
            if ($subscriber !== null && $phone !== null && $this->alerts->activeConsentId($subscriber->id) !== null) {
                $this->notifications->send(Recipient::subscriber($phone, $subscriber->channel === 'whatsapp'), 'alert_ended', ['label' => $due['label'], 'link' => rtrim($this->appUrl, '/') . '/map']);
            }
            $this->audit->record('alert.expired', 'alert', (string) $due['id'], [], AuditActor::system('alerts'));
        }

        return $ended;
    }

    /**
     * The manage link's secret: derived from APP_KEY and the subscriber, so every message can
     * carry it while the database holds only its sha256 (a database copy alone opens nothing).
     */
    public function token(AlertSubscriber $subscriber): string
    {
        $raw = hash_hmac('sha256', 'alert-manage|' . $subscriber->id . '|' . $subscriber->phoneE164, $this->appKey, true);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function manageUrl(string $token): string
    {
        return rtrim($this->appUrl, '/') . '/a/' . $token;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
