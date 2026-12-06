<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Http\Middleware;
use App\Core\Http\Request;
use App\Core\Http\Response;

/**
 * Trusts X-Forwarded-For only when the immediate peer is a known proxy
 * (Cloudflare). The client is the rightmost untrusted hop: anything earlier
 * can be spoofed.
 */
final class TrustedProxy implements Middleware
{
    /** @param list<string> $proxies CIDRs or plain IPs of our edge proxies */
    public function __construct(private readonly array $proxies)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $ip = $request->ip();
        $xff = $request->header('X-Forwarded-For');

        if ($xff !== null && $this->proxies !== [] && Ip::inAnyCidr($ip, $this->proxies)) {
            $hops = array_values(array_filter(array_map('trim', explode(',', $xff))));

            for ($i = count($hops) - 1; $i >= 0; $i--) {
                if (!Ip::inAnyCidr($hops[$i], $this->proxies)) {
                    $ip = $hops[$i];
                    break;
                }
            }
        }

        return $next($request->withAttribute('client_ip', $ip));
    }
}
