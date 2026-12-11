# API · Connexion du patient

Base : `/api/v1/client`. Envoyer et recevoir du JSON. Après connexion : en-tête `Authorization: Bearer <token>`.

| Écran | Appel | Corps |
|---|---|---|
| 03 Connexion, renvoi du code | `POST auth/code` | `phone` |
| 04 Code SMS | `POST auth/verify` | `phone`, `code`, `device_name` (facultatif) |
| 05 Profil (nouveau patient) | `POST auth/register` | `signup_token`, `nom`, `prenoms` ; facultatifs : `email`, `birth_date` (AAAA-MM-JJ), `blood_group` (`A+`, `A-`, `B+`, `B-`, `AB+`, `AB-`, `O+`, `O-`), `device_name` |
| 50 Compte | `GET me` | |
| Déconnexion | `POST auth/logout` | |

Le numéro est accepté avec ou sans espaces et indicatif (`+225 07 08 12 34 56`). Il est toujours renvoyé sur 10 chiffres.

## Réponses

`auth/code` : démarrer le compte à rebours avec `resend_in`.

```json
{ "data": { "phone": "0708123456", "expires_in": 600, "resend_in": 42 } }
```

`auth/verify`, patient connu (même format pour `auth/register`, en 201) : aller à l'accueil.

```json
{ "data": { "registered": true, "token": "1|…", "client": { "id": "RP-48213", "phone": "0708123456", "nom": "Kouadio", "prenoms": "Aya", "email": null, "birth_date": null, "blood_group": null, "wallet": 0, … } } }
```

`auth/verify`, nouveau numéro : aller à l'écran « Profil ». Le jeton d'inscription est valable 30 minutes.

```json
{ "data": { "registered": false, "signup_token": "…", "expires_in": 1800 } }
```

`me` renvoie l'objet `client` dans `data`, détaillé dans [Profil du patient](api-profil-patient.md). `auth/logout` renvoie 204 et ne déconnecte que cet appareil.

## Erreurs

`message` est affichable tel quel. Se baser sur `error` dans le code de l'application.

| HTTP | `error` | Cas |
|---|---|---|
| 401 | | Jeton absent ou révoqué : revenir à l'écran « Connexion » |
| 403 | `account_suspended` | Compte suspendu par RapidPharma |
| 403 | `wrong_account` | Jeton d'un compte qui n'est pas patient |
| 409 | `already_registered` | Le compte existe déjà : recommencer la connexion |
| 422 | `otp_invalid` | Code incorrect, avec `attempts_left` |
| 422 | `otp_expired` | Code expiré, déjà utilisé ou remplacé |
| 422 | `signup_expired` | Jeton d'inscription expiré : vérifier à nouveau le numéro |
| 422 | | Champ invalide : messages par champ dans `errors` |
| 429 | `otp_locked` | 3 codes incorrects : blocage de 15 minutes, avec `retry_after` en secondes |
| 429 | `otp_too_many_requests` | Trop de codes demandés, avec `retry_after` |
| 503 | `code_not_sent` | Code non envoyé : le patient peut réessayer tout de suite |

## Règles

- Code à 6 chiffres, valable 10 minutes, à usage unique. Un nouveau code remplace le précédent, mais ne lève pas un blocage.
- 5 codes par heure et par numéro, 60 par heure et par adresse IP. Réglages dans `config/rapidpharma.php`.
- En local, le code est écrit dans `storage/logs/laravel.log`. En production, l'API refuse tout envoi sans fournisseur de SMS.
- Pour les essais, `OTP_TEST_CODE=123456` dans `.env` remplace le code au hasard, pour les patients et les pharmacies (en local aussi pour les administrateurs). Il faut quand même demander un code avant, et les limites restent les mêmes. Ignoré si `APP_ENV=production` ; sur un serveur public, ne l'utiliser qu'avec des données fictives.
- Les codes sont supprimés après un jour par `model:prune` : le planificateur de Laravel (`schedule:run`) doit tourner en production.
