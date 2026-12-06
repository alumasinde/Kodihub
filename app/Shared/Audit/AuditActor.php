<?php

declare(strict_types=1);

namespace App\Shared\Audit;

use App\Core\Http\Request;
use App\Core\Security\Hasher;

/** Who did it: a signed-in user from a request, or the system (console, worker). */
final class AuditActor
{
    private const UA_MAX = 255;

    public function __construct(
        public readonly ?int $userId,
        public readonly ?string $ipHash,
        public readonly ?string $userAgent,
    ) {
    }

    public static function system(string $source = 'console'): self
    {
        return new self(null, null, 'system:' . preg_replace('/[^a-z0-9_.-]/', '', strtolower($source)));
    }

    /** The IP is stored only as a keyed hash (privacy rule); the user agent is cleaned and cut. */
    public static function fromRequest(Request $request, Hasher $hasher, ?int $userId = null): self
    {
        $ua = $request->header('User-Agent');
        $ua = $ua === null ? null : mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $ua), 0, self::UA_MAX);

        return new self($userId, $hasher->keyed('ip|' . $request->clientIp()), $ua === '' ? null : $ua);
    }
}
