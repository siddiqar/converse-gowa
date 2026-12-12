<?php

declare(strict_types=1);

namespace Siddiqar\ConverseGowa\Tests\Fixtures\Bot;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesDirectMessages;

final class EchoDirectMessages implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void
    {
        if (trim($message->text()) === '') {
            return;
        }

        $message->thread()->send($message->text());
    }
}
