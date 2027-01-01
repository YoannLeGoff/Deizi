# Tasks: Abandon de frais kilométriques

**Input**: documents de `specs/001-abandon-frais-km/` (spec.md, plan.md, research.md, data-model.md, contracts/, quickstart.md)

**Tests**: un script de vérification des règles et calculs, exigé par la constitution et le plan. Aucun autre test automatique.

**Format**: `[ID] [P?] [Story?] Description`. `[P]` : fichiers différents, sans dépendance à une tâche inachevée. Les champs cités renvoient à [data-model.md](./data-model.md), qui porte leurs contraintes.

**Ordre des stories** : US4 précède US2 et US1, car sans date éligible ni barème personne ne peut transmettre.

---

## Phase 1: Setup

- [x] T001 Créer `lib/mileage.php` : constantes `MILEAGE_*`, `MILEAGE_DECLARANT_ROLES` et `app_can_declare_mileage()` (FR-060)
- [x] T002 Créer `tools/mileage-check.php` : script en ligne de commande, sans écriture dans `data/`, code de sortie 1 en cas d'écart

---

## Phase 2: Foundational

- [x] T003 Calculer dans `lib/mileage.php` les kilomètres comptés, le montant annuel par véhicule et sa répartition par trajet (FR-010, FR-037 ; research §5), à partir de `data-model.md` `Trajet.mode`, `Trajet.direction` et `scales.electric_percent`
- [x] T004 Lire et contrôler dans `lib/mileage.php` les cases d'un barème : taux saisi, tableau complet, saut anormal entre tranches (FR-042), selon `data-model.md` `scales.car`, `scales.motorcycle` et `scales.moped`
- [x] T005 Classer dans `lib/mileage.php` les dates d'une année en « À déclarer » et « À compléter », avec toutes les raisons (FR-002, FR-030 ; research §6), selon `data-model.md` `Date de l'agenda.mileage`
- [x] T006 Couvrir T003 à T005 dans `tools/mileage-check.php`, avec le tableau du quickstart et les scénarios US1-1, 6, 8, 12 et 14
- [x] T007 Autoriser `mileage.json` dans `app_data_path()` et charger `lib/mileage.php` dans `lib/bootstrap.php`
- [x] T008 Lire et normaliser `data/mileage.json` dans `lib/mileage.php` : une donnée absente, ancienne ou invalide reste lisible ; champs `data-model.md` `declarations.status`, `declarations.revision`, `declarations.year`, `scales.status` et `settings`
- [x] T009 Ajouter le type d'entrée « frais kilométriques » au journal d'audit dans `lib/bootstrap.php` et l'afficher dans `attendance-log.php` (FR-017), sans ville ni montant détaillé, et sans le montrer aux organisateurs (FR-016)

**Checkpoint**: règles vérifiées, données lisibles, journal prêt.

---

## Phase 3: User Story 4 - Préparer l'année (P1)

**Goal**: éligibilité des dates, barème annuel, réglages et conditions d'ouverture.

**Independent Test**: marquer des dates par lot, remplir le barème 2026, vérifier que la page est refusée à un artiste, un manager et un organisateur.

- [x] T010 [US4] Créer `mileage-admin.php` : accès contrôleur, onglets, année, entrée de menu dans `lib/bootstrap.php` (remplacée par un lien de la page Logistique, décision du 2027-01-02)
- [x] T011 [US4] Créer `mileage-admin-action.php` : POST, CSRF, rôles et refus d'une version dépassée, selon `contracts/pages.md`
- [x] T012 [US4] Onglet Éligibilité dans `mileage-admin.php` : filtres, compteur « À décider », dates incomplètes signalées, choix par lot (FR-033 à FR-035) ; action `set_eligibility` avec confirmation si des déclarations sont touchées (FR-036), écrivant `data-model.md` `Date de l'agenda.mileage`
- [x] T013 [P] [US4] Champ d'éligibilité dans `manage-events.php` et `event-action.php` (FR-003), écrivant `data-model.md` `Date de l'agenda.mileage`, sans notification (research §8)
- [x] T014 [US4] Onglet Barèmes dans `mileage-admin.php` et actions `save_scale`, `copy_scale` (FR-013, FR-040 à FR-043, FR-050), selon `data-model.md` `scales.status`, `scales.source`, `scales.published_on`, `scales.applies_to`, `scales.provisional` et `scales.electric_percent`
- [x] T015 [US4] Onglet Réglages dans `mileage-admin.php` et action `save_settings` : siège avec `place-picker.js`, dates limites, missions, informations RGPD ; ouverture et conservation pour `admin` seulement (FR-038, FR-044, FR-045, FR-047, FR-052, FR-055, FR-059), selon `data-model.md` `settings`

**Checkpoint**: l'année est prête, aucun membre n'y a encore accès.

---

## Phase 4: User Story 2 - Véhicule et ville (P1)

**Goal**: le déclarant renseigne véhicules et ville dans « Mon compte ».

**Independent Test**: enregistrer un véhicule et la bonne commune parmi les six du code postal 56300 ; vérifier que rien n'apparaît pour un artiste.

- [x] T016 [US2] Rechercher les communes d'un code postal dans `lib/mileage.php`, selon `contracts/services-externes.md`
- [x] T017 [US2] Créer `mileage-city.php` : réponse JSON, accès déclarant
- [x] T018 [US2] Bloc véhicules et ville dans `account.php`, action `mileage_profile`, avec information RGPD (FR-009, FR-055), selon `data-model.md` `profiles.city`, `vehicles.label`, `vehicles.type`, `vehicles.power` et `vehicles.electric`
- [x] T019 [US2] Créer `mileage.js` : choix de la commune, avec saisie libre si le service ne répond pas
- [x] T020 [US2] Copie et suppression de ses données dans `account.php`, action `mileage_export`, y compris pour un ancien déclarant (FR-054, FR-056)

**Checkpoint**: profil prêt pour les déclarations.

---

## Phase 5: User Story 1 - Déclarer ses trajets (P1) 🎯 MVP

**Goal**: préparer et transmettre sa déclaration, depuis « Mon compte ».

**Independent Test**: un logisticien présent à trois dates éligibles transmet sa déclaration ; dates, kilomètres et montant sont exacts.

- [x] T021 [US1] Calculer et mettre en cache une distance dans `lib/mileage.php`, avec rejet d'une arrivée à plus de 2 km (research §1, FR-005, FR-057), selon `data-model.md` `distances` et `Trajet.computed`
- [x] T022 [US1] Contrôler une déclaration avant transmission dans `lib/mileage.php` et couvrir chaque refus dans `tools/mileage-check.php`, selon `data-model.md` `Trajet.mode`, `Trajet.vehicle_id`, `Trajet.mission`, `Trajet.reason` et les conditions de `data-model.md` « Changements d'état »
- [x] T023 [US1] Créer `mileage.php` : avertissements, deux listes, détail du calcul, renonciation (FR-007, FR-011, FR-046, FR-048)
- [x] T024 [US1] Créer `mileage-action.php` : `save`, `submit`, `delete_draft`, copie figée et refus en cas d'impersonation, selon `data-model.md` `declarations.waiver`, `declarations.snapshot`, `declarations.membership` et `declarations.revision`
- [x] T025 [US1] Compléter `mileage.js` : totaux et champs selon le mode ; la page reste utilisable sans lui
- [x] T026 [US1] Widget « Déclaration fiscale » dans `index.php`, réservé aux déclarants (FR-060, FR-061) ; retiré de l'accueil par la décision du 2027-01-02, remplacé par l'onglet « Frais kilométriques » de `account.php`

**Checkpoint**: MVP du pilote, utilisable de la préparation à la transmission.

---

## Phase 6: User Story 3 - Contrôler (P2)

**Goal**: accepter ou renvoyer une déclaration.

**Independent Test**: accepter une déclaration, en renvoyer une autre, échouer à contrôler la sienne.

- [x] T027 [US3] Onglet Déclarations dans `mileage-admin.php` : liste, détail, alertes sur les dates, le barème et les distances corrigées (FR-014, FR-018)
- [x] T028 [US3] Actions `accept`, `return`, `exclude_trip` et `set_accounted` dans `mileage-admin-action.php` (FR-015, FR-049, FR-051, FR-059), selon `data-model.md` `declarations.review`, `declarations.accounted_on` et `Trajet.excluded`
- [x] T029 [US3] Exports CSV des trajets et comptable dans `mileage-admin-action.php`, selon `contracts/pages.md`
- [x] T030 [US3] Archives dans `mileage-admin.php` et purge quotidienne dans `lib/mileage.php` (FR-052 à FR-054 ; research §9)

**Checkpoint**: cycle complet.

---

## Phase 7: User Story 6 - Récapitulatif (P2)

**Goal**: récapitulatif imprimable, sans valeur de reçu fiscal.

**Independent Test**: l'imprimer depuis une déclaration acceptée ; un autre membre reçoit une erreur 404.

- [x] T031 [US6] Créer `mileage-print.php` : récapitulatif, texte de renonciation, zone de signature, mention « ne vaut pas reçu fiscal » (FR-019)

---

## Phase 8: Polish

- [x] T032 Traiter la suppression d'un compte dans `user.php`, selon `data-model.md` « Suppression et conservation »
- [x] T033 [P] Compléter les droits (ceux de l'administration sont faits) dans `lib/rights-matrix.php` (FR-024)
- [x] T034 [P] Mise en page dans `styles.css` et `mobile.css`, à 390 px de large (FR-023)
- [x] T035 Compléter `lang/fr.php`, `lang/en.php`, `lang/br.php` et `lang/es.php` ; `tools/i18n-check.php` sans manque
- [x] T036 [P] Décrire la fonctionnalité et la phase pilote dans `README.md`
- [x] T037 Dérouler tout `specs/001-abandon-frais-km/quickstart.md` sur une copie aux données fictives

---

## Livraison ultérieure, non découpée

User Story 5 (identité et adhésion) et reçu fiscal de la User Story 6 (FR-022, FR-025 à FR-029, FR-058) : le service externe reste à choisir. Les tâches seront écrites après ce choix.

## Dependencies & Execution Order

- Phase 1 → Phase 2 → US4 → US2 → US1 → US3 → US6 → Polish.
- US2 ne dépend que de la phase 2 et peut avancer en même temps que US4.
- Les textes de chaque page sont ajoutés à `lang/fr.php` avec la page ; T035 complète les autres langues. T033 doit partir dans la même livraison que les pages.

### Parallel Example

- US4 : T013 pendant T012.
- US4 et US2 : T016 et T017 pendant T014.
- Polish : T033, T034 et T036 ensemble.

## Implementation Strategy

1. **MVP** : phases 1 à 5. US1 seule ne suffit pas, car elle a besoin du barème, de l'éligibilité et du véhicule.
2. Ajouter US3 et US6 avant d'ouvrir le pilote : une déclaration transmise doit pouvoir être acceptée ou renvoyée.
3. Publier seulement après T037, sur décision du mainteneur.
