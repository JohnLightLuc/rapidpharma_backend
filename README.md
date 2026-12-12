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
PHP_INI_SCAN_DIR=:$PWD/php php artisan serve --port=8002   # php/uploads.ini autorise les pièces de 5 Mo
```

Dans un second terminal, `php artisan schedule:work` lance les tâches planifiées (clôture des recherches, expiration des réservations, recrédits, exports de données). Dans un troisième, `php artisan queue:work` envoie les notifications push.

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
- PHP limite les fichiers à 2 Mo par défaut. `public/.user.ini` relève cette limite avec PHP-FPM ; le serveur web (Nginx : `client_max_body_size 20m`) doit aussi l'autoriser.

## Documentation

- [Modèle de données](docs/modele-donnees.md)
- [API · Connexion du patient](docs/api-connexion-patient.md)
- [API · Profil du patient](docs/api-profil-patient.md)
- [API · Inscription d'une pharmacie](docs/api-inscription-pharmacie.md)
- [API · Connexion d'un membre de pharmacie](docs/api-connexion-pharmacie.md)
- [API · Équipe, profil et garde d'une pharmacie](docs/api-equipe-profil-pharmacie.md)
- [API · Accueil et activité de la pharmacie](docs/api-activite-pharmacie.md)
- [API · Pharmacies et adresses du patient](docs/api-pharmacies-adresses.md)
- [API · Codes et recherches](docs/api-codes-recherches.md)
- [API · Réservations et avis](docs/api-reservations.md)
- [API · Porte-monnaie et abonnements](docs/api-porte-monnaie-abonnements.md)
- [API · Espace santé du patient](docs/api-sante.md)
- [API · Mes données du patient](docs/api-donnees.md)
- [API · Box de collecte](docs/api-box.md)
- [API · Support](docs/api-support.md)
- [API · Notifications et push](docs/api-notifications.md)
- [API · Temps réel des discussions](docs/api-realtime.md)
- [API · Conseils en ligne](docs/api-conseils.md)
- [API · Données publiques (landing page)](docs/api-public.md)
- [API · Administrateurs et validation des dossiers](docs/api-administrateurs.md)
- [API · Back office : tableau de bord, pharmacies, gardes, patients, recherches, organismes, paramètres, santé et finances](docs/api-back-office.md)
- [Collections Postman des apps patient et pharmacie](postman/README.md)
