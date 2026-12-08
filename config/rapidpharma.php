<?php

return [

    // Codes de connexion. Durées en secondes.
    'otp' => [
        'ttl' => 600,
        'resend_after' => 42,
        'max_attempts' => 3,
        'lock' => 900,
        'max_per_login_hourly' => 5,
        'max_per_ip_hourly' => 60, // large : les opérateurs mobiles partagent une IP entre de nombreux abonnés
    ],

    // Délai pour remplir le profil après la vérification du numéro.
    'signup_ttl' => 1800,

    // log : le SMS est écrit dans storage/logs (refusé en production).
    'sms' => ['driver' => env('SMS_DRIVER', 'log')],

];
