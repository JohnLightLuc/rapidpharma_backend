<?php

return [

    // Codes de connexion. Durées en secondes.
    'otp' => [
        'test_code' => env('OTP_TEST_CODE'), // code fixe à 6 chiffres pour les essais, ignoré en production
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
    'search' => ['radius_default' => 3, 'radius_max' => 10, 'response_timeout' => 30, 'code_validity_hours' => 24, 'unanswered_alert_after' => 5],

    // Réservation : frais fixe en FCFA, part de la pharmacie en %, délai de retrait en heures. Modifiable aussi dans settings.
    'reservation' => ['enabled' => true, 'fee' => 100, 'pharmacy_share' => 30, 'hold_hours' => 4],

    // Abonnements : prix en FCFA, durée en mois. Le back office peut modifier les prix (settings, clé plans).
    'plans' => [
        'mensuel' => ['label' => 'Mensuel', 'price' => 500, 'months' => 1, 'services' => ['recherches_illimitees', 'discussions'],
            'description' => 'Recherches de disponibilité illimitées pendant un mois.'],
        'trimestriel' => ['label' => 'Trimestriel', 'price' => 1250, 'months' => 3, 'services' => ['recherches_illimitees', 'discussions'],
            'description' => 'Recherches illimitées pendant trois mois, à prix réduit.'],
        'annuel' => ['label' => 'Annuel', 'price' => 4000, 'months' => 12, 'services' => ['recherches_illimitees', 'discussions', 'rappels', 'boite_pharmacie', 'rendez_vous'],
            'description' => 'Recherches illimitées pendant un an et services santé : rappels, boîte à pharmacie, rendez-vous.'],
    ],
    // Clé partagée avec la landing page pour déposer les messages de contact (POST public/contact). SECRET.
    'landing_key' => env('LANDING_API_KEY'),

    // Informations de l'entreprise données aux applications (GET public/company), modifiables dans le back office.
    // Les textes légaux restent sur la landing page : l'API n'en donne que les liens.
    'landing_url' => rtrim(env('LANDING_URL', 'https://rapid-pharma.adjemin.com'), '/'),
    'company' => [
        'name' => 'RapidPharma',
        'legal_name' => 'SKATCHI SARL',
        'rccm' => null,
        'address' => "Abidjan, Côte d'Ivoire",
        'email' => 'contact@rapidpharma.ci',
        'phone' => null,
        'whatsapp' => null,
        'hours' => null,
        'facebook' => null,
        'instagram' => null,
        'linkedin' => null,
        'client_ios' => null,
        'client_android' => null,
        'pharmacy_ios' => null,
        'pharmacy_android' => null,
        'terms_url' => '{landing}/mentions-legales#cgu',
        'privacy_url' => '{landing}/mentions-legales#confidentialite',
        'legal_url' => '{landing}/mentions-legales',
        'terms_version' => '2026-12-01', // date des CGU en vigueur : la changer fait redemander l'acceptation
    ],

    // Libellés des services d'un abonnement (landing page, application).
    'plan_services' => [
        'recherches_illimitees' => 'Recherches illimitées',
        'discussions' => 'Discussion avec un pharmacien',
        'rappels' => 'Rappels de médication',
        'boite_pharmacie' => 'Boîte à pharmacie et box de collecte',
        'rendez_vous' => 'Rendez-vous médicaux',
    ],
    // Commission des opérateurs mobile money, en % : sert à estimer les frais tant que les relevés ne sont pas importés.
    'operator_fees' => ['wave' => 1, 'orange_money' => 1.5, 'mtn_momo' => 1.5, 'moov_money' => 2],
    'subscription_notice_days' => 7, // rappel avant l'échéance ; le renouvellement est possible à partir de ce jour

    // Espace santé : natures de produit et unités de dosage proposées.
    'health' => [
        'forms' => ['Comprimé', 'Gélule', 'Sachet', 'Sirop', 'Suspension buvable', 'Gouttes', 'Pommade / crème', 'Injectable', 'Suppositoire', 'Spray / inhalateur', 'Patch', 'Autre'],
        'units' => ['µg', 'mg', 'g', 'mL', 'L', 'mg/mL', 'mg/5 mL', 'mg/g', '%', 'UI/mL', 'µg/dose', 'mg/dose', 'mg/24 h', 'µg/h', 'UI', 'mmol', 'goutte'],
        'max_items' => 100, // par patient, pour chaque liste
        'low_stock_days' => 3,
        'min_patients' => 5, // back office : aucun chiffre pour un groupe plus petit
    ],

    // Conseils en ligne : thèmes des articles et motifs des discussions.
    'advice' => [
        'themes' => ['Médicaments', 'Prévention', 'Paludisme', 'Enfants', 'Grossesse', 'Nutrition', 'Saisons', 'Maladies chroniques'],
        'topics' => ["Prise d'un médicament", 'Effets indésirables', 'Interaction entre médicaments', 'Grossesse et allaitement', 'Enfant ou nourrisson', 'Autre question'],
    ],

    // Box de collecte : capacité en produits, et seuil « à vider » en %.
    'box' => ['capacity' => 40, 'alert' => 85],

    // Administrateurs : durée d'une connexion et d'une invitation, en heures.
    'admin' => ['session' => 12, 'invitation' => 48],

    // Adresse du back office, pour le lien des invitations.
    'backoffice_url' => env('BACKOFFICE_URL', 'http://localhost:8001'),

    // Intitulés de poste proposés pour l'équipe d'une officine ; le rôle reste titulaire ou assistant.
    'job_titles' => ['Assistant', 'Assistante', 'Pharmacien adjoint', 'Préparateur en pharmacie', 'Caissier', 'Stagiaire'],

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

    // Recharge du porte-monnaie, en FCFA.
    'recharge' => [
        'min' => 100,
        'max' => 50000,
        'methods' => ['orange_money' => 'Orange Money', 'mtn_momo' => 'MTN MoMo', 'moov_money' => 'Moov Money', 'wave' => 'Wave'],
    ],

    // Mobile money. simulator : faux prestataire, refusé en production. return_url : adresse de l'application après le paiement.
    'payments' => [
        'driver' => env('PAYMENT_DRIVER', 'simulator'),
        'return_url' => env('PAYMENT_RETURN_URL', 'rapidpharma://wallet/recharge'),
        'webhook_secret' => env('JEKO_WEBHOOK_SECRET'),
    ],

    // log : le SMS est écrit dans storage/logs (refusé en production).
    'sms' => ['driver' => env('SMS_DRIVER', 'log')],

    // Notifications push. fcm : Firebase Cloud Messaging avec le compte de service du projet (JSON, base64 ou chemin) ;
    // log : écrites dans les logs. Les deux applications utilisent le même projet Firebase.
    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
        'firebase_credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    // Temps réel des discussions (Reverb, BROADCAST_CONNECTION=reverb) : adresse publique du serveur WebSocket, donnée
    // aux applications par GET realtime. Par défaut, l'API elle-même (nginx relaie /app vers Reverb).
    'realtime' => [
        'url' => env('REALTIME_URL', preg_replace('/^http/', 'ws', (string) env('APP_URL'))),
    ],

];
