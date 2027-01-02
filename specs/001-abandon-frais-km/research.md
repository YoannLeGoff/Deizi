# Research: Abandon de frais kilométriques

## 1. Distance routière

- **Decision**: service Itinéraire de la Géoplateforme (IGN), ressource `bdtopo-osrm`, trajet le plus rapide, appelé par le serveur et mis en cache.
- **Rationale**: public, sans clé. Essai du 2027-01-01 entre Pontivy et Vannes : 54,7 km.
- **Piège constaté**: pour une arrivée à Madrid, le service répond sans erreur mais s'arrête à la frontière (777 km). Le point d'arrivée renvoyé doit donc être comparé au point demandé ; au-delà de 2 km d'écart, le résultat est rejeté et le membre saisit la distance.
- **Alternatives considered**: vol d'oiseau corrigé (trop approximatif pour un justificatif) ; service commercial (clé, coût, données transmises).
- **À vérifier**: la limite d'usage propre à l'itinéraire. Une page de l'IGN mentionne 10 requêtes par seconde, sans que l'extrait lu précise pour quelle API. Le calcul reste très en dessous.

## 2. Ville de résidence

- **Decision**: recherche par code postal avec `geo.api.gouv.fr/communes`, qui fournit nom, code INSEE et centre de la commune.
- **Rationale**: règle les homonymes. Essai : le code 56300 renvoie six communes.
- **Alternatives considered**: Nominatim, déjà utilisé pour les dates, moins précis pour distinguer les communes ; texte libre, conservé si le service ne répond pas.

## 3. Lieu de la date et siège

- **Decision**: `app_event_coordinates()`, puis `app_map_coordinates()` sur le lien de la feuille de route ; le siège est placé avec `place-picker.js`.
- **Rationale**: même règle que la carte du rapport logistique.
- **Alternatives considered**: géolocaliser automatiquement le texte du lieu, risque d'erreur silencieuse.

## 4. Stockage

- **Decision**: `data/mileage.json` contient profils, déclarations, barèmes, réglages et cache des distances. L'éligibilité reste sur la date.
- **Rationale**: `users.json` est lu par presque toutes les pages ; y mettre ville et véhicule les exposerait inutilement.
- **Alternatives considered**: un fichier par déclaration, plus complexe à verrouiller et à sauvegarder.

## 5. Calcul exact

- **Decision**: distances en dixièmes de kilomètre, taux en millièmes d'euro, montants en centimes, arrondi au plus proche une seule fois sur le total annuel d'un véhicule. La répartition par trajet attribue les centimes restants aux plus grands restes.
- **Rationale**: évite les erreurs de nombres flottants et garantit que la somme des trajets égale le total.
- **Alternatives considered**: calcul trajet par trajet, faux dès la deuxième tranche à cause du montant fixe.

## 6. Dates proposées au membre

- **Decision**: seules les dates qui concernent le membre (`app_user_concerned_by_event()`) ou auxquelles il a répondu « Présent ».
- **Rationale**: managers et logisticiens voient toutes les dates ; sans ce filtre, « À compléter » listerait celles des autres sections.

## 6 bis. Ouverture progressive

- **Decision**: rôles autorisés à déclarer fixés par une constante du code, et non par un réglage.
- **Rationale**: la matrice des droits doit décrire les contrôles réels ; l'ouverture est une décision ponctuelle.
- **Alternatives considered**: réglage par rôle dans l'administration, superflu pour un seul changement prévu.

## 7. Moment du figement

- **Decision**: copie complète à la transmission. L'acceptation est refusée si le barème ou les réglages ont changé au point d'augmenter le montant ; un écart est signalé dans les autres cas.
- **Rationale**: le membre a renoncé à un montant précis, à une date précise.

## 8. Éligibilité et historique

- **Decision**: changement noté au journal d'audit, sans étiquette « Modifié » ni notification aux membres.
- **Rationale**: 50 dates traitées en lot produiraient autant d'alertes inutiles.

## 9. Purge sans tâche planifiée

- **Decision**: vérification au plus une fois par jour, à l'ouverture d'une page de la fonctionnalité.
- **Rationale**: l'hébergement mutualisé ne garantit pas de tâche planifiée.

## 10. Essais

- **Decision**: fonctions de calcul testées par un script ; parcours essayés sur une copie du projet, avec un dossier `data/` fictif et un autre port.
- **Rationale**: `app_data_path()` vise toujours `data/`, donc un essai sur place modifierait les vraies données.

## 11. Cadre légal

Les règles, sources et niveaux de fiabilité sont dans [spec.md](./spec.md). Le BOFiP et le texte de Légifrance n'ont pas pu être ouverts le 2027-01-01 ; ils doivent être relus avant la livraison du reçu fiscal.
