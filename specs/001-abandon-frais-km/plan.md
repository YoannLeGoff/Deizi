# Implementation Plan: Abandon de frais kilométriques

**Branch**: `spec-kit` | **Date**: 2027-01-01 | **Spec**: [spec.md](./spec.md)

## Summary

Un membre prépare une déclaration par année civile à partir des dates éligibles où il était présent, renonce au remboursement, puis un contrôleur accepte ou renvoie. L'application calcule les distances avec deux services publics français et les montants avec le barème saisi par un contrôleur. La première livraison couvre les User Stories 1 à 4 et le récapitulatif ; identité externe, adhésion et reçu fiscal viennent ensuite. Dans un premier temps, seuls les logisticiens et les administrateurs peuvent déclarer, depuis un widget de l'accueil (FR-060 à FR-062).

## Technical Context

**Language/Version**: PHP 8 (8.2.4 en local), JavaScript sans compilation

**Primary Dependencies**: aucune nouvelle bibliothèque ; cURL, déjà requis ; API Découpage administratif et Géoplateforme de l'IGN (voir [research.md](./research.md))

**Storage**: fichiers JSON privés : nouveau `data/mileage.json`, champ `mileage` des dates dans `data/events.json`

**Testing**: script en ligne de commande `tools/mileage-check.php`, `php -l`, `tools/i18n-check.php`, parcours manuels sur une copie aux données fictives

**Target Platform**: hébergement mutualisé Apache ; navigateurs récents, téléphone compris

**Project Type**: application web PHP rendue par le serveur

**Performance Goals**: liste de 50 trajets affichée sans appel externe ; au plus un appel par couple de lieux, puis cache

**Constraints**: services externes facultatifs, délai de 5 s par appel ; montants en centimes entiers ; aucune tâche planifiée requise

**Scale/Scope**: une association, quelques centaines de membres, une déclaration par membre et par an

## Constitution Check

| Principe | Avant recherche | Après conception |
|---|---|---|
| I. Simplicité d'hébergement | Conforme | Conforme : services externes facultatifs, saisie manuelle en secours |
| II. Données privées | Conforme | Conforme : fichier séparé, purge, aucune identité transmise |
| III. Droits serveur | Conforme | Conforme : contrôles décrits dans [contracts/pages.md](./contracts/pages.md) |
| IV. Traçabilité | Conforme | Conforme : nouveau type d'entrée, sans ville ni montant détaillé |
| V. Toutes les langues | Conforme | Conforme : quatre fichiers ; le texte de renonciation reste en français, avec traduction d'aide |
| VI. Téléphone | Conforme | Conforme : cartes empilées, formulaire utilisable sans carte |
| VII. Réutiliser | Conforme | Conforme : fonctions de coordonnées, CSV, audit et montants réemployées |

Aucun écart à justifier.

## Project Structure

### Documentation (this feature)

```text
specs/001-abandon-frais-km/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── pages.md
│   └── services-externes.md
└── tasks.md              # produit ensuite par /speckit-tasks
```

### Source Code (repository root)

```text
lib/mileage.php             # règles, calculs, lecture et normalisation, services externes
mileage.php                 # déclaration du membre
mileage-action.php          # enregistrer, transmettre, supprimer le brouillon
mileage-city.php            # communes d'un code postal (JSON)
mileage-print.php           # récapitulatif imprimable avec la renonciation
mileage-admin.php           # éligibilité, déclarations, barèmes, réglages, archives
mileage-admin-action.php    # actions des contrôleurs et exports
mileage.js                  # choix de la commune, mise à jour de l'affichage
tools/mileage-check.php     # vérification des règles et calculs, sans données réelles

# Fichiers existants à modifier
lib/bootstrap.php           # fichier de données autorisé, menu, journal d'audit
lib/rights-matrix.php       # nouveaux droits
account.php                 # véhicules et ville
index.php                   # widget « Déclaration fiscale »
manage-events.php, event-action.php    # éligibilité dans le formulaire d'une date
user.php                    # suppression d'un compte
attendance-log.php          # affichage des nouvelles entrées
styles.css, mobile.css, lang/*.php, README.md
```

**Structure Decision**: pages PHP à la racine et règles dans `lib/`, comme pour la Logistique. Une constante `MILEAGE_DECLARANT_ROLES`, égale à `LOGISTICS_ROLES` au départ, et une fonction `app_can_declare_mileage()` portent seules la règle du pilote ; l'accueil, « Mon compte » et les pages du déclarant l'utilisent. L'extension consiste à modifier cette constante et `RIGHTS_MATRIX` dans le même lot. Le script de publication prend déjà en compte les nouveaux fichiers de la racine et de `lib/`.

## Ordre de réalisation

1. Règles et calculs dans `lib/mileage.php`, avec `tools/mileage-check.php`.
2. Éligibilité et barème (User Story 4), réglages et condition d'ouverture.
3. Véhicules et ville dans « Mon compte » (User Story 2).
4. Déclaration, distances et widget de l'accueil (User Story 1).
5. Contrôle, exports et récapitulatif (User Stories 3 et 6).
6. Suppression de compte, archivage, purge, traductions, droits et README.

## Risques

- **Travail en cours dans le même dossier** : `lib/bootstrap.php`, `styles.css`, `mobile.css`, `lang/*` et `README.md` portent des modifications non commitées d'une autre origine. Elles doivent être commitées avant l'étape 2.
- **Portée juridique** : si la participation aux répétitions et spectacles est jugée personnelle, peu de trajets seront recevables. Demander le rescrit avant d'investir dans la seconde livraison.
- **Un seul contrôleur** : il ne peut pas accepter sa propre déclaration ; il en faut au moins deux. Pendant le pilote, tous les déclarants sont contrôleurs : chacun fait contrôler sa déclaration par un autre.

## Complexity Tracking

Sans objet.
