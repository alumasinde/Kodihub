<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/** One delivery channel (sms now; whatsapp and email later). Code matches notification_channels.code. */
interface Channel
{
    public function code(): string;

    public function send(Message $message): SendResult;
}
