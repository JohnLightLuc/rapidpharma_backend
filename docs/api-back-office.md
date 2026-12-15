# API · Back office

Base : `/api/v1/admin`. Accès par module selon le rôle (`config/roles.php`) : `r` = lecture, `w` = modification.

## Tableau de bord (module `dash`)

`GET dashboard`

- `figures` : recherches du jour, taux de réponse sur 7 jours (en %, `null` sans recherche), réservations du jour, pharmacies actives et patients (hors comptes supprimés).
- `alerts` : `key`, `label`, `count`. Seules les alertes des modules du rôle sont données : dossiers à valider (`kyc`), tickets non assignés (`tickets`), box à vider (`boxes`), recherches sans réponse (`searches`), pharmacies actives restées sans répondre à plusieurs requêtes de suite, selon le paramètre `unanswered_alert_after` (`pharmas`).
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

## Organismes (module `orgs`)

Référentiel commun des assurances, mutuelles, gestionnaires et bons. Un organisme ajouté par un patient ou une pharmacie est utilisable tout de suite, puis il est contrôlé ici.

| Appel | Accès | Corps ou filtres |
|---|---|---|
| `GET organismes` | r | `q` (nom, sigle), `type`, `status` (`to_review`, `ok`, `off`, `merged`, `rejected`) |
| `POST organismes` | w | `name`, `type`, `sigle` |
| `PATCH organismes/{id}` | w | `name`, `sigle`, `type`, `status` (`ok` pour valider ou réactiver, `off` pour désactiver) |
| `POST organismes/{id}/merge` | w | `target_id` : organisme validé à garder |
| `POST organismes/{id}/reject` | w | |

- `to_review` regroupe les organismes ajoutés par les patients et les pharmacies (`new`) et les doublons signalés (`dup`). `counts.to_review` donne leur nombre.
- Chaque organisme indique qui l'a ajouté (`declared_by`) et combien de pharmacies et de patients l'ont choisi.
- Le nom est toujours enregistré en majuscules. Deux organismes ne peuvent pas porter le même nom (409 `organisme_exists`).
- **Fusion :** les pharmacies et les patients du doublon passent sur l'organisme gardé. Si quelqu'un saisit de nouveau le nom du doublon, il est mené à l'organisme gardé.
- **Rejet**, réservé aux organismes à contrôler : l'organisme est retiré des pharmacies et des patients qui l'avaient choisi.
- **Désactivation :** l'organisme n'est plus proposé dans les applications, mais les pharmacies et les patients le gardent. Il revient si on le réactive.
- Un organisme fusionné ou rejeté ne se modifie plus (409 `organisme_closed`).

## Paramètres de recherche (module `params`)

| Appel | Accès | Corps |
|---|---|---|
| `GET params` | r | |
| `PUT params` | w | Tous les champs ci-dessous |

| Champ | Valeurs | Défaut |
|---|---|---|
| `radius_default` | Rayon proposé, de 0,5 à 20 km | 3 |
| `radius_max` | Rayon maximal, au moins `radius_default`, jusqu'à 30 km | 10 |
| `response_timeout` | Délai de réponse des pharmacies, de 5 à 240 min | 30 |
| `code_validity_hours` | Validité d'un code de recherche, de 1 à 72 h | 24 |
| `unanswered_alert_after` | Requêtes sans réponse de suite avant l'alerte du tableau de bord, de 1 à 50 | 5 |

La réponse donne les valeurs en vigueur, les valeurs par défaut et la date de la dernière modification. Chaque modification est inscrite au journal d'audit avec les valeurs d'avant et d'après. Le prix d'une recherche se règle dans la tarification.

## Informations de l'entreprise (module `params`)

Ce que les applications lisent dans [`GET public/company`](api-public.md#entreprise).

| Appel | Accès | Corps |
|---|---|---|
| `GET company` | r | |
| `PUT company` | w | Tous les champs ci-dessous |

| Champ | Règle |
|---|---|
| `name`, `legal_name` | Obligatoires : nom commercial (`RapidPharma`) et raison sociale (`SKATCHI SARL`) |
| `rccm`, `address`, `hours` | Facultatifs, texte libre (`hours` : « Lun–Sam, 8h–20h ») |
| `email` | Obligatoire |
| `phone`, `whatsapp` | Facultatifs : chiffres, espaces et `+` au début |
| `facebook`, `instagram`, `linkedin` | Facultatifs, liens `https://` |
| `client_ios`, `client_android`, `pharmacy_ios`, `pharmacy_android` | Facultatifs : liens des stores, `https://` |
| `terms_url`, `privacy_url`, `legal_url` | Obligatoires, `https://`. Par défaut, les sections de la page `/mentions-legales` de la landing (`LANDING_URL`) |
| `terms_version` | Obligatoire : date des CGU en vigueur, `AAAA-MM-JJ` |

La réponse donne les valeurs en vigueur, les valeurs par défaut (`config/rapidpharma.php`) et la date de la dernière modification. Seuls les champs changés sont inscrits au journal d'audit ; un changement de `terms_version` y est signalé.

## Santé (module `sante`)

`GET health?month=AAAA-MM` : usage de l'espace santé, en lecture seule. Chiffres agrégés et anonymes (RG-110) : ni patient, ni nom de produit.

`subscribers` : patients dont l'abonnement en cours comprend l'espace santé. `min_patients` : plus petit groupe affiché (5, dans `config/rapidpharma.php`).

| Partie | `figures` |
|---|---|
| `reminders` | `active` : traitements à heures fixes en cours |
| `intakes` | Prises prévues des 30 derniers jours, sans aujourd'hui : `taken`, `skipped` (ignorées), `missed` (non notées), `total` et `adherence` (% de prises notées « pris », `null` sans prise) |
| `appointments` | Rendez-vous du mois demandé (mois en cours par défaut) : `total`, `upcoming`, `past`, `cancelled`. L'application ne sait pas si le patient s'y est rendu |
| `cabinet` | Produits suivis : `items`, `expired`, `within_30_days`, `within_90_days` (de 31 à 90 jours), `valid`, `no_date`, et `alerted_this_month` |

Chaque partie donne aussi `patients` et `masked`. Si elle concerne de 1 à 4 patients, `masked` vaut `true`, et `patients` et `figures` valent `null` : afficher « Trop peu de patients ». Les rappels, les prises et les produits ne comptent que les abonnés actuels.

Les patients sont prévenus automatiquement des péremptions, à la date qu'ils ont choisie : le back office n'envoie pas d'alerte.

## Finances

### Tarification (module `tarifs`)

| Appel | Accès | Corps |
|---|---|---|
| `GET pricing` | r | |
| `PUT pricing` | w | Tous les champs ci-dessous |

| Champ | Valeurs |
|---|---|
| `search_price` | Prix d'une recherche sans abonnement, de 0 à 10 000 F |
| `reservation.enabled` | Mise de côté proposée aux patients |
| `reservation.fee` | Frais fixe de réservation, de 0 à 10 000 F |
| `reservation.pharmacy_share` | Part de la pharmacie, en % |
| `reservation.hold_hours` | Délai de retrait, de 1 à 48 h |
| `plans.{mensuel,trimestriel,annuel}.price` | Prix de chaque formule ; les trois sont obligatoires |

Les nouveaux tarifs s'appliquent aux opérations suivantes. Une réservation ou un abonnement déjà payé garde son prix. Le journal d'audit ne garde que les valeurs modifiées, avant et après.

### Paiements (module `pays`)

| Appel | Accès | Filtres |
|---|---|---|
| `GET payments` | r | `q` (référence, référence de l'opérateur, téléphone, identifiant du patient), `purpose`, `method`, `status`, `from`, `to`, `page` |
| `GET payments/{ref}` | r | |

- La liste est paginée par 30, les plus récents d'abord. `total_success` donne le montant encaissé parmi les paiements filtrés.
- Le détail ajoute la référence de l'opérateur, le numéro payeur, le motif d'échec, et l'abonnement ou la réservation payés.
- Il n'y a pas de remboursement par mobile money : un refus de pharmacie est recrédité sur le porte-monnaie.

### Abonnements (module `subs`)

`GET subscriptions` : filtres `plan` et `status` (`active`, `ending` pour ceux qui arrivent à échéance dans les 7 jours, `expired`, `cancelled`).

`summary.active` donne, par formule, le prix actuel et le nombre d'abonnés en cours. `summary.month` donne le nombre et le montant des abonnements souscrits ce mois-ci.

### Trésorerie (module `treso`)

`GET treasury?month=AAAA-MM` (mois en cours par défaut), en FCFA.

| Partie | Contenu |
|---|---|
| `cash_in` | Argent reçu par mobile money : recharges, et paiements directs d'abonnements ou de frais |
| `revenue` | Recherches payées moins leurs recrédits, abonnements, part RapidPharma des frais de réservation, moins les gestes commerciaux ; `total` |
| `details` | Recherches payées et recréditées, frais de réservation recrédités, frais en attente (réservations pas encore retirées) |
| `pharmacies_due` | Part des frais due aux pharmacies : total et détail par pharmacie |
| `wallets_balance` | Total des porte-monnaie aujourd'hui, dû aux patients |

Une part de frais est acquise quand la réservation est retirée, ou confirmée puis non retirée. Sinon, les frais sont recrédités au patient. Le versement aux pharmacies n'est pas encore suivi dans l'API.
