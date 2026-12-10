# API · Tableau de bord, pharmacies et gardes du back office

Base : `/api/v1/admin`. Accès par module selon le rôle (`config/roles.php`) : `r` = lecture, `w` = modification.

## Tableau de bord (module `dash`)

`GET dashboard`

- `figures` : recherches du jour, taux de réponse sur 7 jours (en %, `null` sans recherche), réservations du jour, pharmacies actives et patients (hors comptes supprimés).
- `alerts` : `key`, `label`, `count`. Seules les alertes des modules du rôle sont données : dossiers à valider (`kyc`), tickets non assignés (`tickets`), box à vider (`boxes`), recherches sans réponse (`searches`), pharmacies actives restées 3 fois de suite sans répondre (`pharmas`).
- `latest_searches` : les 8 dernières recherches, ou `null` sans le module `searches`.

## Pharmacies validées (module `pharmas`)

| Appel | Accès | Corps ou filtres |
|---|---|---|
| `GET pharmacies` | r | `q` (nom, code, commune, quartier), `status` (`active`, `inactive`, `suspended`, `removed`), `commune`, `page` |
| `GET pharmacies/{code}` | r | |
| `GET pharmacies/{code}/activity` | r | `q`, `page` |
| `POST pharmacies/{code}/status` | w | `status` : `active`, `suspended` ou `removed` ; `reason`, obligatoire sauf pour `active` |

- Les dossiers en cours ou refusés n'apparaissent pas ici, mais dans `applications`. Leur fiche répond 404.
- La liste est paginée par 25, par nom. `counts` donne le nombre de pharmacies par statut.
- La fiche ajoute les coordonnées, l'équipe (titulaire en premier), les organismes acceptés, la prochaine garde publiée et le motif de la dernière décision (`review_note`). `stats` porte sur les 30 derniers jours : requêtes reçues, réponses, taux de réponse, délai moyen, mises de côté retirées. La note moyenne et le nombre d'avis portent sur toute la durée.
- `activity` est le journal des actions de l'équipe, du plus récent au plus ancien, paginé par 50.

**Changement de statut**
- Une suspension ou un retrait rend la pharmacie indisponible et enregistre le motif. Le titulaire en est notifié avec le motif, et l'action est inscrite au journal d'audit.
- Une réactivation efface le motif et remet à zéro le compteur de requêtes sans réponse.
- Une pharmacie retirée perd ses gardes à venir et ne peut plus être réactivée : elle doit refaire une inscription.

| Code | Erreur |
|---|---|
| 409 | `same_status` : la pharmacie a déjà ce statut |
| 409 | `pharmacy_removed` : la pharmacie a été retirée du réseau |

## Planning des gardes (module `garde`)

| Appel | Accès | Corps |
|---|---|---|
| `GET garde/{mois}` | r | `mois` au format `AAAA-MM` |
| `PUT garde/{mois}` | w | `weeks` : `{ "2027-01-02": ["OFF-0102", "OFF-0187"] }` |
| `POST garde/{mois}/publish` | w | |

- Une semaine de garde va du samedi 8 h au samedi suivant 8 h. Un mois contient les semaines qui commencent un de ses samedis, soit 4 ou 5 semaines.
- La réponse donne `status` (`null` tant que rien n'est enregistré, `draft` ou `published`), `published_at`, et pour chaque semaine `starts_at`, `ends_at`, `started` et les pharmacies de garde.
- `PUT` remplace les pharmacies des seules semaines envoyées ; les autres ne changent pas. Une liste vide retire toutes les pharmacies de la semaine. Seules les pharmacies actives sont acceptées.
- Un brouillon n'est visible ni par les patients ni par les pharmacies. La publication rend les gardes visibles dans les applications et notifie le titulaire de chaque pharmacie de garde.
- Un planning publié reste modifiable pour les semaines à venir. Les pharmacies ajoutées sont notifiées. Une semaine déjà commencée ne change plus.

| Code | Erreur |
|---|---|
| 422 | `week_unknown` : la date n'est pas un samedi du mois (`weeks`) |
| 422 | `pharmacy_not_active` : pharmacie inconnue ou non active (`pharmacies`) |
| 422 | `planning_empty` : aucune pharmacie de garde à publier |
| 409 | `week_started` : la semaine a commencé (`week`) |
| 409 | `already_published` |
