<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Channels;

use App\Shared\Notifications\Channel;
use App\Shared\Notifications\Gateways\WhatsAppGateway;
use App\Shared\Notifications\Message;
use App\Shared\Notifications\SendResult;
use App\Shared\Support\Phone;

final class WhatsAppChannel implements Channel
{
    public function __construct(private readonly WhatsAppGateway $gateway)
    {
    }

    public function code(): string
    {
        return 'whatsapp';
    }

    public function send(Message $message): SendResult
    {
        // Same guard as SMS: only Kenyan mobiles, and only an approved template, ever reach Meta.
        $phone = Phone::tryParse($message->to);
        if ($phone === null) {
            return SendResult::failed('Not a Kenyan mobile number.');
        }
        if ($message->whatsapp === null) {
            return SendResult::failed('No WhatsApp template on this message.');
        }

        return $this->gateway->send($phone->e164(), $message->whatsapp);
    }
}
