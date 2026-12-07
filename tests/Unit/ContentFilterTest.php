<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Modules\Moderation\ContentFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Descriptions (design §8 anti-fraud #3): no contact details, no scam wording. */
final class ContentFilterTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function dirty(): array
    {
        return [
            'local mobile' => ['Nice unit, call 0712345678 to view'],
            'spaced mobile' => ['Reach me on 0712 345 678'],
            'dashed mobile' => ['Call 0712-345-678 anytime'],
            'international' => ['Text +254712345678 for the key'],
            'landline' => ['Office line 0201234567'],
            'url' => ['More photos at https://x.example/list'],
            'bare domain' => ['See kodirentals.com for more'],
            'www' => ['Visit www.fake-agent.co.ke'],
            'chat link' => ['Message me on wa.me/254712345678'],
            'email' => ['Write to agent@gmail.com'],
            'viewing fee' => ['Pay viewing fee of 500 first'],
            'uppercase phrase' => ['NO VIEWING FEE, just come'],
            'till' => ['Send to till number 445566'],
            'paybill' => ['Use paybill 247247'],
            'mpesa' => ['Deposit via M-Pesa before viewing'],
            'whatsapp' => ['WhatsApp me for directions'],
            'call me' => ['Just call me, no agents'],
        ];
    }

    #[DataProvider('dirty')]
    public function testRejects(string $text): void
    {
        self::assertNotNull(ContentFilter::check($text), "accepted: {$text}");
    }

    /** @return array<string, array{string}> */
    public static function clean(): array
    {
        return [
            'rent figures' => ['Rent is 18000, deposit one month, water 1500'],
            'range of numbers' => ['Units go for 18000 - 25000 depending on floor'],
            'ordinary words' => ['Bright 1BR with a balcony, borehole water and fibre. Viewing is free.'],
            'still not' => ['The unit is still not painted, but ready'],
            'almost phone' => ['Only 8 digits 07123456, not a full number'],
            'empty' => [''],
        ];
    }

    #[DataProvider('clean')]
    public function testPasses(string $text): void
    {
        self::assertNull(ContentFilter::check($text), "rejected: {$text}");
    }
}
