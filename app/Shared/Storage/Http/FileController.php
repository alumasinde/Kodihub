<?php

declare(strict_types=1);

namespace App\Shared\Storage\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\StorageManager;

/**
 * GET /files/{key} for the local and MySQL drivers (R2 photos are served from R2_PUBLIC_URL).
 * Only processed photos are served, never incoming/ files: those are unchecked user bytes.
 * Keys never change content, so responses are cached for a year.
 */
final class FileController
{
    private const SERVABLE = '#^photos/[0-9A-HJKMNP-TV-Z]{26}(?:_thumb)?\.webp$#';

    public function __construct(private readonly StorageManager $storage)
    {
    }

    /** @param array<string, string> $vars */
    public function show(Request $request, array $vars): Response
    {
        $key = $vars['key'] ?? '';
        if (preg_match(self::SERVABLE, $key) !== 1) {
            throw HttpException::notFound();
        }

        $etag = '"' . substr(hash('sha256', $key), 0, 32) . '"';
        $headers = [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'ETag' => $etag,
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if ($request->header('If-None-Match') === $etag) {
            return new Response('', 304, $headers);
        }

        foreach ($this->storage->codes() as $code) {
            if (!in_array($code, ['local', 'mysql'], true)) {
                continue; // served by their own domain, never proxied through PHP
            }
            try {
                $data = $this->storage->driver($code)->get($key);
            } catch (FileNotFound) {
                continue;
            }

            return new Response($data, 200, $headers + [
                'Content-Type' => 'image/webp',
                'Content-Length' => (string) strlen($data),
                'Content-Disposition' => 'inline',
            ]);
        }

        throw HttpException::notFound();
    }
}
