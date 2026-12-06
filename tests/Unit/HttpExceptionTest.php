<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\HttpException;
use PHPUnit\Framework\TestCase;

final class HttpExceptionTest extends TestCase
{
    public function testStatusesAndRetryAfter(): void
    {
        self::assertSame(400, HttpException::badRequest()->status());
        self::assertSame(401, HttpException::unauthorized()->status());
        self::assertSame(403, HttpException::forbidden()->status());
        self::assertSame(404, HttpException::notFound()->status());

        $tooMany = HttpException::tooMany(45);
        self::assertSame(429, $tooMany->status());
        self::assertSame('45', $tooMany->headers()['Retry-After']);
    }
}
