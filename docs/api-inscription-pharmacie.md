# API · Inscription d'une pharmacie

Base : `/api/v1/pharmacy`.

| Étape | Appel | Corps |
|---|---|---|
| Listes des villes et communes | `GET signup/options` | |
| Vérifier le numéro du titulaire | `POST signup/code` | `phone` |
| | `POST signup/verify` | `phone`, `code` |
| Envoyer le dossier | `POST signup` | Voir ci-dessous, en `multipart/form-data` |
| Suivre le dossier (avec jeton) | `GET application` | |
| Compléter le dossier (avec jeton) | `POST application` | Champs et pièces à corriger, en `multipart/form-data` |

**La maquette n'a pas d'écran pour le code SMS** : l'ajouter après l'étape 2 (titulaire). `signup/verify` renvoie un `signup_token` valable 2 heures.

## Envoi du dossier

Les trois étapes sont gardées dans l'application et envoyées en une fois.

| Champ | Règle |
|---|---|
| `signup_token` | Obligatoire. Le numéro vérifié devient l'identifiant du titulaire |
| `name`, `agrement`, `quartier`, `email` | Obligatoires |
| `ville` | Obligatoire, dans la liste |
| `commune` | Obligatoire à Abidjan, ignorée ailleurs |
| `address` | Facultatif : adresse et repères |
| `phone` | Téléphone de la pharmacie, fixe ou mobile |
| `lat`, `lng` | Obligatoires, en Côte d'Ivoire. L'application lit elle-même les liens Google Maps |
| `titulaire`, `titulaire_ordre` | Obligatoires |
| `titulaire_email` | Facultatif, unique : il permet aussi de se connecter |
| `autorisation`, `carte_ordre` | PDF, JPG ou PNG, 5 Mo au plus |
| `facade` | JPG ou PNG, 5 Mo au plus |
| `terms` | `1` : attestation et conditions acceptées |
| `device` | `web` ou `mobile` (par défaut) |

Réponse 201 : `token` et `member`, comme après une [connexion](api-connexion-pharmacie.md). Aller directement à l'écran de suivi.

## Suivi

`GET application` renvoie les informations du dossier, avec :

- `code` : numéro de dossier (`OFF-0187`), `submitted_at`, `validated_at` ;
- `status` : `pending` (en vérification), `more` (complément demandé), `active` (validé), `rejected` (refusé) ;
- `review_note` : motif donné par RapidPharma ;
- `documents` : `type` et `check` (`pending`, `ok`, `ko`) de chaque pièce.

## Complément

Possible pour le titulaire, seulement si `status` vaut `more`. N'envoyer que ce qui change ; toute pièce `ko` doit être remplacée. Pour changer de commune, envoyer aussi `ville`. Le dossier repasse en `pending`.

## Erreurs

En plus de celles des [codes SMS](api-connexion-patient.md) :

| HTTP | `error` | Cas |
|---|---|---|
| 403 | `titulaire_only` | Un assistant tente de compléter le dossier |
| 409 | `already_registered` | Numéro déjà rattaché à une pharmacie : se connecter |
| 409 | `application_locked` | Aucun complément attendu |
| 413 | | Envoi trop lourd |
| 422 | `documents_missing` | Pièces refusées non remplacées, listées dans `documents` |
| 422 | `nothing_sent` | Aucune modification |

Un numéro d'autorisation n'est bloqué que par une pharmacie déjà validée. Le back office peut donc recevoir deux dossiers en attente avec le même numéro et doit choisir le bon.
