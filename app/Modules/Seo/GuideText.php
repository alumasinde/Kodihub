<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Modules\Moderation\ContentFilter;

/**
 * Staff-written guide text (S3): plain text only. Blank lines make paragraphs,
 * lines starting "- " make a list. toHtml() escapes everything, so stored text
 * can never carry markup — XSS is impossible by construction.
 */
final class GuideText
{
    public const MAX_SECTION = 2000;
    public const MAX_META = 160;

    /** Normalize line endings, drop control characters, trim lines, cap blank runs. */
    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{Cc}\n]|\p{Cf}/u', '', $text);
        $lines = array_map(static fn (string $l): string => trim((string) preg_replace('/[ \t]+/u', ' ', $l)), explode("\n", $text));
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));

        return $text === '' ? null : $text;
    }

    /** One-line text (meta descriptions): whitespace collapsed. */
    public static function line(?string $text): ?string
    {
        $text = self::clean($text);

        return $text === null ? null : trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** The error for a section, or null when it is fine. */
    public static function problem(?string $text, int $max = self::MAX_SECTION): ?string
    {
        if ($text === null) {
            return null;
        }
        if (mb_strlen($text) > $max) {
            return "Keep it under {$max} characters.";
        }
        if (ContentFilter::hasContact($text)) {
            return 'No phone numbers, email addresses or links: guides describe the area.';
        }

        return null;
    }

    public static function words(?string $text): int
    {
        return $text === null ? 0 : (int) preg_match_all("/[\p{L}\p{N}][\p{L}\p{N}'’-]*/u", $text);
    }

    /** Escaped HTML: <p> per paragraph, <ul> for "- " lines. */
    public static function toHtml(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $out = [];
        foreach (preg_split("/\n{2,}/", $text) ?: [] as $block) {
            $lines = explode("\n", $block);
            $isList = array_filter($lines, static fn (string $l): bool => !str_starts_with($l, '- ')) === [];
            if ($isList) {
                $items = array_map(static fn (string $l): string => '<li>' . self::e(substr($l, 2)) . '</li>', $lines);
                $out[] = '<ul>' . implode('', $items) . '</ul>';
            } else {
                $out[] = '<p>' . implode('<br>', array_map(self::e(...), $lines)) . '</p>';
            }
        }

        return implode("\n", $out);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
