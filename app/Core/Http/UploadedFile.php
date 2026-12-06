<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * One file from a multipart POST. The client's file name and type are kept out on purpose:
 * both are attacker-controlled. The server decides the type from the bytes.
 */
final class UploadedFile
{
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly int $error = UPLOAD_ERR_OK,
    ) {
    }

    /**
     * Single-file fields only; array fields (name[]) are dropped.
     *
     * @param array<string, mixed> $files $_FILES
     * @return array<string, self>
     */
    public static function fromGlobals(array $files): array
    {
        $out = [];
        foreach ($files as $field => $file) {
            if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_int($file['error'] ?? null)) {
                continue;
            }
            $error = $file['error'];
            // Only files PHP itself received; never a path smuggled in another way.
            if ($error === UPLOAD_ERR_OK && !is_uploaded_file($file['tmp_name'])) {
                continue;
            }
            $out[(string) $field] = new self($file['tmp_name'], (int) ($file['size'] ?? 0), $error);
        }

        return $out;
    }

    public function isOk(): bool
    {
        return $this->error === UPLOAD_ERR_OK && is_file($this->path);
    }

    public function isTooLarge(): bool
    {
        return $this->error === UPLOAD_ERR_INI_SIZE || $this->error === UPLOAD_ERR_FORM_SIZE;
    }
}
