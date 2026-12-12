# API · Codes et recherches

1. Une pharmacie remet un code au patient.
2. Le patient lance sa recherche avec ce code ; elle part aux pharmacies proches.
3. Les pharmacies répondent pendant 30 minutes.
4. Sans aucune réponse, la recherche est recréditée et peut être relancée avec le même code.

## Pharmacie · codes (droit `codes`)

Base : `/api/v1/pharmacy`.

| Appel | Corps |
|---|---|
| `GET codes` | Codes remis, 15 par page. `state` : `unused`, `searching`, `used`, `expired` |
| `POST codes` | Nouveau code au comptoir, à afficher en grand et en QR code |
| `POST codes/lookup` | `client` : téléphone ou identifiant `RP-48213`. Renvoie l'identité à vérifier |
| `POST codes/send` | `client` : envoie le code dans l'application du patient |

Chaque `POST codes` crée un code valable aussitôt : l'appeler à l'ouverture de l'écran et au bouton « Nouveau code ». `lookup` et `send` sont limités ensemble à 60 appels par heure et par pharmacie. L'envoi d'un code par SMS, présent sur la maquette mobile, n'existe pas (RO-34).

## Patient

Base : `/api/v1/client`.

| Appel | Corps |
|---|---|
| `POST codes/check` | `code`. Renvoie la pharmacie, l'expiration, `cost`, `wallet` et les rayons |
| `GET products?q=amox` | Suggestions ; un nom absent de la liste peut être recherché |
| `POST searches` | Voir ci-dessous |
| `GET searches` | Filtre `tab` : `waiting`, `answered`, `ended` |
| `GET searches/{ref}` | Détail et réponses. À rappeler toutes les 5 à 10 secondes pendant l'attente |
| `POST searches/{ref}/stop` | `reason` : `satisfait`, `non_satisfait`, `erreur` |
| `POST searches/{ref}/relaunch` | `radius_km` (facultatif), si `can_relaunch` vaut `true` |
| `POST searches/{ref}/feedback` | `found` : « Avez-vous trouvé vos produits ? » |
| `GET notifications` | `type` : `search.code`, `search.answered`, `search.no_answer`. Push et autres types : [notifications](api-notifications.md) |
| `POST notifications/read` | `id`, ou rien pour tout marquer comme lu |

`codes/check` et `POST searches` sont limités ensemble à 10 appels par minute.

### Lancer une recherche

En JSON, ou en `multipart/form-data` avec une photo.

| Champ | Règle |
|---|---|
| `code`, `lat`, `lng` | Obligatoires. Pour une adresse enregistrée, envoyer ses coordonnées |
| `mode` | `ordonnance`, `photo` ou `liste` |
| `photo` | Obligatoire sauf en mode `liste`. JPG, PNG ou WebP, 5 Mo et 4 100 pixels de côté au plus |
| `products` | Mode `liste` : `[{ "n": "Coartem 80/480", "q": 1 }]`, 20 au plus, `q` facultatif |
| `zone_label` | Texte affiché, montré aussi aux pharmacies : « Domicile · Yopougon » |
| `radius_km` | 3 par défaut, 10 au plus |
| `coverage`, `organisme_id` | `assurance` ou `bon`, avec l'organisme |
| `voucher_number`, `voucher_expires_on`, `voucher_photo` | Pour un `bon` ; seul le numéro est obligatoire |

Les réponses sont classées par disponibilité puis par distance. Les prix n'y figurent pas : ils servent à la réservation.

## Pharmacie · requêtes (droit `reply`)

| Appel | Corps |
|---|---|
| `GET requests` | Filtre `tab` : `pending` (par défaut), `answered`, `ended`. `pending_count` à côté de `data` |
| `GET requests/{id}` | Marque la requête comme vue |
| `POST requests/{id}/answer` | `lines` ; une liste vide signifie « Indisponible » |
| `POST requests/{id}/ignore` | |

```json
{ "lines": [
  { "n": "Amoxicilline 500 mg", "q": 1, "available": true, "unit_price": 3200 },
  { "n": "Paracétamol 1 g", "q": 2, "available": false, "equivalent": "Efferalgan 1 g" }
] }
```

- `kind` (`all`, `partial`, `none`) et `total` sont calculés par l'API. Une réponse ne se modifie plus.
- En mode `liste`, seuls les produits demandés sont acceptés ; ceux qui ne sont pas envoyés sont indisponibles.
- Ni l'identité du patient ni sa position ne sont transmises. `photo_url` devient `null` à la fin de la recherche.

## Règles

- **Destinataires** : pharmacies actives et disponibles dans le rayon, sauf celle qui a remis le code. Avec une prise en charge, seulement celles qui acceptent l'organisme. Les horaires ne sont pas pris en compte : seul l'interrupteur « Disponible » compte.
- **Coût** : 100 F pris sur le porte-monnaie, gratuit avec un abonnement. Rien n'est débité si aucune pharmacie ne peut être sollicitée.
- **Code** : réservé au premier patient qui l'utilise, une recherche à la fois, fini dès la première réponse, même « Indisponible ».
- **Recrédit** : automatique à la fin du délai, si personne n'a répondu. Pas de recrédit si le patient arrête lui-même.
- **Série de requêtes sans réponse** (`unanswered_streak`) : +1 si la pharmacie ignore ou laisse expirer, 0 dès qu'elle répond, inchangée si le patient arrête.
- **Photos** : position GPS retirée à l'envoi. Supprimées à la fin de la recherche ; sans réponse, gardées pour une relance jusqu'à la fin du code.

Prix, rayons et délais : `config/rapidpharma.php`, remplacés par `settings` (`search_price`, `search_params`).

## Erreurs

| HTTP | `error` | Cas |
|---|---|---|
| 402 | `wallet_insufficient` | Solde insuffisant, voir `amount` et `wallet` |
| 403 | `pharmacy_inactive` | Pharmacie suspendue ou fermée |
| 404 | `client_not_found` | Aucun compte pour ce numéro ou cet identifiant |
| 409 | `search_running` | Recherche déjà en cours avec ce code, voir `search` |
| 409 | `search_ended`, `not_relaunchable`, `no_response` | Action impossible dans cet état |
| 409 | `request_handled`, `request_closed` | Requête déjà traitée, ou délai passé |
| 422 | `code_invalid`, `code_used`, `code_expired` | |
| 422 | `no_pharmacy` | Aucune pharmacie dans la zone, voir `radius_max` |

## Tâche planifiée

`searches:close` tourne chaque minute : clôtures, recrédits et suppression des ordonnances. En production, `* * * * * php artisan schedule:run` ; en local, `php artisan schedule:work`.

## Essai en local

`php artisan db:seed` crée une patiente avec 1 000 F (`0708123456`), la pharmacie qui remet le code (`0758171619`) et une pharmacie voisine qui répond (`0172305514`). Position : `5.3964, -3.9892`.
