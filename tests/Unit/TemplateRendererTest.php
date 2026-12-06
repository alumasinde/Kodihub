<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Notifications\Template;
use App\Shared\Notifications\TemplateRenderer;
use App\Shared\Notifications\TemplateSource;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TemplateRendererTest extends TestCase
{
    private function renderer(string $body): TemplateRenderer
    {
        $source = new class ($body) implements TemplateSource {
            public function __construct(private readonly string $body)
            {
            }

            public function find(string $code, string $channel, string $locale): ?Template
            {
                return $code === 'known' ? new Template(9, $code, $this->body) : null;
            }
        };

        return new TemplateRenderer($source, ['app.name' => 'KodiHub']);
    }

    public function testFillsParamsAndGlobals(): void
    {
        $out = $this->renderer('{app.name}: is the {unit} still vacant?')->render('known', 'sms', 'en', ['unit' => '1BR, Ruaka']);

        self::assertSame('KodiHub: is the 1BR, Ruaka still vacant?', $out->body);
        self::assertSame(9, $out->id);
    }

    public function testParamsCannotOverrideGlobalsOrInjectLines(): void
    {
        $out = $this->renderer('{app.name} {unit}')->render('known', 'sms', 'en', ['unit' => "A\nB\x00C"]);

        self::assertSame('KodiHub A B C', $out->body);
    }

    public function testLongValuesAreCut(): void
    {
        $out = $this->renderer('{unit}')->render('known', 'sms', 'en', ['unit' => str_repeat('x', 500)]);

        self::assertSame(120, mb_strlen($out->body));
    }

    public function testMissingPlaceholderIsAnError(): void
    {
        $this->expectExceptionMessage('needs {link}');
        $this->renderer('Tap {link}')->render('known', 'sms', 'en', []);
    }

    public function testUnknownTemplate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->renderer('x')->render('nope', 'sms', 'en', []);
    }

    public function testBadParamName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->renderer('x')->render('known', 'sms', 'en', ['Bad-Name' => 'v']);
    }
}
