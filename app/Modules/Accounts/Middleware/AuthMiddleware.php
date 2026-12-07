<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Middleware;

use App\Core\Http\Middleware;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Http\HttpException;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Shared\Support\Clock;
use App\Shared\Support\Time;

/**
 * Route middleware 'auth': resolves the signed-in user, checks the session row
 * (idle timeout + not suspended), touches last_seen_at, and attaches 'user' and
 * 'user_id' request attributes. Anonymous GETs redirect to /login; htmx requests
 * get HX-Redirect (a 303 inside the XHR would only retarget the swap); other
 * anonymous writes get 401.
 *
 * Registered a second time as 'auth_optional' ($required = false): public pages that
 * show more to a signed-in owner (a listing preview) get the user when there is one,
 * and anonymous visitors pass through untouched.
 */
final class AuthMiddleware implements Middleware
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuthSessionRepository $sessions,
        private readonly AuthService $auth,
        private readonly Clock $clock,
        private readonly bool $required = true,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $session = $request->attribute('session');
        $user = $session instanceof Session ? $this->resolve($session) : null;

        if ($user === null && !$this->required) {
            return $next($request);
        }
        if ($user === null) {
            $login = '/login';
            if (strtoupper($request->method) === 'GET') {
                $target = $request->path;
                if ($request->query !== []) {
                    $target .= '?' . http_build_query($request->query);
                }
                $login .= '?next=' . rawurlencode($target);
            }

            if ($request->isHtmx()) {
                return Response::noContent()->withHeader('HX-Redirect', $login);
            }
            if (strtoupper($request->method) === 'GET') {
                return Response::redirect($login);
            }

            throw HttpException::unauthorized('Sign in first.');
        }

        $request->withAttribute('user', $user)->withAttribute('user_id', $user->id);

        $response = $next($request);
        if ($this->required) {
            // Account pages: never cached by browsers or proxies, never indexed (design §17).
            $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    private function resolve(Session $session): ?User
    {
        $userId = $session->get('user_id');
        if (!is_scalar($userId)) {
            return null;
        }

        $row = $this->sessions->find($session->id());
        if ($row === null || (int) $row['user_id'] !== (int) $userId) {
            return null; // signed out on another device, or the row was pruned
        }

        $user = $this->users->find((int) $userId);
        if ($user === null || $user->isSuspended()) {
            $this->sessions->delete($session->id());

            return null;
        }

        $now = $this->clock->now();
        $idle = $this->auth->idleSeconds($user);
        if (Time::fromDb((string) $row['last_seen_at']) < $now->modify("-{$idle} seconds")
            || Time::fromDb((string) $row['expires_at']) <= $now) {
            $this->sessions->delete($session->id());

            return null;
        }

        $this->sessions->touch($session->id(), $now, $now->modify("+{$idle} seconds"));

        return $user;
    }
}
