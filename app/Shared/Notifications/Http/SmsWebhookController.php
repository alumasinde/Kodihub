<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Notifications\InboundSms;
use App\Shared\Notifications\InboundSmsService;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Africa's Talking callbacks (form-encoded POSTs):
 *   /hooks/sms/inbound   id, from, to, text, date, linkId
 *   /hooks/sms/delivery  id, status, failureReason
 * Repeats are harmless: both are keyed on the provider's message id.
 */
final class SmsWebhookController
{
    private const TEXT_MAX = 1600;
    private const REF_MAX = 120;
    private const SENDER_MAX = 60;

    public function __construct(
        private readonly WebhookGuard $guard,
        private readonly InboundSmsService $inbound,
        private readonly NotificationRepository $repo,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, string> $vars */
    public function inbound(Request $request, array $vars): Response
    {
        $this->guard->check($request);

        $ref = self::field($request, 'id', self::REF_MAX);
        $from = self::field($request, 'from', self::SENDER_MAX);
        if ($ref === '' || $from === '') {
            throw HttpException::badRequest('id and from are required.');
        }

        $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', (string) $request->input('text', ''));
        $stored = $this->inbound->receive(new InboundSms(
            $ref,
            $from,
            mb_substr($text, 0, self::TEXT_MAX),
            $this->receivedAt($request->input('date')),
        ));

        return Response::json(['status' => $stored ? 'stored' : 'duplicate']);
    }

    /** @param array<string, string> $vars */
    public function delivery(Request $request, array $vars): Response
    {
        $this->guard->check($request);

        $ref = self::field($request, 'id', self::REF_MAX);
        $status = self::field($request, 'status', 40);
        if ($ref === '' || $status === '') {
            throw HttpException::badRequest('id and status are required.');
        }

        // Sent, Submitted and Buffered are steps on the way; only final states are recorded.
        $updated = match ($status) {
            'Success' => $this->repo->recordDelivery($ref, true, null, $this->clock->now()),
            'Failed', 'Rejected', 'Expired', 'AbsentSubscriber' => $this->repo->recordDelivery(
                $ref,
                false,
                trim($status . ' ' . self::field($request, 'failureReason', 120)),
                $this->clock->now(),
            ),
            default => false,
        };

        return Response::json(['status' => $updated ? 'recorded' : 'ignored']);
    }

    private static function field(Request $request, string $name, int $max): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $request->input($name, '')));

        return mb_substr($value, 0, $max);
    }

    /** Provider time if it parses and is not in the future; otherwise now. */
    private function receivedAt(?string $date): DateTimeImmutable
    {
        $now = $this->clock->now();
        if ($date === null || $date === '' || strlen($date) > 40) {
            return $now;
        }

        try {
            $at = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            return $now;
        }

        return $at > $now ? $now : $at;
    }
}
