<?php

declare(strict_types=1);

namespace App\Shared\Storage;

use Closure;
use InvalidArgumentException;

/**
 * The configured default driver for new files, plus every other driver by code,
 * because each stored file remembers the driver it was written to.
 */
final class StorageManager
{
    /** @var array<string, Storage> */
    private array $built = [];

    /** @param array<string, Closure(): Storage> $factories keyed by driver code */
    public function __construct(
        private readonly array $factories,
        private readonly string $default,
    ) {
        if (!isset($factories[$default])) {
            throw new InvalidArgumentException("STORAGE_DRIVER '{$default}' is not available (local | mysql | r2).");
        }
    }

    public function default(): Storage
    {
        return $this->driver($this->default);
    }

    public function driver(string $code): Storage
    {
        if (!isset($this->factories[$code])) {
            throw new InvalidArgumentException("Storage driver '{$code}' is not available.");
        }

        return $this->built[$code] ??= ($this->factories[$code])();
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->factories);
    }
}
