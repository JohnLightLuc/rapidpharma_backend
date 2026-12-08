# API · Connexion d'un membre de pharmacie

Base : `/api/v1/pharmacy`. Même compte pour l'application mobile et le web. Après connexion : en-tête `Authorization: Bearer <token>`.

| Appel | Corps |
|---|---|
| `POST auth/code` | `phone` **ou** `email` |
| `POST auth/verify` | Le même identifiant, `code`, `device` (`web` ou `mobile`, par défaut `mobile`) |
| `GET me` | |
| `POST auth/logout` | |

`auth/code` répond `{ "data": { "expires_in": 600, "resend_in": 42 } }`, que le compte existe ou non.

`auth/verify` :

```json
{ "data": { "token": "1|…", "member": { "id": 2, "name": "Yao Serge", "phone": "0544120987", "email": null, "role": "assistant", "rights": ["home", "reply", "codes"], "pharmacy": { "code": "OFF-0102", "name": "Pharmacie Les Flamboyants", "status": "active", "review_note": null, "available": true } } } }
```

`me` renvoie l'objet `member` dans `data`.

- `rights` contient les écrans autorisés (`config/rights.php`). Le titulaire les a tous.
- Si `pharmacy.status` vaut `pending`, `more` ou `rejected`, afficher le suivi de l'inscription, avec le motif `review_note`.
- Connexions et déconnexions sont inscrites au journal d'activité, avec l'appareil.

Les erreurs et les règles des codes sont celles de la [connexion du patient](api-connexion-patient.md), avec en plus 403 `account_disabled` : accès désactivé par le titulaire.

## Appels depuis le serveur du web pharmacie

Le serveur web doit transmettre l'IP du visiteur dans `X-Forwarded-For`, et son adresse doit figurer dans `TRUSTED_PROXIES` côté API. Sinon, toutes les pharmacies partagent la même limite d'appels.

## Essai en local

`php artisan db:seed` crée une pharmacie de démonstration : titulaire `0758171619`, assistant `0544120987`.
