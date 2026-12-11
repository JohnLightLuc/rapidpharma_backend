# API · Mes données

Écran « Mes données » du patient. Base : `/api/v1/client`.

| Appel | Réponse | Erreurs |
|---|---|---|
| `GET me/data` | Résumé de l'écran, dernier export | |
| `POST me/data/exports` | 202 et l'export à préparer ; 200 et l'export existant s'il est en préparation, ou prêt depuis moins de 24 h | |
| `GET me/data/exports/{id}` | L'archive ZIP | 409 `export_not_ready`, 410 `export_expired` |
| `DELETE me` | 204 | 409 `search_running`, 409 `reservation_running`, 409 `recharge_running` |

## Résumé

`profile` liste ce que le profil contient (`nom`, `telephone`, `email`, `date_naissance`, `groupe_sanguin`, `photo`). Puis les nombres : `addresses`, `searches` (terminées), `reservations`, `conversations`, `medications`, `appointments`, `cabinet`. `wallet` est le solde perdu en cas de suppression. `export` : `id`, `status` (`pending`, `ready`, `failed`), `requested_at`, `ready_at`, `expires_at`.

## Export

- Préparé par `data:exports`, lancé chaque minute par le planificateur ; il faut donc `php artisan schedule:work` en local et le cron Laravel en production.
- Une fois prêt, la notification `data.export_ready` (avec `export`) arrive dans l'application. En cas d'échec : `data.export_failed`, et une nouvelle demande est possible tout de suite.
- Téléchargeable 7 jours avec le jeton du patient, puis le fichier est supprimé.
- L'archive contient `donnees.json` (profil, adresses, recherches et réponses, réservations, avis, paiements, porte-monnaie, abonnements, discussions, conseils aimés, traitements et prises, rendez-vous, boîte à pharmacie, dépôts en box, tickets), `fichiers/` (photo de profil, photos de santé, fichiers des discussions) et `LISEZMOI.txt`.
- Les ordonnances des recherches n'y sont pas : elles sont supprimées après chaque recherche. Les notes internes du support non plus.

## Suppression du compte

Définitive et immédiate, après confirmation dans l'application. Refusée tant qu'une recherche ou une réservation est en cours.

| Effacé | Gardé sur une fiche anonyme |
|---|---|
| Traitements et prises, rendez-vous, boîte à pharmacie | Recherches, sans lieu précis (arrondi à 1 km environ) ni ordonnance |
| Adresses, assurances, photo de profil | Réservations et avis, pour l'historique des pharmacies |
| Discussions et leurs fichiers | Paiements (sans numéro de téléphone) et mouvements du porte-monnaie |
| Exports, notifications, appareils, sessions | Tickets, clôturés avec un message du système |

- Le solde du porte-monnaie est perdu ; il reste inscrit sur la fiche anonyme. L'abonnement en cours est annulé.
- Le numéro de téléphone est libéré : il peut créer un nouveau compte.
- Les pharmacies et le back office voient « Compte supprimé » à la place du patient.
