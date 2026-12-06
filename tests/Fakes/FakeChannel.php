<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Notifications\Channel;
use App\Shared\Notifications\Message;
use App\Shared\Notifications\SendResult;

final class FakeChannel implements Channel
{
    /** @var list<Message> */
    public array $sent = [];

    public function __construct(private SendResult $result)
    {
    }

    public function willReturn(SendResult $result): void
    {
        $this->result = $result;
    }

    public function code(): string
    {
        return 'sms';
    }

    public function send(Message $message): SendResult
    {
        $this->sent[] = $message;

        return $this->result;
    }
}
