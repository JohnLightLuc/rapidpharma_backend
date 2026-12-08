<?php

namespace App\Sms;

use Illuminate\Support\Facades\Log;

/** Développement : le SMS est écrit dans les logs. */
class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $message): void
    {
        Log::info("SMS au +225 {$phone} : {$message}");
    }
}
