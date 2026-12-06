<?php

declare(strict_types=1);

namespace App\Core\Security;

final class Turnstile
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function __construct(
        private readonly string $secret,
        private readonly string $siteKey,
        private readonly string $env,
    ) {
    }

    public function siteKey(): string
    {
        return $this->siteKey;
    }

    /**
     * Empty secret means Turnstile is not configured: allowed only outside
     * production, so a missing key can never silently open the live site.
     */
    public function verify(?string $token, string $ip): bool
    {
        if ($this->secret === '') {
            return $this->env !== 'production';
        }

        if ($token === null || $token === '') {
            return false;
        }

        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => http_build_query([
                'secret' => $this->secret,
                'response' => $token,
                'remoteip' => $ip,
            ]),
            'timeout' => 5,
            'ignore_errors' => true,
        ]]);

        $raw = @file_get_contents(self::VERIFY_URL, false, $context);
        if ($raw === false) {
            return false;
        }

        $data = json_decode($raw, true);

        return is_array($data) && ($data['success'] ?? false) === true;
    }
}
