<?php

declare(strict_types=1);

namespace App\Shared\Storage\Http;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Storage\Uploads\Upload;
use App\Shared\Storage\Uploads\UploadError;
use App\Shared\Storage\Uploads\UploadOwner;
use App\Shared\Storage\Uploads\UploadService;

/**
 * JSON endpoints behind upload.js:
 *   POST /uploads/sign  size=&type= -> 201 {id, upload: {method, url, headers, field?, direct}, max_bytes, accept, expires_at}
 *   PUT  {presigned R2 URL}       (R2 only: the browser sends the raw file there, nothing else)
 *   POST /uploads/{id}/file       -> 200 {id, status: uploaded}      (local/MySQL: multipart, field "file")
 *   POST /uploads/complete  id=…  -> 202 {id, status: processing}
 *   GET  /uploads/{id}            -> 200 {id, status, url, thumb_url, width, height, error}
 * All POSTs need the CSRF token (X-Csrf-Token header works for multipart).
 */
final class UploadController
{
    /** @param list<string> $accept */
    public function __construct(
        private readonly UploadService $uploads,
        private readonly int $maxBytes,
        private readonly array $accept,
    ) {
    }

    /** @param array<string, string> $vars */
    public function sign(Request $request, array $vars): Response
    {
        return $this->run(function () use ($request): Response {
            $size = $request->input('size');
            $type = $request->input('type');
            $bytes = is_string($size) && preg_match('/^\d{1,10}$/', $size) === 1 ? (int) $size : null;
            $mime = is_string($type) && $type !== '' ? strtolower(substr($type, 0, 60)) : null;
            $upload = $this->uploads->sign($this->owner($request), $bytes, $mime);

            return Response::json([
                'id' => $upload->publicId,
                'status' => $upload->status,
                'expires_at' => $upload->expiresAt->format(DATE_ATOM),
                'upload' => $this->uploads->target($upload),
                'max_bytes' => $this->maxBytes,
                'accept' => $this->accept,
            ], 201);
        });
    }

    /** @param array<string, string> $vars */
    public function file(Request $request, array $vars): Response
    {
        return $this->run(function () use ($request, $vars): Response {
            $owner = $this->owner($request);

            // Over post_max_size PHP drops the whole body; say why instead of "no file".
            $length = (int) ($request->header('Content-Length') ?? 0);
            if ($length > $this->maxBytes + 65536) {
                throw UploadError::rejected('The file is too large.');
            }

            $file = $request->file('file');
            if ($file === null) {
                throw UploadError::rejected('No file was sent.');
            }

            return Response::json($this->present($this->uploads->receive($owner, $vars['id'] ?? '', $file)));
        });
    }

    /** @param array<string, string> $vars */
    public function complete(Request $request, array $vars): Response
    {
        return $this->run(function () use ($request): Response {
            $upload = $this->uploads->complete($this->owner($request), (string) $request->input('id', ''));

            return Response::json($this->present($upload) + ['status_url' => '/uploads/' . $upload->publicId], 202);
        });
    }

    /** @param array<string, string> $vars */
    public function show(Request $request, array $vars): Response
    {
        return $this->run(fn (): Response => Response::json(
            $this->present($this->uploads->status($this->owner($request), $vars['id'] ?? '')),
        ))->withHeader('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function present(Upload $upload): array
    {
        $out = ['id' => $upload->publicId, 'status' => $upload->status];
        if ($upload->status === 'ready' && $upload->resultKey !== null && $upload->thumbKey !== null) {
            $out += [
                'url' => $this->uploads->url($upload, $upload->resultKey),
                'thumb_url' => $this->uploads->url($upload, $upload->thumbKey),
                'width' => $upload->width,
                'height' => $upload->height,
                'has_gps' => $upload->gpsLat !== null,
            ];
        }
        if ($upload->status === 'failed') {
            $out['error'] = $upload->failedReason ?? 'The photo was not accepted.';
        }

        return $out;
    }

    /** The 'auth' route middleware guarantees a user_id in the session. */
    private function owner(Request $request): UploadOwner
    {
        $userId = $request->attribute('user_id');

        return UploadOwner::user(is_scalar($userId) ? (int) $userId : 0);
    }

    /** @param \Closure(): Response $action */
    private function run(\Closure $action): Response
    {
        try {
            return $action();
        } catch (UploadError $e) {
            return Response::json(['error' => $e->getMessage()], $e->status);
        }
    }
}
