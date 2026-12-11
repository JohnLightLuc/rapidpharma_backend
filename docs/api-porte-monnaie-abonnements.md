# API · Porte-monnaie et abonnements

Base : `/api/v1/client`.

| Appel | Corps |
|---|---|
| `GET wallet` | Mouvements dans `data` ; `wallet`, `search_price`, `searches_left` et `next_page` à côté |
| `POST wallet/recharges` | `amount` : de 100 à 50 000 F ; `method` : `orange_money`, `mtn_momo`, `moov_money`, `wave` |
| `GET wallet/recharges/{ref}` | État de la recharge dans `data`, et solde à jour dans `wallet` |
| `GET subscriptions` | `current`, `plans`, `history`, `wallet` |
| `POST subscriptions` | `plan` : `mensuel`, `trimestriel`, `annuel` ; `method` : `wallet` (seul moyen pour l'instant) |

`GET me` contient aussi `subscription`, l'abonnement en cours ou `null`.

## Recharger par mobile money

1. `POST wallet/recharges` crée une recharge `pending` et renvoie `payment_url`. Les montants et les opérateurs acceptés sont dans `recharge`, renvoyé par `GET wallet`.
2. L'application ouvre `payment_url`. Le patient paie, puis revient sur `PAYMENT_RETURN_URL?ref=…&result=success` ou `result=error` (par défaut `rapidpharma://wallet/recharge`).
3. Au retour, l'application relit `GET wallet/recharges/{ref}` toutes les 5 secondes tant que `status` vaut `pending`. **`result=success` ne prouve pas le paiement** : seul `status` compte.

- `status` : `pending`, `success` ou `failed`. Pour un échec, `failure.message` s'affiche tel quel ; `failure.code` vaut `failed`, `expired` ou `not_started`.
- Le solde augmente seulement quand le prestataire confirme, et une seule fois.
- Une recharge non payée expire après 30 minutes. Si l'opérateur la valide en retard, elle est quand même créditée et passe à `success`.
- `payment_url` n'est donnée qu'à la création. Si le patient la perd, il refait une recharge.
- Notifications : `wallet.recharged` et `wallet.recharge_failed`, avec la référence dans `payment`.
- 5 recharges par minute au plus.

### Simulateur

Jeko n'a pas d'environnement de test : chaque essai y est un vrai paiement. Avec `PAYMENT_DRIVER=simulator`, `payment_url` mène donc à une page de l'API, sans argent réel. Le simulateur est refusé en production.

Pour un test automatique : `POST /api/v1/simulator/payments/{id}` avec `outcome`, où `{id}` est la fin de `payment_url`.

| `outcome` | Ce qui se passe |
|---|---|
| `success` | Payé ; la confirmation arrive aussitôt |
| `failed` | Refusé par l'opérateur. Comme chez Jeko, aucune confirmation : l'échec se voit en relisant la recharge |
| `success_twice` | Payé ; la confirmation arrive deux fois, le solde n'est crédité qu'une fois |
| `success_silent` | Payé ; la confirmation se perd, la recharge est rattrapée à la relecture ou par la tâche planifiée |
| `expired` | Le patient n'a pas validé à temps |

### Passer à Jeko

Le simulateur suit la documentation de Jeko : une référence par tentative, montants en centimes, même confirmation signée. Il reste à :

1. écrire la classe qui appelle Jeko, sur le modèle de `app/Payments/PaymentGateway.php`, et la déclarer dans `AppServiceProvider` ;
2. déclarer `https://…/api/v1/webhooks/jeko` dans le tableau de bord de Jeko, puis copier son secret dans `JEKO_WEBHOOK_SECRET` ;
3. faire un vrai paiement d'un petit montant, dans un magasin Jeko réservé aux tests.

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
| 503 | `payment_unavailable` | Prestataire injoignable ; rien n'est débité |

## Tâches planifiées

`payments:check`, chaque minute : demande au prestataire l'état des recharges en attente. `payments:check --expired`, chaque heure : revoit celles qui ont expiré depuis moins de 24 h.

`subscriptions:daily`, chaque jour à 8 h : abonnements terminés et rappels.
