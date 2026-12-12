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

## 2. Connexion

WebSocket sur `{url}?protocol=7&client=rapidpharma&version=1.0`. Le serveur répond par
`pusher:connection_established`, dont `data` (JSON en texte) contient `socket_id` et `activity_timeout` (secondes).
Sans message pendant ce délai, l'application envoie `{"event":"pusher:ping","data":{}}` ; elle répond
`{"event":"pusher:pong","data":{}}` à un `pusher:ping` du serveur.

## 3. Abonnement à une discussion

Canal : `private-conversation.{id}`. Autorisation avec le jeton de l'application :

- patient : `POST /api/v1/client/realtime/auth`
- pharmacie (droit `chat`) : `POST /api/v1/pharmacy/realtime/auth`

Corps : `{"socket_id": "123.456", "channel_name": "private-conversation.12"}` → `{"auth": "CLE:signature"}`.
Refus (`403 channel_forbidden`) si la discussion n'est pas celle du patient ou de la pharmacie du membre.

Puis : `{"event":"pusher:subscribe","data":{"channel":"private-conversation.12","auth":"CLE:signature"}}`.
Le serveur confirme par `pusher_internal:subscription_succeeded`.

## 4. Événement

`conversation.changed` sur le canal, `data` (JSON en texte) :

```json
{ "conversation": 12, "reason": "message" }
```

| `reason` | Quand |
|---|---|
| `message` | Nouveau message, du patient ou de la pharmacie |
| `read` | L'autre partie a lu les messages |
| `closed` | La pharmacie a clôturé la discussion |
| `reopened` | La pharmacie l'a rouverte |

L'événement part une fois la modification enregistrée. Si le serveur temps réel est injoignable, l'action réussit
quand même (l'erreur est seulement journalisée).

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
