# Data Model: Abandon de frais kilométriques

## Date de l'agenda (`events.json`)

| Champ | Valeurs | Règle |
|---|---|---|
| `mileage` | absent, `eligible`, `not_eligible` | absent = À décider ; conservé lors des autres modifications |

## `data/mileage.json`

### `profiles` (clé : identifiant du membre)

| Champ | Règle |
|---|---|
| `city` | `name`, `postcode`, `insee` et `coordinates` facultatifs |
| `vehicles[]` | `id`, `label` (marque et modèle, 60 caractères), `type` (`car`, `motorcycle`, `moped`), `power` (1 à 99, absent pour un cyclomoteur), `electric` |

### `scales` (clé : année)

| Champ | Règle |
|---|---|
| `status` | `draft` ou `active` ; actif seulement si le tableau automobile est complet |
| `source`, `published_on`, `applies_to` | obligatoires pour activer |
| `provisional` | vrai quand le dernier barème publié est repris |
| `electric_percent` | entier, facultatif |
| `car` | 5 puissances × 3 tranches ; limites 5 000 et 20 000 km |
| `motorcycle` | 3 puissances × 3 tranches ; limites 3 000 et 6 000 km ; facultatif |
| `moped` | 1 ligne × 3 tranches ; mêmes limites ; facultatif |
| `updated_at`, `updated_by`, `revision` | suivi des modifications |

Chaque case contient `rate` (millièmes d'euro par km) et `fixed` (centimes, 0 hors tranche centrale). Les limites appartiennent à la tranche inférieure.

### `declarations[]`

| Champ | Règle |
|---|---|
| `id`, `user_id`, `year` | couple membre et année unique |
| `status` | `draft`, `submitted`, `returned`, `accepted` ; une valeur inconnue est lue comme `submitted`, donc non modifiable par le membre |
| `revision` | augmente à chaque écriture ; une action sur une version dépassée est refusée |
| `trips` | trajets, clé : identifiant de la date |
| `waiver` | texte, nom, attestations, date et heure de la dernière renonciation |
| `snapshot` | copie figée à la transmission : membre, barème, trajets, totaux |
| `membership` | `unchecked`, `valid`, `invalid` ; `unchecked` dans cette livraison |
| `review` | auteur, date, motif, exemplaire signé reçu, puissance vérifiée |
| `accounted_on` | date de comptabilisation |
| `receipt` | réservé à la seconde livraison |

### Trajet

| Champ | Règle |
|---|---|
| `mode` | `car`, `bus`, `none` ; obligatoire à la transmission |
| `direction` | `round` par défaut, `out`, `back` |
| `vehicle_id`, `mission`, `mission_note` | obligatoires sauf mode `none` |
| `departure` | ville du profil, modifiable |
| `computed`, `corrected` | distance simple en dixièmes de km |
| `reason` | obligatoire si la distance est corrigée, ou au-delà de 1 500 km comptés |
| `excluded` | motif, auteur et date si le contrôleur écarte le trajet |

### `settings`

Siège (libellé et position), dates limites par année, missions proposées, durée de conservation (au moins 6 ans), exigence d'un exemplaire signé, responsable du traitement et contact, conditions d'ouverture (éligibilité, décision, auteur, date).

### `distances`

Cache par couple de positions arrondies, mode de calcul et date. Il ne contient aucun identifiant de membre.

## Changements d'état

| De | Vers | Par | Conditions |
|---|---|---|---|
| — | `draft` | membre | rôle autorisé à déclarer (FR-060), fonctionnalité ouverte, compte non mineur |
| `draft`, `returned` | `submitted` | membre lui-même | délai respecté, prénom, nom, ville, véhicule, barème actif, trajets complets, renonciation |
| `submitted` | `returned` | autre contrôleur | motif |
| `submitted` | `accepted` | autre contrôleur | vérifications confirmées, alertes vues, montant non augmenté, au moins un trajet retenu |

Un administrateur agissant en tant qu'un membre ne peut ni transmettre, ni contrôler la déclaration de ce membre.

## Suppression et conservation

- Suppression du compte : profil et déclarations non acceptées effacés ; déclarations acceptées conservées avec leur copie figée.
- Non acceptées : supprimées à la fin de l'année suivant celle des trajets.
- Acceptées : archivées une fois comptabilisées et finie l'année de leur dernière étape (renonciation, acceptation, comptabilisation), pour ne pas quitter la liste avant d'être traitées ; supprimées à la fin de la durée réglée, comptée depuis l'acceptation (depuis le reçu dans la seconde livraison).
- `purged_on` : jour de la dernière vérification.
