# API · Espace santé du patient

Base : `/api/v1/client/health`. Compris dans l'abonnement annuel ; sinon 403 `subscription_required`. Les données sont gardées à la fin de l'abonnement et redeviennent accessibles au réabonnement.

`PUT` remplace tout l'élément : un champ absent est effacé. La photo est à part et n'est pas touchée.

## Rappels de prise

| Appel | Corps |
|---|---|
| `GET options` | Natures (`forms`) et unités (`units`). Accessible sans abonnement |
| `GET intakes?date=2026-12-08` | Prises du jour (aujourd'hui par défaut), `taken`, `total` et `as_needed` |
| `GET medications` | Traitements en cours, puis terminés |
| `POST medications`, `PUT medications/{id}` | Voir ci-dessous |
| `GET medications/{id}`, `DELETE medications/{id}` | Le détail contient les 30 dernières prises (`history`) |
| `POST medications/{id}/intakes` | `status` : `taken` ou `skipped` ; `scheduled_at` tel que reçu dans `intakes` |
| `POST medications/{id}/photo`, `DELETE medications/{id}/photo` | Fichier `photo`, 5 Mo au plus |

| Champ | Règle |
|---|---|
| `name`, `form`, `dose`, `starts_on` | Obligatoires. `dose` : nombre entier d'unités par prise |
| `dosage`, `dosage_unit` | Facultatifs ; l'unité est obligatoire avec un dosage |
| `frequency` | `daily`, `weekdays`, `interval` ou `as_needed` |
| `weekdays` | Pour `weekdays` : `[1, 3]`, lundi = 1 |
| `interval_days` | Pour `interval` : 2 au moins, compté depuis `starts_on` |
| `times` | `["08:00", "20:00"]`, 12 au plus. Ignoré pour `as_needed` |
| `stock` | Facultatif |
| `ends_on` | Dernier jour compris ; absent : en continu |

- État d'une prise : `pending`, `taken`, `skipped`, ou `missed` (jour passé, rien de noté).
- Une prise du jour peut être notée en avance, jamais celle du lendemain. Renvoyer la même prise la corrige sans la compter deux fois.
- `as_needed` : `scheduled_at` est facultatif (maintenant). Deux envois dans la même minute comptent pour une prise.
- Le stock baisse à chaque prise. `runs_out_on` : premier jour où il ne suffira plus, si le traitement continue. `low_stock` : dans 3 jours ou moins.

## Rendez-vous

| Appel | Corps |
|---|---|
| `GET appointments` | Filtre `tab` : `upcoming`, `past`, `cancelled`. `counts` à côté de `data` |
| `POST appointments`, `PUT appointments/{id}` | `type` (`consultation`, `retrait_examen`, `vaccination`), `reason`, `scheduled_at` ; facultatifs : `facility`, `doctor`, `location`, `contact`, `remind_before` |
| `GET appointments/{id}`, `DELETE appointments/{id}` | |
| `POST appointments/{id}/cancel`, `POST appointments/{id}/restore` | Seulement avant la date ; sinon 409 `appointment_unchanged` |

`remind_before` : `1h`, `3h`, `1d`, `2d`, `1w`, ou absent.

## Boîte à pharmacie

| Appel | Corps |
|---|---|
| `GET cabinet` | Par date de péremption |
| `POST cabinet`, `PUT cabinet/{id}` | `name`, `form`, `quantity` ; facultatifs : `dosage`, `dosage_unit`, `expires_on` (`2027-06`), `alert_days` (`0`, `7`, `30`, `90`) |
| `GET cabinet/{id}`, `DELETE cabinet/{id}` | |
| `POST cabinet/{id}/photo`, `DELETE cabinet/{id}/photo` | |

Le produit est bon jusqu'au dernier jour du mois indiqué. `state` : `ok`, `soon` (30 jours ou moins, ou alerte atteinte), `expired`.

100 éléments au plus par liste : 409 `too_many_items`.

## Notifications

`health:remind` tourne chaque minute. Aucun rappel si `notify_health` est désactivé ou sans abonnement annuel.

| `type` | Quand |
|---|---|
| `health.intake` | À l'heure de la prise, si elle n'est pas déjà notée |
| `health.appointment` | Selon `remind_before` |
| `health.expiry` | À la date d'alerte, à partir de 8 h |

Ces notifications restent dans l'application. Pour sonner à l'heure même sans réseau, l'application mobile doit programmer ses propres alarmes à partir de `medications`.
