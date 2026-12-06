<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Modules\Seo\Area;
use App\Modules\Seo\SeoVocabulary;
use App\Modules\Seo\Slug;
use App\Shared\Lookups\LookupService;
use App\Shared\Support\Geo\GeoPoint;
use App\Tests\Fakes\FakeLookupSource;
use App\Tests\Fakes\InMemoryLookupCache;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SeoTest extends TestCase
{
    /** Matches FakeLookupSource: bedsitter, 1br (house); stall (shop); kiosk inactive. */
    private const CONFIG = [
        'wording' => [
            'house' => ['slug' => 'for-rent', 'text' => 'for rent'],
            'shop' => ['slug' => 'to-let', 'text' => 'to let'],
        ],
        'types' => [
            'bedsitter' => ['slug' => 'bedsitters', 'singular' => 'Bedsitter', 'plural' => 'Bedsitters'],
            '1br' => ['slug' => '1-bedroom-houses', 'singular' => '1 bedroom house', 'plural' => '1 bedroom houses'],
            'stall' => ['slug' => 'stalls', 'singular' => 'Stall', 'plural' => 'Stalls'],
        ],
        'groups' => [
            'house' => ['slug' => 'houses', 'singular' => 'House', 'plural' => 'Houses'],
            'shop' => ['slug' => 'business-premises', 'singular' => 'Business premises', 'plural' => 'Business premises'],
        ],
    ];

    /** @param array<string, mixed> $config */
    private function vocabulary(array $config = self::CONFIG): SeoVocabulary
    {
        return new SeoVocabulary($config, new LookupService(new FakeLookupSource(), new InMemoryLookupCache()));
    }

    private function ruaka(): Area
    {
        return new Area(3, 1, 'town', 'ruaka', 'Ruaka', 'Kiambu', 'kiambu', new GeoPoint(-1.2068, 36.7787), 2500, null, true);
    }

    public function testSlugsAreLowercaseAsciiWithSingleHyphens(): void
    {
        self::assertSame('two-rivers', Slug::make('  Two Rivers '));
        self::assertSame('kahawa-wendani', Slug::make('Kahawa -- Wendani!'));
        self::assertSame('cafe-and-co', Slug::make("Café & Co"));
        self::assertSame('script-ruaka-script', Slug::make('<script>ruaka</script>'));
        self::assertSame('', Slug::make('!!!'));
        self::assertLessThanOrEqual(80, strlen(Slug::make(str_repeat('ab ', 60))));

        self::assertTrue(Slug::isValid('two-rivers'));
        foreach (['', 'Two-Rivers', 'two--rivers', '-ruaka', 'ruaka-', 'ru aka', "ruaka'--", str_repeat('a', 81)] as $bad) {
            self::assertFalse(Slug::isValid($bad), $bad);
        }
    }

    public function testAreaLabelPickerRulesAndPinCheck(): void
    {
        $ruaka = $this->ruaka();

        self::assertSame('Ruaka, Kiambu', $ruaka->label());
        self::assertTrue($ruaka->isSelectable());
        self::assertTrue($ruaka->contains(new GeoPoint(-1.2009, 36.7820)));
        self::assertFalse($ruaka->contains(new GeoPoint(-1.2921, 36.8219)), 'Nairobi CBD is not in Ruaka');

        $county = new Area(1, null, 'county', 'kiambu', 'Kiambu', null, null, null, null, null, true);
        self::assertSame('Kiambu', $county->label());
        self::assertFalse($county->isSelectable());
        self::assertNull($county->contains(new GeoPoint(-1.2, 36.8)), 'no centre, no verdict');

        $closed = new Area(4, 1, 'estate', 'old', 'Old', 'Ruaka', 'ruaka', null, null, null, false);
        self::assertFalse($closed->isSelectable());
    }

    public function testTypesBuildOnePathAndHeadingPerKindWording(): void
    {
        $vocabulary = $this->vocabulary();
        $ruaka = $this->ruaka();

        self::assertSame([], $vocabulary->problems());
        self::assertSame('/bedsitters-for-rent-in-ruaka', $vocabulary->type('bedsitter')->path($ruaka));
        self::assertSame('Bedsitters for rent in Ruaka', $vocabulary->type('bedsitter')->heading($ruaka));
        self::assertSame('/stalls-to-let-in-ruaka', $vocabulary->type('stall')->path($ruaka));
        self::assertSame('/houses-for-rent-in-ruaka', $vocabulary->group('house')->path($ruaka));
        self::assertTrue($vocabulary->group('shop')->isGroup);
        self::assertSame(['bedsitter', '1br', 'stall', 'house', 'shop'], array_map(static fn ($t): string => $t->code, $vocabulary->all()));
    }

    public function testUnknownTypeIsAnErrorNotAGuess(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->vocabulary()->type('mansion');
    }

    public function testProblemsCatchMissingEntriesClashesAndAmbiguousSlugs(): void
    {
        $config = self::CONFIG;
        unset($config['types']['1br'], $config['wording']['shop']);
        $config['types']['penthouse'] = ['slug' => 'penthouses', 'singular' => 'Penthouse', 'plural' => 'Penthouses'];
        $config['types']['stall']['slug'] = 'houses';
        $config['groups']['shop']['slug'] = 'shops-for-rent';
        $config['types']['bedsitter']['plural'] = '';

        $problems = implode("\n", $this->vocabulary($config)->problems());

        self::assertStringContainsString("Category '1br' has no seo.types entry", $problems);
        self::assertStringContainsString("Kind 'shop' has no seo.wording entry", $problems);
        self::assertStringContainsString("seo.types 'penthouse' is not a property category", $problems);
        self::assertStringContainsString("Slug 'houses' is used by both", $problems);
        self::assertStringContainsString("Slug 'shops-for-rent' contains the wording 'for-rent'", $problems);
        self::assertStringContainsString("seo.types.bedsitter needs a 'plural'", $problems);
        self::assertStringNotContainsString('kiosk', $problems, 'inactive categories need no page');
    }
}
