# API · Support

Un ticket est ouvert par un patient ou une pharmacie. Les tickets d'une pharmacie sont communs à toute son équipe, même avant la validation du dossier.

## Patient et pharmacie

Bases : `/api/v1/client` et `/api/v1/pharmacy`, mêmes appels.

| Appel | Corps | Erreurs |
|---|---|---|
| `GET tickets` | Par 20, les derniers modifiés d'abord | |
| `POST tickets` | `category`, `subject`, `body`, `linked_ref` facultatif. 10 par jour et par compte | 422 `linked_ref_unknown`, 422 `search_required` |
| `GET tickets/{ref}` | Avec les messages | |
| `POST tickets/{ref}/messages` | `body` | 409 `ticket_closed` |
| `GET notifications`, `POST notifications/read` | `id`, ou rien pour tout marquer comme lu | |

- `category` : `recredit` (patient, avec la recherche dans `linked_ref`), `signalement`, `paiement`, `technique`, `box`, `autre`.
- `linked_ref` : pour un patient, sa recherche, son paiement ou le code d'une box ; pour une pharmacie, sa box ou une requête reçue.
- `status` : `new`, `in_progress`, `waiting` (le support attend une réponse), `solved`, `closed`. Écrire dans un ticket résolu le remet en cours.
- Le demandeur ne voit ni les notes internes, ni les événements, ni le nom des administrateurs.
- Notifications : `ticket.reply`, `ticket.recredit`, `ticket.closed`, avec `ticket` (la référence).

## Back office

Base : `/api/v1/admin`. Module `tickets`.

| Appel | Corps |
|---|---|
| `GET tickets` | `status`, `origin` (`client`, `pharmacy`), `mine`, `q`. Sans `status` : tous sauf clôturés. `counts` à côté de `data` |
| `GET tickets/options` | Listes des formulaires et administrateurs assignables |
| `GET tickets/{ref}` | Fil complet : `requester`, `admin`, `note`, `system` |
| `POST tickets/{ref}/take` | S'assigner le ticket |
| `PATCH tickets/{ref}` | `assigned_to` (ou `null`), `status` (sauf `closed`), `priority` (`haute`, `normale`, `basse`) |
| `POST tickets/{ref}/messages` | `body`, `internal` obligatoire : `true` pour une note |
| `POST tickets/{ref}/recredit` | Voir ci-dessous. 409 `recredit_refused` |
| `POST tickets/{ref}/close` | `reason` (`Résolu`, `Recrédit effectué`, `Sans suite`, `Doublon`), `message` facultatif |
| `POST tickets/{ref}/reopen` | |

- Une réponse publique passe le ticket en `waiting` et prévient le demandeur.
- Un ticket ne s'assigne qu'à un administrateur actif qui peut modifier les tickets ; sinon 422 `not_assignable`.
- **Recrédit** : une recherche payée sans aucune réponse est recréditée automatiquement. Le support peut recréditer, une seule fois, une recherche payée et terminée dont toutes les réponses sont négatives.
