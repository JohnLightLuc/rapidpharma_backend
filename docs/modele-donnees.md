# Modèle de données

Seule cette API accède à la base. Les applications mobiles, le web pharmacie, le back office et la landing page passent par ses routes. Les migrations n'existent que dans ce projet, regroupées par domaine.

Trois types de comptes, tous connectés par jeton Sanctum : `clients` (patients), `pharmacy_users` (équipes de pharmacie) et `admins` (RapidPharma, accès par rôle dans `config/roles.php`).

## Décisions validées le 8 décembre 2026

| Sujet | Décision |
|---|---|
| La pharmacie refuse une réservation payée | Les 100 F sont recrédités sur le porte-monnaie |
| Question d'un patient | Envoyée à la pharmacie active et disponible la plus proche |
| Semaine de garde | Par défaut du samedi 8 h au samedi 8 h |
| Code de recherche | Relance possible pendant 24 h, jusqu'à la première réponse |
| Recherche payée sans réponse | Recrédit automatique, une seule fois |
| Recherche avec assurance ou bon | Envoyée aux seules pharmacies qui acceptent l'organisme |
| Suppression du compte patient | Santé et fichiers effacés, le reste rendu anonyme |

## Comptes et pharmacies

```mermaid
erDiagram
    clients ||--o{ client_addresses : "1 par défaut"
    clients ||--o{ client_data_exports : demande
    clients }o--o{ organismes : client_organisme
    clients ||--o{ push_devices : possède
    pharmacies ||--o{ pharmacy_users : équipe
    pharmacies ||--o{ pharmacy_documents : KYC
    pharmacies }o--o{ organismes : organisme_pharmacy
    pharmacies ||--o{ pharmacy_activity : journal
    pharmacy_users ||--o{ pharmacy_user_otps : connexion
    garde_plannings ||--o{ garde_shifts : contient
    pharmacies ||--o{ garde_shifts : "est de garde"
    pharmacy_users ||--o{ push_devices : possède
```

`client_otps` est lié à un téléphone, pas à un client : le compte est créé quand le patient a saisi son profil.

## Recherche, réservation et paiement

```mermaid
erDiagram
    pharmacies ||--o{ search_codes : délivre
    search_codes ||--o{ searches : "relance possible"
    clients ||--o{ searches : lance
    searches ||--o{ search_dispatches : "diffusée à"
    searches ||--o{ search_responses : "1 par pharmacie"
    searches ||--o{ reservations : "1 active"
    searches ||--o| reviews : avis
    search_responses ||--o{ reservations : "offre choisie"
    search_responses ||--o{ payments : "frais de 100 F"
    payments ||--o| reservations : crée
    payments ||--o| subscriptions : crée
    clients ||--o{ payments : règle
    clients ||--o{ wallet_transactions : mouvements
```

## Conseils, box et santé

```mermaid
erDiagram
    pharmacies ||--o{ articles : publie
    articles }o--o{ clients : article_likes
    articles ||--o{ conversations : "peut ouvrir"
    clients ||--o{ conversations : ouvre
    pharmacies ||--o{ conversations : répond
    conversations ||--o{ conversation_messages : contient
    pharmacies ||--o| collection_boxes : héberge
    collection_boxes ||--o{ box_deposits : reçoit
    collection_boxes ||--o{ box_collections : "vidée par"
    box_deposits ||--|{ box_deposit_items : contient
    clients ||--o{ medications : suit
    medications ||--o{ medication_intakes : prises
    clients ||--o{ appointments : planifie
    clients ||--o{ cabinet_items : "boîte à pharmacie"
```

## Back office

```mermaid
erDiagram
    admins ||--o{ admin_otps : connexion
    admins ||--o{ audit_logs : journal
    admins ||--o{ tickets : traite
    tickets ||--o{ ticket_messages : contient
    admins ||--o{ contact_messages : traite
```

Le demandeur d'un ticket est un patient ou une pharmacie (`origin`, `requester_id`).

`contact_messages` (validée le 12 décembre 2026) : messages du formulaire de la landing page, laissés par des visiteurs sans compte. Référence `CT-2612-04821`, nom, contact (téléphone ou e-mail), profil (`patient`, `pharmacie`, `partenaire`, `autre`), message, administrateur chargé, note interne, date de traitement.

Autres tables : `products` (suggestions de la recherche par nom), `settings` (tarifs et paramètres), `notifications`.

## Règles garanties par la base

| Règle | Contrainte |
|---|---|
| Une seule réponse par pharmacie et par recherche | `search_responses` unique (`search_id`, `pharmacy_id`) |
| Une confirmation d'opérateur traitée une seule fois | `payments` unique (`method`, `provider_ref`) |
| Un paiement ne crée qu'une réservation ou un abonnement | `payment_id` unique |
| Un téléphone par membre de pharmacie | `pharmacy_users.phone` unique |
| Une garde par pharmacie et par date de début | `garde_shifts` unique (`pharmacy_id`, `starts_at`) |
| Un membre retiré reste dans l'historique | `pharmacy_users.deleted_at` ; `phone` et `email` vidés |
| Un avis par recherche | `reviews.search_id` unique |
| Une prise enregistrée une seule fois | `medication_intakes` unique (`medication_id`, `scheduled_at`) |
| Un appareil déconnecté ne reçoit plus de push | `push_devices` supprimé avec le jeton d'API |
| Données de santé effacées avec le client | suppression en cascade |

## Règles à garantir dans le code

- **Code de recherche** : `search_codes.used_at` est rempli à la première réponse d'une pharmacie ; avant cela, le code peut servir à relancer pendant 24 h.
- **Une seule réservation active par recherche** (RG-50) : pas d'unicité en base, pour permettre une nouvelle réservation après un refus.
- **Porte-monnaie** : `clients.wallet` et `wallet_transactions` sont toujours modifiés dans la même transaction.
- **Suppression du compte** : la ligne `clients` est anonymisée (`anonymized_at`) car paiements et recherches y restent rattachés ; les données de santé sont, elles, supprimées explicitement.
- **Ordonnances et bons** : fichiers supprimés après la recherche, date dans `searches.media_purged_at`.
- **Téléphones** : normaliser les numéros avant tout enregistrement et toute comparaison, sinon l'unicité ne protège pas.

## États

| Table | États |
|---|---|
| `searches` | `diffusing` → `answered` → `reserved` ; ou `stopped`, `no_answer` → `recredited` |
| `search_dispatches` | `new` → `seen` → `answered` ; ou `ignored`, `expired` |
| `reservations` | `to_confirm` → `to_pickup` → `picked` ; ou `refused`, `expired` |
| `payments` | `pending` → `success` → `refunded` ; ou `failed` |
| `articles` | `draft` → `review` → `published` ; ou `reported`, `removed` |
| `contact_messages` | `new` → `in_progress` → `done` |
| `pharmacies` | `pending` → `active` ; ou `more`, `rejected`, `inactive`, `suspended`, `removed` |
