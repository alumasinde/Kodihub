<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/**
 * Reads the command in a reply. On a shared shortcode replies start with our keyword
 * ("KODI 1", "kodi stop"), so it is removed first.
 */
final class SmsKeywords
{
    public const STOP = 'stop';
    public const START = 'start';

    private const STOP_WORDS = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'ACHA'];
    private const START_WORDS = ['START', 'UNSTOP', 'ANZA'];

    public function __construct(private readonly string $keyword = '')
    {
    }

    /** The reply with the keyword, case and spacing normalised: "kodi  1 " -> "1". */
    public function normalise(string $text): string
    {
        $text = strtoupper(trim((string) preg_replace('/\s+/u', ' ', $text)));
        $keyword = strtoupper(trim($this->keyword));

        if ($keyword !== '' && ($text === $keyword || str_starts_with($text, $keyword . ' '))) {
            $text = trim(substr($text, strlen($keyword)));
        }

        return $text;
    }

    /** 'stop', 'start' or null for anything else. */
    public function command(string $text): ?string
    {
        $first = explode(' ', $this->normalise($text))[0];

        return match (true) {
            in_array($first, self::STOP_WORDS, true) => self::STOP,
            in_array($first, self::START_WORDS, true) => self::START,
            default => null,
        };
    }
}
