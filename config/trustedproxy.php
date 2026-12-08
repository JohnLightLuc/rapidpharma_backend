<?php

// IP du répartiteur de charge et des serveurs web RapidPharma, séparées par des virgules.
// Ils transmettent l'IP du visiteur (X-Forwarded-For), sur laquelle portent les limites d'appels.
return ['proxies' => env('TRUSTED_PROXIES')];
