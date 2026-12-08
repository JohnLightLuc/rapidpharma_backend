# API · Profil du patient

Base : `/api/v1/client`, avec le jeton du patient. Toutes ces routes, sauf l'ajout d'un organisme, renvoient le patient complet dans `data`.

| Écran | Appel | Corps |
|---|---|---|
| 50 Compte | `GET me` | |
| 54 Informations personnelles | `PATCH me` | Champs à modifier : `nom`, `prenoms`, `email`, `birth_date`, `blood_group` |
| 50 Compte, notifications | `PATCH me` | `notify_searches`, `notify_health`, `notify_subscription` (booléens) |
| 05 et 54, photo | `POST me/avatar` | Fichier `avatar` en `multipart/form-data` : JPG, PNG ou WebP, 5 Mo et 4100 px de côté au plus |
| Retirer la photo | `DELETE me/avatar` | |
| 06 Assurance, liste | `GET /api/v1/organismes` | |
| 06 Assurance, « Terminer » | `PUT me/organismes` | `organismes` : liste complète des `id` choisis, `[]` pour tout retirer |
| 06 Assurance, « Ajouter à ma liste » | `POST me/organismes` | `name` |

```json
{ "data": { "id": "RP-48213", "phone": "0708123456", "nom": "Kouadio", "prenoms": "Aya", "email": null, "birth_date": "1994-05-12", "blood_group": "O+", "wallet": 0, "avatar_url": "https://…", "notify_searches": true, "notify_health": true, "notify_subscription": true, "organismes": [{ "id": 3, "name": "MUGEFCI", "sigle": null, "type": "mutuelle" }] } }
```

- À l'inscription, la photo s'envoie juste après `auth/register`, avec le jeton reçu.
- `avatar_url` est une adresse temporaire (1 à 2 h). Ne pas la conserver : relire `me`.
- La liste des organismes est complète : filtrer dans l'application pendant la saisie. `type` vaut `assurance`, `mutuelle`, `gestionnaire` ou `bon`.
- `POST me/organismes` renvoie l'organisme (201 s'il est nouveau, 200 s'il existait) et l'ajoute aux assurances du patient. 10 appels par jour au plus.
- Le groupe sanguin s'écrit avec le tiret du clavier (`O-`), pas avec le signe « − » affiché dans la maquette.

Erreurs propres à ces routes (422) : `organisme_unavailable` (organisme rejeté par RapidPharma), `image_unreadable`.
