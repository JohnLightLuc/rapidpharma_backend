# RapidPharma · API

API Laravel de RapidPharma, seule à accéder à la base de données. Elle sert les applications mobiles patient et pharmacie, le web pharmacie, le back office et la landing page.

## Stack

- PHP 8.3+, Laravel 13, Sanctum (jetons Bearer, sans session ni mot de passe)
- SQLite en local, MySQL 8 en production

## Installation

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite   # en local
php artisan migrate --seed
php artisan serve --port=8002
```

Vérification : `curl http://localhost:8002/api/v1/status`

## Tests et style

```bash
composer test
vendor/bin/pint
```

## Conventions

- Toutes les routes sont préfixées par `/api/v1` ; toutes les réponses, erreurs comprises, sont en JSON.
- Pas de table `users` : les comptes sont `clients`, `pharmacy_users` et `admins`.
- Les migrations n'existent que dans ce projet. Les autres applications n'ont aucun accès à la base.

## Documentation

- [Modèle de données](docs/modele-donnees.md)
- [API · Connexion du patient](docs/api-connexion-patient.md)
- [API · Profil du patient](docs/api-profil-patient.md)
- [API · Connexion d'un membre de pharmacie](docs/api-connexion-pharmacie.md)
