# API · Données publiques (landing page, applications)

Appels sans compte, sous `/api/v1/public`. Aucune donnée personnelle : seulement ce qu'une pharmacie affiche sur sa devanture.

Limite : 120 appels par minute et par adresse IP (limiteur `public`, à la place de la limite générale). La landing page met les réponses en cache, mais tous ses visiteurs partagent son adresse IP.

| Appel | Réponse |
|---|---|
| `GET public/pricing` | Tarifs en vigueur, réglés dans le back office (module `tarifs`) |
| `GET public/garde` | Pharmacies de garde en ce moment, d'un planning publié |
| `GET public/boxes` | Box de collecte en service |
| `GET public/company` | Coordonnées de l'entreprise, liens des stores et des textes légaux, version des CGU |
| `POST public/contact` | Message du formulaire de contact. Réservé à la landing page |

## Tarifs

```json
{"data": {
  "search_price": 100,
  "reservation": {"enabled": true, "fee": 100, "pharmacy_share": 30, "hold_hours": 4},
  "plans": [{"key": "mensuel", "label": "Mensuel", "price": 500, "months": 1, "services": ["Recherches illimitées", "Discussion avec un pharmacien"]}]
}}
```

Montants en FCFA. `services` : libellés de `config('rapidpharma.plan_services')`.

## Pharmacies de garde et box

Paramètres facultatifs, communs aux deux appels :

| Paramètre | Rôle |
|---|---|
| `lat`, `lng` | Position en Côte d'Ivoire : tri par distance, `distance_km` renseigné |
| `q` | Mots cherchés dans le nom, la ville, la commune, le quartier, l'adresse ou le repère |

Sans position, le tri se fait par commune puis par nom. 20 résultats au plus.

```json
{"data": [{
  "name": "Pharmacie Les Flamboyants", "ville": "Abidjan", "commune": "Cocody", "quartier": "Angré 8e tranche",
  "address": null, "landmark": null, "phone": "27 22 00 00 00", "lat": 5.3964, "lng": -3.9892, "distance_km": 0.7,
  "garde_until": "2026-12-14T08:00:00+00:00"
}], "published_at": "2026-11-30T09:00:00+00:00"}
```

`published_at` : publication du planning du mois. Les box renvoient `code`, `full`, `description` et `pharmacy` (mêmes champs, sans `garde_until`). Le QR code n'est jamais donné : il est collé sur la box et prouve que le patient est sur place.

## Entreprise

`GET public/company`, à lire au démarrage des applications (écrans « Contact », « À propos », « CGU »). Réglé dans le back office : voir [informations de l'entreprise](api-back-office.md#informations-de-lentreprise-module-params).

```json
{"data": {
  "name": "RapidPharma",
  "company": {"legal_name": "SKATCHI SARL", "rccm": null, "address": "Abidjan, Côte d'Ivoire"},
  "contact": {"email": "contact@rapidpharma.ci", "phone": "+225 07 00 00 00 00", "whatsapp": "+2250700000000", "hours": "Lun–Sam, 8h–20h"},
  "social": {"facebook": "https://facebook.com/…", "instagram": null, "linkedin": null},
  "apps": {"client": {"ios": null, "android": "https://play.google.com/…"}, "pharmacy": {"ios": null, "android": null}},
  "legal": {
    "terms_url": "https://rapid-pharma.adjemin.com/mentions-legales#cgu",
    "privacy_url": "https://rapid-pharma.adjemin.com/mentions-legales#confidentialite",
    "legal_url": "https://rapid-pharma.adjemin.com/mentions-legales",
    "terms_version": "2026-12-01"
  }
}}
```

- Un champ non renseigné vaut `null` : l'application masque la ligne.
- Les textes légaux restent sur la landing page ; l'application ouvre les liens dans une vue web.
- `terms_version` : date des CGU en vigueur. L'application garde la version acceptée ; si elle diffère, elle affiche de nouveau les CGU à accepter.

## Message de contact

En-tête `X-Landing-Key` : la clé `LANDING_API_KEY`, la même dans le backend et la landing page. Absente ou fausse : 403 `landing_key`. La landing a déjà filtré les robots (pot de miel, délai, Turnstile).

| Champ | Règle |
|---|---|
| `name` | 2 à 120 caractères |
| `contact` | Téléphone ou e-mail, 120 caractères au plus |
| `profile` | Facultatif : `patient`, `pharmacie`, `partenaire`, `autre` |
| `message` | 10 à 3 000 caractères |

Réponse 201 : `{"data": {"ref": "CT-2612-04821"}}`. Le message se traite dans le back office : voir [support](api-support.md#messages-du-site-landing-page).
