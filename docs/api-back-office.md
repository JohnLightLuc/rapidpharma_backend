# API · Back office : tableau de bord, pharmacies, gardes, patients et recherches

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

## Patients (module `clients`)

| Appel | Accès | Corps ou filtres |
|---|---|---|
| `GET clients` | r | `q` (identifiant, téléphone, nom, prénoms, e-mail), `status` (`active`, `suspended`, `deleted`), `page` |
| `GET clients/{id}` | r | `id` : identifiant patient, `RP-48213` |
| `GET clients/{id}/transactions` | r | `page` |
| `POST clients/{id}/status` | w | `status` : `active` ou `suspended` ; `reason`, obligatoire pour suspendre |
| `POST clients/{id}/credit` | w | `amount` (100 à 10 000 F), `reason` |

- La liste est paginée par 25, les comptes les plus récents d'abord. Dans le téléphone et l'identifiant, les espaces de la recherche sont ignorés.
- Un compte supprimé par le patient apparaît « Compte supprimé », avec le statut `deleted` et sans téléphone. Il ne peut être ni suspendu ni crédité (409 `account_deleted`).
- La fiche donne le profil, les assurances, l'abonnement en cours, les 15 derniers mouvements du porte-monnaie, les 10 dernières recherches et les 5 derniers tickets. Les données de santé n'y figurent pas.
- Une suspension ferme toutes les connexions du patient. Il ne peut plus se reconnecter tant que son compte n'est pas réactivé.
- Le crédit est un geste commercial. Le motif apparaît dans l'historique avec le nom de l'administrateur, et le patient est notifié. Pour une recherche, utiliser le recrédit de la recherche.

## Recherches (module `searches`)

| Appel | Accès | Corps ou filtres |
|---|---|---|
| `GET searches` | r | `q` (référence, identifiant ou téléphone du patient), `status`, `pharmacy` (code d'une pharmacie sollicitée), `from`, `to` (`AAAA-MM-JJ`), `page` |
| `GET searches/{ref}` | r | |
| `POST searches/{ref}/recredit` | w | |

- La liste est paginée par 30, les plus récentes d'abord. Elle donne le nombre de pharmacies sollicitées et de réponses.
- La fiche donne les produits demandés, l'assurance ou le bon, chaque pharmacie sollicitée avec sa distance, son état et sa réponse, et les mises de côté. L'ordonnance et la photo du bon ne sont pas montrées : `has_media` indique seulement leur présence.
- `can_recredit` indique si le recrédit est possible : recherche payée et terminée dont toutes les réponses sont négatives. Sans aucune réponse, le recrédit est déjà automatique. Le même contrôle s'applique au recrédit depuis un ticket.

| Code | Erreur |
|---|---|
| 409 | `recredit_refused` : déjà recréditée, gratuite, en cours, ou une pharmacie a proposé des produits |
