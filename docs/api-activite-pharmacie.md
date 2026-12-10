# API · Accueil et activité de la pharmacie

Base : `/api/v1/pharmacy`. Pharmacie validée.

| Appel | Droit | Réponse |
|---|---|---|
| `GET dashboard` | `home` | Chiffres du jour et ce qui attend l'équipe |
| `GET activity` | `activity` | `period` : `day`, `week` (par défaut) ou `month`. 422 sinon |

## Accueil

- `today` : `codes` remis, `requests` reçues, `answer_seconds` (délai moyen de réponse, `null` sans réponse).
- `requests` : requêtes sans réponse d'une recherche en cours. Droit `reply`.
- `reservations` : `to_confirm`, `to_pickup`. Droit `retrait`.
- `conversations` : `open`, `unread` (messages non lus). Droit `chat`.
- `box` : `fill_percent`, `alert` (à vider). Droit `box`, `null` sans box.

Une partie vaut `null` si le membre n'a pas le droit correspondant.

## Activité

Périodes, aujourd'hui compris : `day` depuis minuit, `week` les 7 derniers jours, `month` les 30 derniers jours.

`figures` :

| Clé | Écran |
|---|---|
| `codes` | Codes remis |
| `requests` | Requêtes reçues |
| `answer_seconds` | Délai moyen de réponse, en secondes |
| `reservations` | Patients orientés vers vous (réservations payées) |
| `response_rate` | Taux de réponse, en % ; `null` sans requête |
| `responses`, `responses_all` | Réponses, dont « tout disponible » |
| `pickups` | Mises de côté retirées |
| `fees` | Part des frais de réservation revenant à la pharmacie, en FCFA : réservations retirées, ou confirmées puis non retirées |

`changes` : évolution en % de chaque chiffre par rapport à la période précédente de même durée (hier jusqu'à la même heure pour `day`). `null` si la période précédente vaut 0.

`chart` : requêtes reçues ; `label`, `from`, `value`. 12 tranches de 2 h pour `day` (0 h à 22 h), un point par jour sinon. L'application peut regrouper les 30 jours par semaine.
