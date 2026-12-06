<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Security\Ip;

/**
 * Provider callbacks: the caller's IP must be allow-listed and the URL must carry the shared
 * secret (?secret=…, as Africa's Talking cannot sign requests). An empty secret is accepted
 * only outside production, so a missing setting can never open the live webhook.
 */
final class WebhookGuard
{
    /** @param list<string> $allowedIps IPs or CIDRs */
    public function __construct(
        private readonly array $allowedIps,
        private readonly string $secret,
        private readonly string $env,
    ) {
    }

    public function check(Request $request): void
    {
        $ip = $request->clientIp();
        if (!Ip::inAnyCidr($ip, $this->allowedIps)) {
            throw HttpException::forbidden('Webhook caller not allowed.');
        }

        if ($this->secret === '') {
            if ($this->env === 'production') {
                throw HttpException::forbidden('Webhook secret is not configured.');
            }

            return;
        }

        $given = $request->query['secret'] ?? $request->header('X-Webhook-Secret') ?? '';
        if (!hash_equals($this->secret, $given)) {
            throw HttpException::forbidden('Bad webhook secret.');
        }
    }
}
