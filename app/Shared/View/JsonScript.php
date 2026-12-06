<?php

declare(strict_types=1);

namespace App\Shared\View;

use JsonException;

/**
 * Data for <script type="application/json"> blocks: {{ pins|json_script }}.
 * HTML-escaping JSON there breaks JSON.parse (&quot;), and raw JSON can close the tag
 * ("</script>") — so <, >, &, ' and " are always \u-escaped instead. A string argument
 * must already be JSON; it is decoded and re-encoded so a controller's flags can't leak
 * an unsafe encoding into the page.
 */
final class JsonScript
{
    private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public static function encode(mixed $value): string
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return 'null';
            }
        }

        return json_encode($value, self::FLAGS);
    }
}
