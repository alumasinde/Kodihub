<?php

declare(strict_types=1);

namespace App\Modules\Moderation;

/**
 * Content filter (design §8 anti-fraud #3): free-text fields that renters can
 * read must not carry contact details or advance-fee-scam wording. Stateless —
 * check() returns the rejection message, or null when the text is clean.
 */
final class ContentFilter
{
    /** Kenyan mobiles in local or international form, tolerating separators, and 02x landlines. */
    private const PHONE = '/(\+?254|0)[\s.\-(]*[17]\d{2}[\s.\-)]*\d{3}[\s.\-]*\d{3}|0[2-9]\d{8}/';
    private const EMAIL = '/[a-z0-9._%+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+/i';
    /** URLs and bare domains; chat links count as contact redirection too. */
    private const LINK = '#(https?://|www\.|t\.me/|wa\.me/|bit\.ly/|[a-z0-9-]+\.(?:com|co\.ke|net|org|ke|io|me|info|biz|xyz|app)\b)#i';

    /**
     * Advance-fee and contact-redirection wording (word-boundary matches, so
     * "still not" does not trip "till no").
     */
    private const PHRASES = [
        'pay viewing fee',
        'viewing fee',
        'send to till',
        'till number',
        'till no',
        'paybill',
        'pay bill',
        'buy goods',
        'pochi',
        'send money',
        'mpesa',
        'm-pesa',
        'airtel money',
        'whatsapp',
        'telegram',
        'call me',
        'text me',
        'inbox me',
        'dm me',
    ];

    /** The message to show the poster, or null when the text passes. */
    public static function check(string $text): ?string
    {
        if (preg_match(self::PHONE, $text) === 1
            || preg_match(self::EMAIL, $text) === 1
            || preg_match(self::LINK, $text) === 1) {
            return 'Descriptions cannot contain phone numbers, email addresses or links.';
        }
        if (self::phrase($text) !== null) {
            return 'That wording is not allowed in descriptions — no fees or contact details, please.';
        }

        return null;
    }

    /**
     * Contact details only (phones, emails, links) — for staff-written text such as
     * area guides, where words like "M-Pesa" or "viewing fee" are legitimate.
     */
    public static function hasContact(string $text): bool
    {
        return preg_match(self::PHONE, $text) === 1
            || preg_match(self::EMAIL, $text) === 1
            || preg_match(self::LINK, $text) === 1;
    }

    /** The first matched phrase, for audit detail. */
    public static function phrase(string $text): ?string
    {
        foreach (self::PHRASES as $phrase) {
            if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/iu', $text) === 1) {
                return $phrase;
            }
        }

        return null;
    }
}
