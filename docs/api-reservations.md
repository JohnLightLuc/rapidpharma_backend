# API · Réservations et avis

1. Le patient choisit une réponse, voit les prix et paie un frais fixe de 100 F.
2. La pharmacie confirme la mise de côté, ou la refuse avec un motif.
3. Le patient présente son code de retrait et son ordonnance, puis paie les produits au comptoir.

## Patient

Base : `/api/v1/client`.

| Appel | Corps |
|---|---|
| `GET searches/{ref}/responses/{id}` | Écran « Réserver » : produits et prix, `missing`, `total_counter`, `fee`, `hold_hours`, `wallet` |
| `POST searches/{ref}/reservations` | `response_id`, `method` : `wallet` (seul moyen pour l'instant) |
| `GET reservations` | Filtre `tab` : `active`, `picked`. `active_count` à côté de `data` |
| `GET reservations/{id}` | Détail, code de retrait et `qr` (contenu du QR code) |
| `POST searches/{ref}/review` | `rating` de 1 à 5, `tags` et `comment` facultatifs |

Dans le détail d'une recherche, `can_reserve` indique pour chaque réponse si le bouton « Réserver » est actif, et `reservation` contient la dernière réservation.

Notifications : `reservation.confirmed`, `reservation.refused`, `reservation.expired`, `reservation.picked`.

Valeurs de `tags` : `Réponse rapide`, `Produits disponibles`, `Accueil agréable`, `Appli simple`, `Bon conseil`, `Trop lent`, `Infos inexactes`, `Produit absent au comptoir`, `Accueil`, `Appli compliquée`.

## Pharmacie (droit `retrait`)

Base : `/api/v1/pharmacy`.

| Appel | Corps |
|---|---|
| `GET reservations` | `tab` : `to_confirm` (par défaut), `to_pickup`, `picked`, `expired` (avec les refusées). `counts` et `enabled` à côté de `data` |
| `GET reservations/{id}` | Détail |
| `POST reservations/{id}/confirm` | |
| `POST reservations/{id}/refuse` | `reason`, transmis au patient |
| `POST reservations/lookup` | `code` saisi ou contenu du QR code : vérifie avant l'encaissement |
| `POST reservations/pickup` | `code`, `counter_payment`, `prescription_checked: true` |

`counter_payment` : `especes`, `orange_money`, `wave`, `mtn_momo`, `assurance_complement`. Du patient, la pharmacie ne voit que le numéro masqué.

## Règles

- **Frais** : fixe, 30 % pour la pharmacie et 70 % pour RapidPharma. Ce n'est pas un acompte : `total_counter` est à encaisser en entier.
- **Une seule réservation par recherche**. Réserver arrête la recherche, sans pénaliser les pharmacies qui n'ont pas répondu.
- **Réponses réservables** jusqu'à la fin du code de recherche (24 h), même après les 30 minutes de réponse, sauf si le patient a arrêté la recherche.
- **Délai de retrait** : 4 h à partir du paiement, et non de la confirmation.
- **Avis** : un par recherche, une fois la recherche et la réservation terminées.

| Fin de la réservation | Frais | Autre réponse réservable |
|---|---|---|
| Retirée | Dû | Non |
| Refusée par la pharmacie | Recrédité | Oui |
| Confirmée mais non retirée à temps | Dû | Non |
| Jamais confirmée par la pharmacie | Recrédité | Oui |

Une pharmacie suspendue ne peut plus confirmer, mais elle peut refuser ou remettre des produits déjà mis de côté.

Réglages : `reservation` dans `config/rapidpharma.php`, remplacé par `settings`. `enabled: false` bloque les nouvelles réservations ; celles en cours continuent.

## Erreurs

| HTTP | `error` | Cas |
|---|---|---|
| 402 | `wallet_insufficient` | Solde insuffisant |
| 403 | `reservations_disabled`, `pharmacy_inactive` | |
| 404 | `pickup_code_unknown` | Code inconnu, ou d'une autre pharmacie |
| 409 | `already_reserved` | Voir `reservation` |
| 409 | `search_ended`, `not_reservable` | Recherche terminée, ou réponse qui ne peut pas être réservée |
| 409 | `reservation_to_confirm`, `reservation_to_pickup`, `reservation_picked`, `reservation_refused`, `reservation_expired` | Action impossible : le code donne l'état actuel |
| 409 | `review_too_early`, `already_reviewed` | |

## Tâche planifiée

`reservations:expire` tourne chaque minute. La lecture d'une réservation applique aussi l'expiration.
