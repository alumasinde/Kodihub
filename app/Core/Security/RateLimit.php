<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Http\HttpException;
use App\Core\Http\Middleware;
use App\Core\Http\ParametrizedMiddleware;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;

/**
 * Sliding-window rate limiting. Routes pick a policy with 'rate:name';
 * each policy is a list of {limit, window, scope} rules from config.
 */
final class RateLimit implements ParametrizedMiddleware
{
    /** @param array<string, list<array{limit: int, window: int, scope: string}>> $policies */
    public function __construct(
        private readonly RateStore $store,
        private readonly Hasher $hasher,
        private readonly array $policies,
        private readonly string $policy = 'default',
    ) {
    }

    public function with(string $param): Middleware
    {
        return new self($this->store, $this->hasher, $this->policies, $param);
    }

    public function handle(Request $request, callable $next): Response
    {
        foreach ($this->policies[$this->policy] ?? [] as $rule) {
            $scope = $this->scopeKey($rule['scope'], $request);
            // The window is part of the key: two rules on one scope (20/hour + 60/day) count separately.
            $key = 'rl:' . $this->hasher->keyed($this->policy . '|' . $rule['scope'] . '|' . (int) $rule['window'] . '|' . $scope);

            if ($this->store->hit($key, (int) $rule['window']) > (int) $rule['limit']) {
                throw HttpException::tooMany((int) $rule['window']);
            }
        }

        return $next($request);
    }

    private function scopeKey(string $scope, Request $request): string
    {
        $ip = Ip::rateLimitKey($request->clientIp());

        return match ($scope) {
            'ip' => $ip,
            'visitor' => $this->hasher->visitor($request->clientIp(), $request->header('User-Agent') ?? ''),
            'phone' => $request->input('phone') ?? $ip,
            'email' => is_string($email = $request->input('email')) && trim($email) !== '' ? 'e:' . mb_strtolower(trim($email)) : $ip,
            'user' => $this->userKey($request) ?? $ip,
            default => $ip,
        };
    }

    private function userKey(Request $request): ?string
    {
        $session = $request->attribute('session');
        if (!$session instanceof Session) {
            return null;
        }

        $userId = $session->get('user_id');

        return is_scalar($userId) ? 'u:' . $userId : null;
    }
}
