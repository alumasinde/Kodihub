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
        // Same guard as SMS: only Kenyan mobiles ever reach Meta. No template means a plain
        // reply inside the person's open chat (they wrote to us within 24 hours).
        $phone = Phone::tryParse($message->to);
        if ($phone === null) {
            return SendResult::failed('Not a Kenyan mobile number.');
        }

        return $message->whatsapp === null
            ? $this->gateway->sendText($phone->e164(), $message->body)
            : $this->gateway->send($phone->e164(), $message->whatsapp);
    }
}
