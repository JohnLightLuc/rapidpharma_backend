# Collections Postman des apps mobiles

Deux collections couvrent toute l'API des applications mobiles :

- `collections/RapidPharma App patient` : 89 requêtes ;
- `collections/RapidPharma App pharmacie` : 62 requêtes, valables aussi pour l'espace web des pharmacies.

L'environnement `environments/RapidPharma local.environment.yaml` pointe sur une API locale (`http://localhost:8000/api/v1`). Il contient aussi le numéro du patient de démonstration et celui de la pharmacie de démonstration, tous deux créés par `php artisan db:seed`.

## Démarrer

1. Ouvrir le dossier `postman/` dans Postman (Local View) ou utiliser le Postman CLI.
2. Choisir l'environnement « RapidPharma local ».
3. Lancer « Connexion > Demander un code ». En local, le code à 6 chiffres est écrit dans `storage/logs/laravel.log`.
4. Lancer « Connexion > Vérifier le code » avec ce code. Le jeton est enregistré tout seul et sert à toutes les autres requêtes.

## Fonctionnement

- Les identifiants sont enregistrés dans les variables de la collection : ceux que renvoient les créations (recherche, réservation, traitement…) et le premier élément de chaque liste. Les requêtes de détail s'enchaînent ainsi sans saisie.
- Toutes les requêtes envoient `Accept: application/json`, que les apps doivent aussi envoyer. Sans cet en-tête, certaines erreurs reviennent en HTML.
- En cas d'erreur, le code de l'app se base sur le champ `error`. Le champ `message` peut être affiché tel quel.
- Pour les envois de fichiers (photos, ordonnance, pièces du dossier pharmacie), choisir le fichier dans Postman avant d'envoyer la requête.
- Chaque collection se termine par le dossier « Déconnexion », à lancer en dernier.

## Recharger le porte-monnaie

Dans « Porte-monnaie et abonnements » : lancer « Recharger », puis « Simuler le paiement », puis « Suivre une recharge ». Changer `outcome` pour essayer un refus, une confirmation perdue ou reçue deux fois. Aucun argent réel ne circule.

## Parcours complet

1. **Pharmacie** : « Codes > Nouveau code au comptoir ». Recopier le code dans la variable `search_code` de la collection patient.
2. **Patient** : « Recherches > Lancer une recherche (liste) ».
3. **Pharmacie** qui reçoit la requête : « Requêtes > Requêtes », puis « Répondre ».
4. **Patient** : « Recherches > Détail d'une recherche », puis « Réservations > Réserver ».
5. **Pharmacie** : « Mises de côté > Confirmer ». Copier le code de retrait du patient dans `pickup_code`, puis lancer « Remettre au patient ».

La recherche n'est pas envoyée à la pharmacie qui a remis le code. Dans les données de démonstration, la requête arrive donc à la Pharmacie Saint-Joseph : pour cette étape, se connecter avec le numéro de son titulaire, `0172305514`.

Les écrans santé (traitements, rendez-vous, boîte à pharmacie, box) demandent l'abonnement annuel. Le détail de chaque appel se trouve dans `docs/`.
