<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Loads the session from the cookie, exposes it as the 'session' request
 * attribute, then saves and refreshes the cookie only when it earned it.
 */
final class SessionMiddleware implements Middleware
{
    public function __construct(
        private readonly SessionStore $store,
        private readonly string $cookieName,
        private readonly bool $secure,
        private readonly int $ttl,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $cookie = $request->cookies[$this->cookieName] ?? null;
        $id = is_string($cookie) && preg_match('/^[a-f0-9]{32}$/', $cookie) === 1 ? $cookie : null;
        $record = $id !== null ? $this->store->read($id) : null;

        $session = new Session(
            $this->store,
            $record['id'] ?? $id ?? $this->store->newId(),
            $record['data'] ?? [],
            $this->ttl,
            $record !== null,
        );

        $response = $next($request->withAttribute('session', $session));

        if ($session->isDestroyed()) {
            $session->save();
            $response->withCookie($this->cookieName, '', [
                'expires' => 1,
                'secure' => $this->secure,
                'httpOnly' => true,
                'sameSite' => 'Lax',
            ]);
        } elseif ($session->isDirty() || $session->existed()) {
            $session->save();
            $response->withCookie($this->cookieName, $session->id(), [
                'maxAge' => $this->ttl,
                'secure' => $this->secure,
                'httpOnly' => true,
                'sameSite' => 'Lax',
            ]);
        }

        return $response;
    }
}
