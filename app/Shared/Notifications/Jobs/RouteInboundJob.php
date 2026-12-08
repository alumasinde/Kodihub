<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Jobs;

use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\PayloadRouter;
use App\Shared\Notifications\Recipient;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Support\Phone;

/**
 * 'notification.inbound': answers one stored message (SMS or WhatsApp).
 *
 * 1. A WhatsApp button tap: the payload must verify for the sender's phone (ButtonPayload),
 *    then the router for its kind decides. A forged or copied payload is treated as text.
 * 2. Media on WhatsApp (a photo, a voice note…): we do not read it; a short reply says so.
 * 3. Text: offered to each module router in turn.
 * When none claims it, the sender gets the short help text (it counts toward the daily cap,
 * so a chatty sender cannot make us send without limit).
 */
final class RouteInboundJob implements JobHandler
{
    /** @var array<string, PayloadRouter> */
    private readonly array $payloadRouters;

    /**
     * @param list<InboundRouter> $routers
     * @param list<PayloadRouter> $payloadRouters
     */
    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationService $notifications,
        private readonly SmsKeywords $keywords,
        private readonly array $routers,
        array $payloadRouters = [],
        private readonly ?ButtonPayload $payloads = null,
    ) {
        $byKind = [];
        foreach ($payloadRouters as $router) {
            $byKind[$router->kind()] = $router;
        }
        $this->payloadRouters = $byKind;
    }

    public function handle(Job $job): void
    {
        $inbound = $this->repo->findInbound($job->int('id'));
        $phone = $inbound === null ? null : Phone::tryParse($inbound['sender']);
        if ($inbound === null || $phone === null) {
            return;
        }

        $payload = $inbound['payload'];
        if ($payload !== null && str_starts_with($payload, 'media:')) {
            $this->notifications->send(Recipient::phone($phone), 'whatsapp_media');

            return;
        }
        if ($payload !== null && $this->payloads !== null) {
            $tap = $this->payloads->verify($payload, $phone->e164());
            $router = $tap === null ? null : ($this->payloadRouters[$tap['kind']] ?? null);
            if ($tap !== null && $router !== null && $router->routePayload($inbound['id'], $phone, $tap['id'], $tap['answer'])) {
                return;
            }
        }

        $text = $this->keywords->normalise($inbound['body']);
        foreach ($this->routers as $router) {
            if ($router->route($inbound['id'], $phone, $text)) {
                return;
            }
        }

        $this->notifications->send(Recipient::phone($phone), 'help');
    }
}
