# API · Notifications et push

Chaque événement crée une notification dans l'application (`GET notifications`) puis l'envoie en push, par Firebase
Cloud Messaging, à chaque appareil connecté du compte. Les types sont dans `App\Notifications\NotificationType`.

## Patient et pharmacie

Bases : `/api/v1/client` et `/api/v1/pharmacy`, mêmes appels. Pour une pharmacie, tous les membres, même avant la validation.

| Appel | Corps | Effet |
|---|---|---|
| `GET notifications` | `page` | Par 30, les plus récentes d'abord. `unread_count`, `next_page` à côté de `data` |
| `POST notifications/read` | `id`, ou rien pour tout marquer comme lu | 204 |
| `PUT devices` | `token` (jeton Firebase de l'appareil), `platform` : `ios` ou `android`, `sound` et `vibration` facultatifs (booléens, oui par défaut) | 204. À appeler à chaque ouverture de l'application, quand Firebase renouvelle le jeton et quand l'utilisateur change le son ou la vibration |
| `DELETE devices` | `token` | 204. Arrête les push sur cet appareil sans fermer la session |

- L'appareil est lié à la session : `auth/logout` le supprime, et il ne reçoit plus rien.
- Un jeton enregistré par un autre compte passe au nouveau : un téléphone ne reçoit que les push du compte ouvert.
- Un jeton que Firebase ne connaît plus (application désinstallée) est supprimé au premier envoi.
- Patient : `notify_searches`, `notify_health` et `notify_subscription` (`PATCH me`) coupent le push de leurs types,
  pas la notification dans l'application. Les mises de côté, l'argent, les messages et le support passent toujours.

## Push

```json
{
  "notification": { "title": "Produits mis de côté", "body": "Pharmacie du Marché garde vos produits…" },
  "data": { "type": "reservation.confirmed", "notification_id": "9b1d…", "reservation": "12", "search": "RQ-261208-12345" }
}
```

- `data` reprend les clés de la notification, en texte (FCM n'accepte que des chaînes ; une liste est en JSON).
- `notification_id` : à passer à `POST notifications/read` quand l'utilisateur ouvre le push.
- Son RapidPharma : `alert` (Android, `res/raw/alert.mp3`) et `alert.caf` (iOS, dans l'application), sauf si l'appareil a coupé le son.
- Android : priorité haute, icône `ic_stat_notification` en vert RapidPharma. Depuis Android 8, le canal décide du son et
  de la vibration : `pushnotification` (son et vibration), `rp_sound` (son seul), `rp_vibration` (vibration seule),
  `rp_silent`. Les applications créent ces canaux (`PushAlerts` dans `rp_push`).
- iOS : la vibration suit le son et les réglages du téléphone ; elle ne se règle pas dans l'application.
- iOS : priorité 10 ; `request.new` et `reservation.new` sont « time-sensitive » (affichées même en mode concentration).

## Types

| `type` | Pour | Écran ouvert | Clés |
|---|---|---|---|
| `search.code` | Patient | Saisie du code, prérempli | `code`, `expires_at` |
| `search.answered` | Patient | La recherche | `search` |
| `search.no_answer` | Patient | La recherche | `search` |
| `search.recredited` | Patient | Porte-monnaie | `search` |
| `reservation.confirmed` | Patient | La mise de côté | `reservation`, `search`, `expires_at` |
| `reservation.refused` | Patient | La mise de côté | `reservation`, `search` |
| `reservation.picked` | Patient | La mise de côté (avis) | `reservation`, `search` |
| `reservation.expired` | Patient ; membres avec le droit `retrait` | La mise de côté | `reservation`, `search` (patient) |
| `reservation.reminder` | Patient, une heure avant la fin du délai de retrait | La mise de côté | `reservation`, `search`, `expires_at` |
| `wallet.credit` | Patient | Porte-monnaie | `amount` |
| `wallet.recharged` | Patient | Porte-monnaie | `payment`, `amount` |
| `wallet.recharge_failed` | Patient | Porte-monnaie | `payment` |
| `health.intake` | Patient | Santé, médication | `medication`, `scheduled_at` |
| `health.appointment` | Patient | Santé, rendez-vous | `appointment` |
| `health.expiry` | Patient | Santé, boîte | `cabinet_item` |
| `subscription.ending` | Patient | Abonnement | `subscription` |
| `subscription.expired` | Patient, sans abonnement qui prend le relais | Abonnement | `subscription` |
| `data.export_ready` | Patient | Mes données | `export` |
| `data.export_failed` | Patient | Mes données | `export` |
| `request.new` | Membres avec le droit `reply` | La requête | `request` (identifiant de `GET requests/{id}`), `search` |
| `reservation.new` | Membres avec le droit `retrait` | La mise de côté | `reservation` |
| `pharmacy.application` | Titulaire | Suivi du dossier | `decision` : `approve`, `more`, `reject` |
| `pharmacy.status` | Titulaire | Accueil | `status` |
| `garde.planned` | Titulaire | Calendrier de garde | `starts_at` (liste) |
| `garde.removed` | Titulaire, garde retirée d'un planning publié | Calendrier de garde | `starts_at` (liste) |
| `review.new` | Membres avec le droit `retrait` | La mise de côté (avis) | `reservation`, `rating` |
| `article.published` | Membres avec le droit `art` | L'article | `article` |
| `article.removed` | Membres avec le droit `art` | L'article | `article` |
| `box.deposit` | Membres avec le droit `box` (liste seulement, sans push) | La box | `box` (code), `deposit`, `items`, `fill_percent` |
| `box.near_full` | Membres avec le droit `box`, une fois quand le seuil d'alerte (85 %) est atteint | La box | `box`, `fill_percent` |
| `box.full` | Membres avec le droit `box`, quand la box n'est plus proposée aux patients | La box | `box`, `fill_percent` |
| `box.collected` | Les autres membres avec le droit `box` (vidée par un collègue ou par RapidPharma) | La box | `box`, `items` |
| `conversation.message` | Patient ; membres avec le droit `chat` | La discussion | `conversation` |
| `ticket.reply`, `ticket.recredit`, `ticket.closed` | Le demandeur ; toute l'équipe d'une pharmacie | Notifications | `ticket` |

Un type sans push (`box.deposit`) n'apparaît que dans `GET notifications`.

Un type inconnu de l'application ouvre la liste des notifications : un nouveau type peut être ajouté sans casser les
versions déjà installées.

## Configuration

| Variable | Valeur |
|---|---|
| `PUSH_DRIVER` | `fcm` : envoi par Firebase ; `log` : écrits dans les logs (développement) |
| `FIREBASE_CREDENTIALS` | Compte de service du projet Firebase `rapidpharma-d55d4` (Console Firebase > Paramètres du projet > Comptes de service > Générer une clé privée) : contenu JSON, le même encodé en base64, ou chemin du fichier |

Les push partent par la file d'attente (`QUEUE_CONNECTION=database`), une fois la transaction validée : une action
annulée n'envoie rien. Le conteneur lance `queue:work` à côté du planificateur (`docker/start.sh`). Un appareil en
échec passager est retenté seul, jusqu'à trois fois.
