# API · Administrateurs et validation des dossiers

Base : `/api/v1/admin`. Accès par module selon le rôle (`config/roles.php`) : `r` = lecture, `w` = modification.

## Connexion

| Appel | Corps | Réponse |
|---|---|---|
| `POST auth/code` | `email` | `expires_in`, `resend_in` ; identique que le compte existe ou non |
| `POST auth/verify` | `email`, `code` | `token`, `expires_at` (12 h), `admin` |
| `POST auth/invitation` | `token` du lien reçu | `email` : enchaîner avec `auth/code` |
| `GET me` | | L'administrateur et ses accès : `"access": { "dash": "r", "kyc": "w" }` |
| `POST auth/logout` | | 204 |

Un module absent de `access` est interdit : ne pas l'afficher dans le menu. Les règles et erreurs des codes sont celles de la [connexion du patient](api-connexion-patient.md).

L'invitation mène à `BACKOFFICE_URL/invitation/{token}`. Cette page du back office appelle `auth/invitation`.

## Dossiers des pharmacies (module `kyc`)

| Appel | Accès | Corps |
|---|---|---|
| `GET applications` | r | Filtres `status` (`pending` par défaut, `more`, `rejected`, `active`), `q`, `page` |
| `GET applications/{code}` | r | |
| `PUT applications/{code}/documents/{type}` | w | `check` : `ok`, `ko` ou `pending` |
| `POST applications/{code}/decision` | w | `decision` : `approve`, `more` ou `reject` ; `reason`, obligatoire sauf pour `approve` |

- La liste est paginée par 20, les plus anciens d'abord. `counts` donne le nombre de dossiers par statut.
- Le détail ajoute le contact du titulaire, les pièces avec une adresse valable 15 minutes, et `same_agrement` : les autres dossiers portant le même numéro d'autorisation.
- Les pièces ne se vérifient que sur un dossier `pending`. Un dossier est validé seulement si les trois pièces sont `ok`.
- Le motif est visible par la pharmacie. Le titulaire est prévenu par SMS ; `notified: false` signale que le SMS n'est pas parti, mais la décision est enregistrée.
- Un dossier refusé par erreur peut être rouvert avec `more`.

## Administrateurs (module `admins`)

| Appel | Accès | Corps |
|---|---|---|
| `GET admins`, `GET roles` | r | |
| `GET journal` | r | Filtres `q`, `page` (50 par page) |
| `POST admins` | w | `name`, `email`, `role`, `phone` (facultatif) : envoie une invitation valable 48 h |
| `POST admins/{id}/invitation` | w | Renvoie l'invitation ; l'ancien lien ne marche plus |
| `PATCH admins/{id}` | w | `role` et/ou `status` (`active`, `disabled`) |

Désactiver un compte ferme ses connexions et annule son invitation. Un administrateur ne peut pas modifier son propre compte.

## Erreurs

| HTTP | `error` | Cas |
|---|---|---|
| 403 | `role_forbidden`, `account_disabled`, `wrong_account` | Accès refusé |
| 409 | `application_changed` | Le dossier a changé d'état : recharger |
| 409 | `agrement_taken` | Une autre pharmacie est validée avec ce numéro d'autorisation |
| 409 | `invitation_pending`, `not_invited` | Action incompatible avec l'état du compte |
| 422 | `documents_not_checked` | Pièces à vérifier, listées dans `documents` |
| 422 | `invitation_invalid`, `own_account` | |
| 503 | `invitation_not_sent` | Compte créé, e-mail non parti : renvoyer l'invitation |

## Premier compte

```bash
php artisan admin:create "Nom" adresse@exemple.ci
```

En local, `php artisan db:seed` crée `super@example.test` et `support@example.test`. Le code est écrit dans `storage/logs/laravel.log`.
