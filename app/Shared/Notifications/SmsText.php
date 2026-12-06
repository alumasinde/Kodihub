<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/**
 * Billing parts for one SMS. GSM-7 text fits 160 characters (153 per part when split);
 * one character outside GSM-7 (an emoji, a curly quote) switches the whole text to UCS-2: 70 / 67.
 */
final class SmsText
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?"
        . '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    private const GSM_EXTENDED = "^{}\\[~]|€\f";

    public static function segments(string $body): int
    {
        if ($body === '') {
            return 1;
        }

        $units = 0;
        $gsm = true;
        foreach (mb_str_split($body) as $char) {
            if (str_contains(self::GSM_BASIC, $char)) {
                $units += 1;
            } elseif (str_contains(self::GSM_EXTENDED, $char)) {
                $units += 2;
            } else {
                $gsm = false;
                break;
            }
        }

        if (!$gsm) {
            // UTF-16 code units: characters outside the BMP (emoji) take two.
            $units = intdiv(strlen((string) mb_convert_encoding($body, 'UTF-16BE', 'UTF-8')), 2);

            return $units <= 70 ? 1 : (int) ceil($units / 67);
        }

        return $units <= 160 ? 1 : (int) ceil($units / 153);
    }
}
