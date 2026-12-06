<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDotAccessAndTypedGetters(): void
    {
        $config = new Config([
            'app' => [
                'name' => 'KodiHub',
                'debug' => true,
                'map' => ['zoom' => 14],
            ],
        ]);

        self::assertSame('KodiHub', $config->string('app.name'));
        self::assertSame(14, $config->int('app.map.zoom'));
        self::assertTrue($config->bool('app.debug'));
        self::assertSame('fallback', $config->string('missing.key', 'fallback'));
        self::assertSame(7, $config->int('missing.key', 7));
    }

    public function testSectionReturnsArray(): void
    {
        $config = new Config(['database' => ['host' => 'db.local']]);

        self::assertSame(['host' => 'db.local'], $config->section('database'));
        self::assertSame([], $config->section('nope'));
    }
}
