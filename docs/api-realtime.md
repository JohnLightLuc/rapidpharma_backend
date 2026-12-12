# Temps réel des discussions

Les discussions patient ↔ pharmacie se mettent à jour en temps réel par WebSocket (Laravel Reverb, protocole Pusher).
Le temps réel ne transporte pas les messages : il prévient qu'une discussion a changé, et l'application la relit
(`GET conversations/{id}`), avec les règles d'accès, les liens signés des photos et le marquage « lu » habituels.

Sans connexion temps réel (serveur coupé, réseau qui bloque les WebSocket, `enabled: false`), les applications relisent
la discussion ouverte toutes les 10 s, comme avant.

## 1. Où se connecter

`GET /api/v1/realtime` (public)

```json
{ "data": { "enabled": true, "url": "wss://api.exemple.ci/app/CLE_PUBLIQUE" } }
```

`enabled: false` et `url: null` : pas de temps réel, relecture toutes les 10 s.

Connecté, `GET /api/v1/client/realtime` ou `GET /api/v1/pharmacy/realtime` (droit `chat`) donne en plus `inbox`, le
canal de la liste des discussions du compte : `private-client.RP-10001` ou `private-pharmacy.OFF-0141`.

## 2. Connexion

WebSocket sur `{url}?protocol=7&client=rapidpharma&version=1.0`. Le serveur répond par
`pusher:connection_established`, dont `data` (JSON en texte) contient `socket_id` et `activity_timeout` (secondes).
Sans message pendant ce délai, l'application envoie `{"event":"pusher:ping","data":{}}` ; elle répond
`{"event":"pusher:pong","data":{}}` à un `pusher:ping` du serveur.

## 3. Abonnement

Canaux :

- `private-conversation.{id}` : l'écran d'une discussion, pour le patient de la discussion et les membres de sa pharmacie ;
- `inbox` (ci-dessus) : la liste des discussions du compte, pour savoir qu'une discussion a bougé sans l'ouvrir
  (nouvelle discussion, message, clôture), et mettre à jour les non-lus.

Autorisation avec le jeton de l'application :

- patient : `POST /api/v1/client/realtime/auth`
- pharmacie (droit `chat`) : `POST /api/v1/pharmacy/realtime/auth`

Corps : `{"socket_id": "123.456", "channel_name": "private-conversation.12"}` → `{"auth": "CLE:signature"}`.
Refus (`403 channel_forbidden`) si la discussion ou la liste n'est pas celle du compte.

Puis : `{"event":"pusher:subscribe","data":{"channel":"private-conversation.12","auth":"CLE:signature"}}`.
Le serveur confirme par `pusher_internal:subscription_succeeded`.

## 4. Événement

`conversation.changed` sur le canal de la discussion et sur la liste de chaque côté, `data` (JSON en texte) :

```json
{ "conversation": 12, "reason": "message" }
```

| `reason` | Quand |
|---|---|
| `message` | Nouveau message, du patient ou de la pharmacie |
| `closed` | La pharmacie a clôturé la discussion |
| `reopened` | La pharmacie l'a rouverte |

L'événement part une fois la modification enregistrée. L'appareil qui a fait l'action ne le reçoit pas s'il envoie
son `socket_id` dans l'en-tête `X-Socket-ID` de ses appels à l'API : il a déjà la réponse. Si le serveur temps réel est injoignable, l'action réussit
quand même (l'erreur est seulement journalisée).

## 5. « En train d'écrire »

Passe directement d'un appareil à l'autre, sans l'API ni la base : sur le canal de la discussion, une fois abonné,

```json
{ "event": "client-typing", "channel": "private-conversation.12", "data": { "from": "pharmacy" } }
```

`from` : `client` ou `pharmacy`. Reverb le relaie aux autres abonnés du canal, jamais à l'expéditeur, et seulement si
l'expéditeur est abonné (`accept_client_events_from: members`). L'application l'envoie au plus toutes les 3 s pendant la
saisie ; l'autre affiche « … écrit » jusqu'à 6 s après le dernier, ou jusqu'à l'arrivée du message.

## Configuration (Coolify)

| Variable | Valeur |
|---|---|
| `BROADCAST_CONNECTION` | `reverb` pour activer ; `log` ou `null` sinon |
| `REVERB_APP_ID` | `rapidpharma` |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Chaînes aléatoires, générées une fois (`openssl rand -hex 16`) ; le secret ne quitte pas le serveur |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `127.0.0.1`, `8080`, `http` : Laravel publie vers Reverb dans le conteneur |
| `REALTIME_URL` | Facultatif : adresse publique, par défaut `APP_URL` en `wss://` |

Le conteneur lance `reverb:start` sur `127.0.0.1:8080` (`docker/start.sh`) et nginx relaie `/app/` vers lui avec
l'en-tête `Upgrade` (`docker/nginx.conf`) : aucun port supplémentaire à ouvrir dans Coolify.
