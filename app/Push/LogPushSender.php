<?php

namespace App\Push;

use Illuminate\Support\Facades\Log;

/** Développement : le push est écrit dans les logs au lieu d'être envoyé. */
class LogPushSender implements PushSender
{
    public function send(PushMessage $message): PushResult
    {
        Log::info("Push {$message->platform} {$message->type->value} : {$message->title} — {$message->body}", $message->payload());

        return PushResult::Sent;
    }
}
