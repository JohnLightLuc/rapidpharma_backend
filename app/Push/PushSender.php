<?php

namespace App\Push;

/** Envoi d'un push à un appareil. Une panne passagère lève une exception : l'envoi est retenté plus tard. */
interface PushSender
{
    public function send(PushMessage $message): PushResult;
}
