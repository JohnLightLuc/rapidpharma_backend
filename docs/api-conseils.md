# API · Conseils en ligne

Les conseils et astuces des pharmacies se lisent gratuitement. Discuter avec un pharmacien est réservé aux abonnés, toutes formules.

## Patient

Base : `/api/v1/client`.

| Appel | Corps |
|---|---|
| `GET advice/options` | `themes` des articles et `topics` (motifs) des discussions |
| `GET articles` | `type` (`conseil`, `astuce`), `theme`. Par 20 |
| `GET articles/{id}` | Compte une vue |
| `PUT articles/{id}/like`, `DELETE articles/{id}/like` | |
| `POST articles/{id}/share` | Compte un partage |
| `POST articles/{id}/report` | Signale l'article à RapidPharma ; il reste visible jusqu'à la décision |
| `GET conversations` | Par 20, avec `last_message` et `unread` |
| `POST conversations` | `topic`, `body`, facultatifs : `product`, `article_id`, `lat` et `lng`. 10 par jour |
| `GET conversations/{id}` | Voir « Messages » |
| `POST conversations/{id}/messages` | `body`, ou `photo` avec `kind` (`photo`, `ordonnance`), ou les deux |

- La question part à la pharmacie active et disponible la plus proche de la position envoyée, sinon de l'adresse par défaut. Erreurs : 422 `position_missing`, 404 `no_pharmacy`.
- Sans abonnement : 403 `subscription_required` pour écrire. Les anciennes discussions restent lisibles.

`GET /api/v1/articles/{id}`, sans compte, sert aux liens partagés.

## Pharmacie

Base : `/api/v1/pharmacy`.

**Articles**, droit `art` :

| Appel | Corps |
|---|---|
| `GET articles` | `type`. À côté de `data` : `totals` (vues, discussions, cœurs) et `themes`, la liste des thèmes |
| `POST articles`, `PUT articles/{id}` | `type`, `title` (80), facultatifs dans un brouillon : `theme`, `body` (1 200) |
| `POST articles/{id}/cover` | Fichier `photo` |
| `POST articles/{id}/submit` | Envoie le brouillon en relecture. 422 `article_incomplete`, 409 `not_a_draft` |
| `POST articles/{id}/unpublish` | Redevient un brouillon |
| `GET articles/{id}`, `DELETE articles/{id}` | |

États : `draft` → `review` → `published` ; `reported` (signalé, encore visible) ; `removed` (refusé ou retiré). Modifier un article publié le renvoie en relecture : les patients ne le voient plus en attendant. Modifier un article retiré en refait un brouillon.

**Discussions**, droit `chat` :

| Appel | Corps |
|---|---|
| `GET conversations` | `status` : `open` (par défaut) ou `closed`. `unread_count` à côté de `data` |
| `GET conversations/{id}`, `POST conversations/{id}/messages` | Comme pour le patient |
| `POST conversations/{id}/close`, `POST conversations/{id}/reopen` | 409 `conversation_closed` ou `conversation_open` |

La pharmacie voit le numéro masqué du patient, jamais son nom. La clôture supprime les ordonnances échangées ; les autres photos restent.

## Messages

`GET conversations/{id}` renvoie les 100 derniers messages et les marque comme lus. `?after={id}` : seulement les nouveaux, pour actualiser l'écran toutes les quelques secondes. `?before={id}` : les plus anciens. Les adresses des photos sont valables 15 minutes.

## Back office

Base : `/api/v1/admin`. Module `content`.

| Appel | Corps |
|---|---|
| `GET articles` | `status` : `review` (par défaut), `reported`, `published`, `removed`, `all`. Filtres `type`, `theme`, `pharmacy` (code), `q` (titre, auteur, nom de la pharmacie). Par 20 |
| `GET articles/{id}` | |
| `POST articles/{id}/decision` | `decision` (`publish`, `remove`), `reason` pour un retrait, `updated_at` de la version relue |

Articles à relire et signalés : les plus anciens d'abord. Publiés : les derniers publiés d'abord. `counts`, à côté de `data`, donne le total par état, sans tenir compte des filtres. Les brouillons restent privés à la pharmacie.

Si la pharmacie a modifié l'article entre-temps : 409 `article_changed`. Publier un article signalé remet ses signalements à zéro. Le back office n'a pas accès aux discussions.

## Notifications

`conversation.message` (patient et pharmacie, une seule tant que la discussion n'est pas lue, sans le contenu du message), `article.published`, `article.removed` avec le motif.
