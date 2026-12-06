<?php

declare(strict_types=1);

namespace App\Core\Security;

use App\Core\Http\HttpException;
use App\Core\Http\Middleware;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;

/**
 * A token on every POST form, checked against the session token.
 * Webhooks are skipped by path prefix and verified separately.
 */
final class Csrf implements Middleware
{
    /** @param list<string> $skipPrefixes */
    public function __construct(
        private readonly string $field,
        private readonly array $skipPrefixes,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        if ($request->method !== 'POST' || $this->skipped($request->path)) {
            return $next($request);
        }

        $session = $request->attribute('session');
        $expected = $session instanceof Session ? $session->get('_csrf') : null;
        $provided = $request->input($this->field) ?? $request->header('X-Csrf-Token') ?? '';

        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $provided)) {
            throw HttpException::forbidden('Bad or missing CSRF token.');
        }

        return $next($request);
    }

    private function skipped(string $path): bool
    {
        foreach ($this->skipPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
