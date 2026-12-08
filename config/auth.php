<?php

// API sans session ni mot de passe : jetons Sanctum uniquement.
// Les comptes sont `clients` (patients), `pharmacy_users` (équipes de pharmacie) et `admins` (RapidPharma).
return [

    'defaults' => [
        'guard' => 'sanctum',
        'passwords' => null,
    ],

    'guards' => [
        'sanctum' => [
            'driver' => 'sanctum',
            'provider' => null,
        ],
    ],

    'providers' => [],

    'passwords' => [],

];
