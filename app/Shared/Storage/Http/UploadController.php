<?php

declare(strict_types=1);

namespace App\Shared\Storage\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\Hasher;
use App\Shared\Storage\Uploads\Upload;
use App\Shared\Storage\Uploads\UploadError;
use App\Shared\Storage\Uploads\UploadOwner;
use App\Shared\Storage\Uploads\UploadService;

/**
 * JSON endpoints behind upload.js:
 *   POST /uploads/sign            -> 201 {id, upload: {method, url, field}, max_bytes, accept, expires_at}
 *   POST /uploads/{id}/file       -> 200 {id, status: uploaded}      (multipart, field "file")
 *   POST /uploads/complete  id=…  -> 202 {id, status: processing}
 *   GET  /uploads/{id}            -> 200 {id, status, url, thumb_url, width, height, error}
 * All POSTs need the CSRF token (X-Csrf-Token header works for multipart).
 */
final class UploadController
{
    /** @param list<string> $accept */
    public function __construct(
        private readonly UploadService $uploads,
        private readonly Hasher $hasher,
        private readonly int $maxBytes,
        private readonly array $accept,
        private readonly bool $allowAnonymous,
    ) {
    }

    /** @param array<string, string> $vars */
    public function sign(Request $request, array $vars): Response
    {
        return $this->run(function () use ($request): Response {
            $upload = $this->uploads->sign($this->owner($request));

            return Response::json([
                'id' => $upload->publicId,
                'status' => $upload->status,
                'expires_at' => $upload->expiresAt->format(DATE_ATOM),
                'upload' => ['method' => 'POST', 'url' => '/uploads/' . $upload->publicId . '/file', 'field' => 'file'],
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

    /**
     * Signed-in user (Accounts, M9). Until then, and only where UPLOADS_ALLOW_ANONYMOUS is on
     * outside production, the browser session owns the upload.
     */
    private function owner(Request $request): UploadOwner
    {
        $session = $request->attribute('session');
        if ($session instanceof Session) {
            $userId = $session->get('user_id');
            if (is_int($userId) || (is_string($userId) && ctype_digit($userId))) {
                return UploadOwner::user((int) $userId);
            }
            if ($this->allowAnonymous && $session->existed()) {
                return UploadOwner::session($this->hasher->keyed('upload|' . $session->id()));
            }
        }

        throw HttpException::unauthorized('Sign in to upload photos.');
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
