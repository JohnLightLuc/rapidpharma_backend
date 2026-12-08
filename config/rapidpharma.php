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

    // Délai pour terminer l'inscription après la vérification du numéro. Plus long pour une pharmacie : trois pièces à réunir.
    'signup_ttl' => ['client' => 1800, 'pharmacy' => 7200],

    // Recherche : prix en FCFA, rayons en km, délai de réponse en minutes. Le back office peut les modifier (table settings).
    'search_price' => 100,
    'search' => ['radius_default' => 3, 'radius_max' => 10, 'response_timeout' => 30, 'code_validity_hours' => 24],

    // Réservation : frais fixe en FCFA, part de la pharmacie en %, délai de retrait en heures. Modifiable aussi dans settings.
    'reservation' => ['enabled' => true, 'fee' => 100, 'pharmacy_share' => 30, 'hold_hours' => 4],

    // Administrateurs : durée d'une connexion et d'une invitation, en heures.
    'admin' => ['session' => 12, 'invitation' => 48],

    // Adresse du back office, pour le lien des invitations.
    'backoffice_url' => env('BACKOFFICE_URL', 'http://localhost:8001'),

    // Services qu'une pharmacie peut proposer.
    'services' => [
        'tension' => 'Tension artérielle',
        'glycemie' => 'Glycémie',
        'pesee' => 'Pesée',
        'conseil' => 'Conseil',
        'vaccination' => 'Vaccination',
        'paludisme' => 'Test de paludisme',
        'orthopedie' => 'Orthopédie',
    ],

    // Villes proposées à l'inscription d'une pharmacie ; la commune n'est demandée qu'à Abidjan.
    'villes' => ['Abidjan', 'Bouaké', 'Yamoussoukro', 'San-Pédro', 'Daloa', 'Korhogo', 'Man', 'Gagnoa', 'Abengourou', 'Divo', 'Soubré', 'Bondoukou', 'Grand-Bassam', 'Autre'],
    'communes' => ['Abobo', 'Adjamé', 'Anyama', 'Attécoubé', 'Bingerville', 'Cocody', 'Koumassi', 'Marcory', 'Plateau', 'Port-Bouët', 'Songon', 'Treichville', 'Yopougon'],

    // log : le SMS est écrit dans storage/logs (refusé en production).
    'sms' => ['driver' => env('SMS_DRIVER', 'log')],

];
