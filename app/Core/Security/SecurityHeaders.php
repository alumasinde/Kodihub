<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Http\Middleware;
use App\Core\Http\Request;
use App\Core\Http\Response;

final class SecurityHeaders implements Middleware
{
    /**
     * @param bool  $https     Send HSTS only when the site is served over TLS.
     * @param string $tileHost Map tile host allowed in img-src ('' for none).
     * @param bool   $turnstile Allow Cloudflare Turnstile's script and frame origins.
     * @param bool   $noindex  Staging/dev: X-Robots-Tag on every response (design §15).
     */
    public function __construct(
        private readonly bool $https,
        private readonly string $tileHost,
        private readonly bool $turnstile = false,
        private readonly bool $noindex = false,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $nonce = base64_encode(random_bytes(16));
        $response = $next($request->withAttribute('csp_nonce', $nonce));

        $imgSrc = "'self' data:";
        if ($this->tileHost !== '') {
            $imgSrc .= " https://{$this->tileHost} https://*.{$this->tileHost}";
        }

        $scriptSrc = "'self' 'nonce-{$nonce}'";
        $frameSrc = "'none'";
        if ($this->turnstile) {
            $scriptSrc .= ' https://challenges.cloudflare.com';
            $frameSrc = 'https://challenges.cloudflare.com';
        }

        $response
            ->withHeader('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src {$scriptSrc}",
                "style-src 'self'",
                "img-src {$imgSrc}",
                "connect-src 'self'",
                "font-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-src {$frameSrc}",
                "frame-ancestors 'none'",
            ]))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'geolocation=(self), camera=(self)');

        if ($this->https) {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($this->noindex) {
            $response->withHeader('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
