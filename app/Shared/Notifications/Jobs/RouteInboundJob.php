<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Jobs;

use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Support\Phone;

/**
 * 'notification.inbound': offers a stored reply to each module router in turn.
 * When none claims it, the sender gets the short help text (it counts toward the daily cap,
 * so a chatty sender cannot make us send without limit).
 */
final class RouteInboundJob implements JobHandler
{
    /** @param list<InboundRouter> $routers */
    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationService $notifications,
        private readonly SmsKeywords $keywords,
        private readonly array $routers,
    ) {
    }

    public function handle(Job $job): void
    {
        $inbound = $this->repo->findInbound($job->int('id'));
        $phone = $inbound === null ? null : Phone::tryParse($inbound['sender']);
        if ($inbound === null || $phone === null) {
            return;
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
