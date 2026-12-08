# API · Équipe, profil et garde d'une pharmacie

Base : `/api/v1/pharmacy`, avec le jeton d'un membre. Ces routes exigent une pharmacie validée.

| Appel | Accès | Corps |
|---|---|---|
| `GET profile` | Tous les membres | |
| `PATCH profile` | Droit `agr` | Champs à modifier, voir ci-dessous |
| `PUT availability` | Tous les membres | `available` : `true` ou `false` |
| `GET garde` | Tous les membres | Filtre `month` (`2026-12`), par défaut le mois en cours |
| `PUT profile/organismes/{id}` | Droit `agr` | Ajoute un organisme de la liste commune (`GET /api/v1/organismes`) |
| `POST profile/organismes` | Droit `agr` | `name`, `type` (`assurance` par défaut, `mutuelle`, `gestionnaire`, `bon`) : organisme absent de la liste, 10 appels par jour et par membre |
| `DELETE profile/organismes/{id}` | Droit `agr` | |
| `POST profile/organismes/confirm` | Droit `agr` | Confirmation trimestrielle |
| `GET team` | Droit `team` | |
| `POST team` | Titulaire | `name`, `phone`, `rights`, `email` (facultatif) |
| `PATCH team/{id}` | Titulaire | Les mêmes champs et `active`, tous facultatifs |
| `DELETE team/{id}` | Titulaire | |

## Profil

Les appels sur `profile` renvoient le profil complet.

- `hours` : les sept jours, de `lun` à `dim`. `null` = fermé. L'envoi remplace toute la semaine. La ligne « Lundi – vendredi » de la maquette s'envoie en cinq jours identiques.

  ```json
  { "hours": { "lun": { "open": "07:30", "close": "20:00" }, "mar": "…", "dim": null } }
  ```

- `services` : la réponse donne tous les services (`key`, `label`, `active`) ; `PATCH` attend la liste des clés actives. Liste dans `config/rapidpharma.php`.
- Contacts : `phone`, `mobile`, `email`, `address`, `landmark` (repères). `lat` et `lng` vont ensemble.
- Le nom, le numéro d'autorisation, la ville, la commune et le quartier ne se modifient pas ici.
- `organismes[].is_new` : afficher l'étiquette « NOUVEAU ».
- `organismes_to_confirm` : afficher « Confirmez vos agréments ce trimestre ».

## Garde

`current` et `next` (ou `null`), `shifts` du mois, `published_at` (ou `null` si le planning du mois n'est pas publié). Les plannings en brouillon ne sont jamais renvoyés : l'état « Prévue · planning non publié » de la maquette n'est donc pas utilisé.

## Équipe

- `rights`, à côté de `data`, donne les droits et leurs libellés.
- Un nouveau membre se connecte avec son numéro ; il n'y a pas d'invitation à accepter.
- Les droits et la désactivation s'appliquent dès l'appel suivant.
- Remplacer le numéro ou l'e-mail d'un membre ferme ses connexions.
- Un membre retiré perd son accès. Son numéro est libéré et son nom reste dans l'historique.

## Erreurs

| HTTP | `error` | Cas |
|---|---|---|
| 403 | `pharmacy_not_validated` | Dossier non validé, voir `status` |
| 403 | `right_missing` | Droit absent, voir `right` |
| 403 | `titulaire_only` | Action réservée au titulaire |
| 404 | | Membre d'une autre pharmacie, organisme retiré de la liste |
| 422 | `titulaire_locked` | Le compte du titulaire ne se modifie pas ici |
| 422 | `organisme_unavailable` | Organisme refusé par RapidPharma |
