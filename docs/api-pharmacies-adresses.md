# API · Pharmacies et adresses du patient

Base : `/api/v1/client`.

## Pharmacies (gratuit)

| Appel | Contenu |
|---|---|
| `GET pharmacies` | Liste ou carte, pharmacies actives seulement |
| `GET pharmacies/{code}` | Fiche, avec en plus `hours`, `services`, `organismes` et `organismes_updated_at` |

| Filtre de la liste | Règle |
|---|---|
| `lat`, `lng` | Tri par distance et `distance_km`. Sans position, tri par nom. Acceptés aussi sur la fiche |
| `radius_km` | 50 au plus, avec une position |
| `q` | Mots du nom, de la ville, de la commune, du quartier, de l'adresse ou du repère ; tous doivent être trouvés |
| `garde=1` | De garde en ce moment |
| `organismes[]=3` | Accepte au moins un de ces organismes |
| `page`, `per_page` | 30 par page, 100 au plus (pour la carte) |

- `garde_until` : fin de la garde en cours, ou `null`. Seuls les plannings publiés comptent.
- `opening` : `is_open`, `closes_at`, `opens_at`. Une pharmacie de garde est ouverte jour et nuit. `is_open` vaut `null` si la pharmacie n'a pas renseigné ses horaires.
- `accepts_mine` : assurances du patient acceptées par la pharmacie.
- `garde_planning.published_at`, à côté de `data` : `null` si le planning du mois n'est pas publié.

Les distances sont à vol d'oiseau.

## Adresses

| Appel | Corps |
|---|---|
| `GET me/addresses` | |
| `POST me/addresses` | Voir ci-dessous |
| `PUT me/addresses/{id}` | Adresse complète : un champ absent est effacé, la position aussi |
| `POST me/addresses/{id}/default` | |
| `DELETE me/addresses/{id}` | |

Toutes ces routes renvoient la liste à jour, l'adresse par défaut en premier.

| Champ | Règle |
|---|---|
| `type` | `domicile`, `travail` ou `autre` |
| `label` | Obligatoire pour `autre`, ignoré sinon |
| `line`, `commune` | Obligatoires |
| `info` | Facultatif |
| `lat`, `lng` | Facultatifs, toujours ensemble |
| `is_default` | Facultatif |

- Il y a toujours une seule adresse par défaut. Si elle est supprimée, le domicile prend la suite, sinon la première adresse.
- Une adresse sans position ne peut pas servir de zone de recherche : l'application doit envoyer les coordonnées (GPS ou point sur la carte).
- 20 adresses au plus : 409 `too_many_addresses`.
