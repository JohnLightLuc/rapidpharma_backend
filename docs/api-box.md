# API · Box de collecte

Les patients y déposent leurs médicaments périmés. Une pharmacie a au plus une box, à la même adresse qu'elle.

## Patient

Base : `/api/v1/client/health`. Compris dans l'abonnement annuel, comme la boîte à pharmacie ; sinon 403 `subscription_required`.

| Appel | Corps | Erreurs |
|---|---|---|
| `GET boxes/nearest` | `lat` et `lng` facultatifs ; sinon l'adresse par défaut | 422 `position_missing`, 404 `no_box` |
| `POST boxes/scan` | `qr` : contenu du QR code | 404 `box_unknown`, 409 `box_inactive` |
| `POST boxes/deposits` | `qr`, `items` : identifiants de la boîte à pharmacie | Les mêmes, 409 `items_missing`, 422 `item_not_expired` |

- `nearest` ignore les box inactives ou pleines, et celles des pharmacies non actives. Une box pleine accepte quand même un dépôt : le patient est déjà devant.
- Seuls les produits `soon` ou `expired` se déposent. Ils quittent alors la boîte à pharmacie, photo comprise.
- Si un produit est refusé, rien n'est déposé.

## Pharmacie

Base : `/api/v1/pharmacy`. Droit `box`.

| Appel | Réponse |
|---|---|
| `GET box` | La box, ou `data: null` si la pharmacie n'en a pas |
| `GET box/deposits` | Dépôts, par 15. Le numéro du patient est masqué |
| `GET box/collections` | Collectes, par 15 |
| `POST box/collect` | La box a été vidée : niveau à 0. 409 `box_empty` si elle l'était déjà |

`fill` compte les produits déposés (un produit de la boîte à pharmacie = 1, quelle que soit sa quantité). `to_empty` : 85 % ou plus. `deposits_count` : dépôts depuis la dernière collecte. `qr` : contenu du QR code, à dessiner par l'application.

## Back office

Base : `/api/v1/admin`. Module `boxes`, en écriture pour les quatre derniers appels, inscrits au journal.

| Appel | Corps |
|---|---|
| `GET boxes` | Toutes les box, les plus remplies d'abord, avec `counts` |
| `GET boxes/{code}`, `GET boxes/{code}/deposits`, `GET boxes/{code}/collections` | Les dépôts ne désignent pas le patient |
| `POST boxes` | `pharmacy` (code d'une pharmacie active), `description`, `capacity` facultative (40). 409 `box_exists`, 422 `pharmacy_unavailable` |
| `PATCH boxes/{code}` | `status` (`active`, `inactive`), `description`, `capacity` |
| `POST boxes/{code}/photo` | Fichier `photo` |
| `POST boxes/{code}/collect` | |
