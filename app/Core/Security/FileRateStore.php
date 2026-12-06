<?php

declare(strict_types=1);

namespace App\Core\Security;

/** Sliding-window store on flat files: the local-development driver. */
final class FileRateStore implements RateStore
{
    public function __construct(private readonly string $dir)
    {
    }

    public function hit(string $key, int $windowSeconds): int
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0755, true);
        }

        $file = $this->dir . '/' . hash('sha256', $key) . '.json';
        $now = time();
        $edge = $now - $windowSeconds;

        $fp = fopen($file, 'c+');
        if ($fp === false) {
            return 1;
        }

        flock($fp, LOCK_EX);

        $raw = stream_get_contents($fp);
        $hits = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $hits = array_map('intval', $decoded);
            }
        }

        $hits = array_values(array_filter($hits, static fn (int $t): bool => $t > $edge));
        $hits[] = $now;

        $encoded = json_encode($hits);
        if ($encoded !== false) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $encoded);
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);

        return count($hits);
    }
}
