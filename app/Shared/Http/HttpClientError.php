<?php

declare(strict_types=1);

namespace App\Shared\Http;

use RuntimeException;

/** The request never got an HTTP answer: DNS, TLS, connect or read timeout. Safe to retry. */
final class HttpClientError extends RuntimeException
{
}
