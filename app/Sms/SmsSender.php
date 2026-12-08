<?php

namespace App\Sms;

interface SmsSender
{
    /** @param  string  $phone  10 chiffres, sans indicatif */
    public function send(string $phone, string $message): void;
}
