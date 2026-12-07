<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Modules\Seo\GuideText;
use App\Modules\Seo\Landmark;
use PHPUnit\Framework\TestCase;

final class GuideTextTest extends TestCase
{
    public function testCleanNormalisesWhitespaceAndControlCharacters(): void
    {
        self::assertSame("A b\n\nC", GuideText::clean("  A \t b \x07\r\n\r\n\r\n\r\nC  "));
        self::assertNull(GuideText::clean("  \n \n "));
        self::assertSame('One line now', GuideText::line("One\nline   now"));
    }

    public function testHtmlIsAlwaysEscaped(): void
    {
        self::assertSame('<p>&lt;img src=x onerror=alert(1)&gt;<br>&amp; more</p>', GuideText::toHtml("<img src=x onerror=alert(1)>\n& more"));
        self::assertSame('<ul><li>One</li><li>&quot;Two&quot;</li></ul>', GuideText::toHtml("- One\n- \"Two\""));
        // A block that is only partly a list stays a paragraph.
        self::assertSame('<p>Intro<br>- item</p>', GuideText::toHtml("Intro\n- item"));
        self::assertSame('', GuideText::toHtml(null));
    }

    public function testProblemsAndWords(): void
    {
        self::assertNotNull(GuideText::problem('Email me at a@b.co.ke'));
        self::assertNotNull(GuideText::problem(str_repeat('x', GuideText::MAX_SECTION + 1)));
        self::assertNull(GuideText::problem('M-Pesa agents and a viewing fee is rare here'));
        self::assertSame(4, GuideText::words("Ruaka's stage, two-minute walk"));
    }

    public function testLandmarkBoundsAndLabels(): void
    {
        self::assertTrue(Landmark::inBounds(new \App\Shared\Support\Geo\GeoPoint(-1.2009, 36.7820)));
        self::assertFalse(Landmark::inBounds(new \App\Shared\Support\Geo\GeoPoint(-4.0435, 39.6682)));
        self::assertSame('450 m', Landmark::distanceLabel(447));
        self::assertSame('1.2 km', Landmark::distanceLabel(1180));
    }
}
