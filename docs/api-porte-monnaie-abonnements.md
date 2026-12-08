# API · Porte-monnaie et abonnements

Base : `/api/v1/client`.

| Appel | Corps |
|---|---|
| `GET wallet` | Mouvements dans `data` ; `wallet`, `search_price`, `searches_left` et `next_page` à côté |
| `GET subscriptions` | `current`, `plans`, `history`, `wallet` |
| `POST subscriptions` | `plan` : `mensuel`, `trimestriel`, `annuel` ; `method` : `wallet` (seul moyen pour l'instant) |

`GET me` contient aussi `subscription`, l'abonnement en cours ou `null`.

La recharge par mobile money n'existe pas encore : elle dépend du prestataire de paiement.

## Formules

| `plan` | Prix | Services |
|---|---|---|
| `mensuel` | 500 F | `recherches_illimitees` |
| `trimestriel` | 1 250 F | `recherches_illimitees` |
| `annuel` | 4 000 F | `recherches_illimitees`, `rappels`, `boite_pharmacie`, `rendez_vous` |

Les prix viennent de `config/rapidpharma.php`, remplacés par `settings` (clé `plans`). Un nouveau prix ne s'applique qu'aux nouveaux achats.

## Règles

- **Durée** : du 12 octobre au 11 novembre inclus pour un mois.
- **Renouvellement** : possible 7 jours avant la fin. Il commence après l'abonnement en cours.
- **Passage à une formule avec plus de services** : possible à tout moment. Il commence aussitôt, et les jours restants s'ajoutent à sa durée.
- **Pas de prélèvement automatique** : le patient renouvelle lui-même.
- **Rappel** : notification `subscription.ending` 7 jours avant la fin, une seule fois, sauf si l'abonnement est déjà renouvelé ou si `notify_subscription` est désactivé.

Dans `plans`, `starts_at` et `ends_at` donnent la période obtenue en achetant aujourd'hui. Si `available_from` est rempli, l'achat n'est possible qu'à partir de cette date.

`state` : `upcoming`, `active`, `expired`, `cancelled`.

## Erreurs

| HTTP | `error` | Cas |
|---|---|---|
| 402 | `wallet_insufficient` | Voir `amount` et `wallet` |
| 409 | `already_subscribed` | Voir `available_from` |

## Tâche planifiée

`subscriptions:daily`, chaque jour à 8 h : abonnements terminés et rappels.
