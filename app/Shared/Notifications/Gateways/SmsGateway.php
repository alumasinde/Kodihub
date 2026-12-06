<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Notifications\SendResult;

interface SmsGateway
{
    /** @param string $to E.164 number */
    public function send(string $to, string $body): SendResult;
}
