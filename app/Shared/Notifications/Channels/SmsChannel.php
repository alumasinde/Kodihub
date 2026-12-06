<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Channels;

use App\Shared\Notifications\Channel;
use App\Shared\Notifications\Gateways\SmsGateway;
use App\Shared\Notifications\Message;
use App\Shared\Notifications\SendResult;
use App\Shared\Support\Phone;

final class SmsChannel implements Channel
{
    public function __construct(private readonly SmsGateway $gateway)
    {
    }

    public function code(): string
    {
        return 'sms';
    }

    public function send(Message $message): SendResult
    {
        // Last guard against SMS pumping: only Kenyan mobiles ever reach the gateway.
        $phone = Phone::tryParse($message->to);
        if ($phone === null) {
            return SendResult::failed('Not a Kenyan mobile number.');
        }

        return $this->gateway->send($phone->e164(), $message->body);
    }
}
