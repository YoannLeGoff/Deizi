# Feature Specification: Abandon de frais kilométriques

**Feature Branch**: `spec-kit` (branche actuelle ; aucune branche dédiée créée)

**Created**: 2027-01-01

**Status**: Draft

**Input**: User description: "Ajouter une fonctionnalité pour pouvoir déclarer un abandon des frais kilométriques basé sur la présence à des dates. L'utilisateur devra déclarer des informations sur la puissance du véhicule. Les informations personnelles viendront plus tard d'une API externe qui validera aussi l'adhésion de la personne. Les cycles de déclaration respectent la même notion de saison que les dates."

**Décision du 2027-01-01** : les déclarations suivent finalement l'**année civile** (1er janvier au 31 décembre), et non la saison. Cette décision remplace la dernière phrase de la demande initiale.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Déclarer ses trajets de l'année (Priority: P1)

Un membre ouvre sa déclaration pour une année civile. Il y trouve une première liste, « À déclarer », avec les dates passées marquées éligibles, validées, dont le lieu est précisé et où il était présent. Une seconde liste, « À compléter », montre les dates auxquelles il manque une information. Pour la première liste, il vérifie son véhicule et sa ville de départ, puis précise pour chaque date comment il s'est déplacé (sa voiture, le bus, ou sans sa voiture) et le sens du trajet (A/R, aller ou retour). Les kilomètres et le montant sont alors calculés. Il déclare renoncer au remboursement au profit de l'association, puis transmet sa déclaration.

**Why this priority**: c'est le cœur du besoin ; sans elle, rien d'autre n'a de valeur.

**Independent Test**: avec un membre présent à trois dates passées éligibles d'une année civile, remplir et transmettre la déclaration, puis vérifier les dates proposées, les kilomètres et le montant.

**Acceptance Scenarios**:

1. **Given** un membre « Présent » à trois dates passées éligibles et à une date non éligible, et « Absent » à une autre date éligible, **When** il ouvre sa déclaration de l'année, **Then** seules les trois premières apparaissent, dans la liste « À déclarer ».
2. **Given** un véhicule et une ville renseignés, **When** le membre choisit « Ma voiture » pour une date, **Then** la distance entre sa ville et le lieu de la date est calculée, et le montant de la date et le total sont mis à jour.
3. **Given** une date où le membre est venu sans sa voiture (covoiturage comme passager, train…), **When** il choisit « Sans ma voiture », **Then** la date reste visible mais ne compte ni dans les kilomètres ni dans le montant.
4. **Given** une déclaration complète, **When** le membre la transmet sans confirmer sa renonciation au remboursement, **Then** la transmission est refusée avec une explication.
5. **Given** une déclaration commencée, **When** le membre la quitte puis y revient, **Then** son brouillon est conservé.
6. **Given** une date passée éligible sans lieu, non validée, ou à laquelle le membre n'a pas répondu, **When** il ouvre sa déclaration, **Then** elle apparaît dans la liste « À compléter » avec chaque raison, sans saisie de kilomètres possible et sans compter dans les totaux.
7. **Given** une date « À compléter », **When** la dernière information manquante est renseignée et que le membre est « Présent », **Then** elle passe dans la liste « À déclarer ».
8. **Given** une date « À compléter » par manque de réponse, **When** la réponse devient « Absent », **Then** elle disparaît des deux listes.
9. **Given** des dates restant « À compléter », **When** le membre transmet sa déclaration, **Then** il est averti de leur nombre et peut transmettre quand même.
10. **Given** une date où le membre a pris le bus, **When** il choisit « Bus », **Then** seule la distance entre sa ville et le siège de l'association est comptée, quel que soit le lieu de la date.
11. **Given** une date de la liste « À déclarer », **When** elle s'affiche pour la première fois, **Then** le sens est « A/R » et aucun mode de déplacement n'est choisi.
12. **Given** une distance de 30 km entre le départ et l'arrivée, **When** le membre choisit « A/R », puis « A » ou « R », **Then** 60 km sont comptés, puis 30 km.
13. **Given** une date « À déclarer » sans mode de déplacement, **When** le membre transmet sa déclaration, **Then** la transmission est bloquée et la date est signalée.
14. **Given** une date du 20 décembre 2026 et une autre du 10 janvier 2027, de la même saison, **When** le membre ouvre sa déclaration 2026, **Then** seule la première y figure ; la seconde relève de la déclaration 2027.

---

### User Story 2 - Renseigner son véhicule et sa ville dans son espace (Priority: P1)

Dans son espace personnel (« Mon compte »), le membre précise la puissance fiscale de son véhicule en chevaux (CV), son type, sa motorisation électrique ou non, et sa ville de résidence. Ces informations sont reprises dans chacune de ses déclarations.

**Why this priority**: la puissance détermine le montant, et la ville de résidence est le point de départ des trajets.

**Independent Test**: renseigner un véhicule et une ville dans « Mon compte », puis vérifier dans les déclarations de deux années le taux appliqué, la ville de départ et les kilomètres proposés.

**Acceptance Scenarios**:

1. **Given** la puissance du véhicule ou la ville de résidence manquante, **When** le membre veut transmettre sa déclaration, **Then** la transmission est bloquée et il est dirigé vers « Mon compte » pour la compléter.
2. **Given** deux véhicules utilisés dans l'année, **When** le membre choisit le véhicule de chaque trajet, **Then** chaque trajet est calculé avec le taux du sien.
3. **Given** une déclaration déjà transmise, **When** le membre modifie son véhicule ou sa ville, **Then** la déclaration transmise ne change pas.
4. **Given** une ville renseignée et une date dont le lieu est localisé, **When** le membre choisit « Ma voiture », **Then** les kilomètres sont calculés selon le sens du trajet et il peut les corriger avec une justification.
5. **Given** une date dont le lieu n'est pas localisé, **When** le membre choisit « Ma voiture », **Then** il saisit lui-même la distance ; avec « Bus », le calcul reste automatique.

---

### User Story 3 - Contrôler les déclarations (Priority: P2)

Un contrôleur (administrateur ou logisticien) consulte les déclarations d'une année, vérifie les trajets, puis accepte chaque déclaration ou la renvoie au membre avec un motif.

**Why this priority**: l'association doit contrôler les montants avant de les reconnaître, mais les membres peuvent déjà préparer leur déclaration sans cela.

**Independent Test**: transmettre deux déclarations, accepter l'une, renvoyer l'autre avec un motif, et vérifier ce que voit chaque membre.

**Acceptance Scenarios**:

1. **Given** une déclaration transmise, **When** elle est acceptée, **Then** elle est figée et le membre la voit « Acceptée ».
2. **Given** une déclaration transmise, **When** elle est renvoyée avec un motif, **Then** le membre voit le motif et peut la corriger.
3. **Given** un membre sans habilitation, **When** il tente d'ouvrir la déclaration d'un autre, **Then** l'accès est refusé.

---

### User Story 4 - Préparer l'année (Priority: P1)

Depuis une page dédiée, un logisticien ou un administrateur passe en revue les dates de l'année et décide lesquelles donnent droit à déclaration. Un logisticien ou un administrateur remplit, pour chaque année fiscale, le tableau du barème kilométrique, et suit les totaux de l'année.

**Why this priority**: sans date éligible ni barème, aucun membre ne peut transmettre de déclaration.

**Independent Test**: marquer une date éligible et vérifier qu'elle est proposée ; modifier un taux, vérifier qu'une nouvelle déclaration l'utilise et qu'une déclaration acceptée garde l'ancien.

**Acceptance Scenarios**:

1. **Given** aucun barème pour l'année de la déclaration, **When** le membre prépare sa déclaration, **Then** les kilomètres sont enregistrés, le montant est indiqué « en attente du barème » et la transmission est bloquée.
2. **Given** des déclarations acceptées, **When** un contrôleur exporte une année, **Then** il obtient une ligne par trajet et les totaux par membre.
3. **Given** une nouvelle date, **When** son responsable ne change rien, **Then** elle est « À décider » et n'est pas proposée aux membres.
4. **Given** une date passée, **When** son responsable la marque éligible, **Then** elle apparaît dans les déclarations encore modifiables des membres concernés, dans la liste qui correspond à sa situation.
5. **Given** une année contenant des dates « À décider », **When** un logisticien ouvre la page d'éligibilité, **Then** il voit leur nombre et peut n'afficher qu'elles.
6. **Given** plusieurs dates sélectionnées, **When** le logisticien les marque éligibles en une fois, **Then** toutes changent d'état et chaque changement est consigné.
7. **Given** un artiste, un manager ou un organisateur, **When** il tente d'ouvrir la page d'éligibilité, **Then** l'accès est refusé.
8. **Given** une date dont des trajets sont déjà saisis, **When** le logisticien la marque non éligible, **Then** il est averti du nombre de déclarations concernées et doit confirmer.
9. **Given** aucun barème pour une année fiscale, **When** le logisticien la crée, **Then** il obtient un tableau vide de cinq puissances et trois tranches, ou une copie de l'année précédente à vérifier.
10. **Given** le barème 2026 (FR-040), **When** un membre totalise en 2026 1 000 km avec un véhicule de 6 CV, **Then** le montant est de 665,00 €.
11. **Given** le même barème, **When** le total de 2026 est de 6 000 km avec un véhicule de 6 CV, **Then** le montant est de 3 701,00 € (6 000 × 0,374 + 1 457).
12. **Given** un tableau incomplet, **When** le logisticien l'enregistre, **Then** il reste en préparation et n'est pas utilisé pour les calculs.

---

### User Story 5 - Vérifier l'identité et l'adhésion (Priority: P3, livraison ultérieure)

Les informations personnelles du membre proviennent d'un service externe, qui confirme aussi son adhésion.

**Why this priority**: explicitement prévu pour plus tard ; les déclarations doivent seulement être prêtes à l'accueillir.

**Independent Test**: simuler une adhésion valide, une adhésion absente et un service indisponible, et vérifier l'état affiché.

**Acceptance Scenarios**:

1. **Given** le service externe n'est pas encore relié, **When** un membre transmet une déclaration, **Then** elle porte la mention « Adhésion à vérifier » et la transmission n'est pas bloquée.
2. **Given** le service relié et une adhésion non valide, **When** la déclaration est contrôlée, **Then** elle ne peut pas être acceptée.
3. **Given** le service indisponible, **When** un membre travaille sur son brouillon, **Then** rien n'est perdu et la vérification reste en attente.

### User Story 6 - Recevoir le récapitulatif puis le reçu fiscal (Priority: P2 pour le récapitulatif, P3 pour le reçu)

Dès l'acceptation, le membre obtient un récapitulatif imprimable. Quand son identité et son adhésion sont confirmées par le service externe, un contrôleur peut aussi émettre son reçu fiscal officiel.

**Why this priority**: le récapitulatif est utile immédiatement ; le reçu dépend de données d'identité qui ne seront disponibles qu'avec la User Story 5.

**Independent Test**: accepter une déclaration et imprimer le récapitulatif ; puis, avec une identité simulée, émettre le reçu et comparer ses montants à ceux de la déclaration.

**Acceptance Scenarios**:

1. **Given** une déclaration acceptée, **When** le membre l'ouvre, **Then** il peut imprimer un récapitulatif portant la mention qu'il ne vaut pas reçu fiscal.
2. **Given** le service externe non relié, **When** un contrôleur ouvre une déclaration acceptée, **Then** l'émission du reçu est indisponible et la raison est affichée.
3. **Given** une identité complète et une adhésion valide, **When** le contrôleur émet le reçu d'une déclaration acceptée, **Then** un seul reçu numéroté est créé pour l'année et le membre peut le télécharger.
4. **Given** un reçu erroné, **When** un contrôleur l'annule avec un motif, **Then** il reste archivé comme annulé, son numéro n'est pas réutilisé et un reçu de remplacement peut être émis.

### Edge Cases

- **Saison à cheval sur deux années civiles** : chaque date appartient à la déclaration de l'année de son premier jour, quelle que soit sa saison.
- **Transmission avant la fin de l'année** : elle est possible, mais le membre est averti que les dates suivantes ne pourront être ajoutées que si le contrôleur lui renvoie sa déclaration.
- **Présence, lieu ou statut modifié après la saisie** : si la date ne remplit plus les conditions, son trajet sort des totaux et, sauf si le membre est « Absent » ou la date annulée ou refusée, elle repasse dans « À compléter » avec ses kilomètres conservés ; après transmission, il est signalé au contrôleur sans modification automatique.
- **Date annulée, refusée ou supprimée** : elle n'est plus proposée ; une déclaration acceptée garde sa copie des informations.
- **Date complétée après la transmission** : elle ne s'ajoute pas à la déclaration transmise ; le contrôleur peut renvoyer celle-ci au membre pour l'ajouter tant qu'elle n'est pas acceptée.
- **Date qui n'est plus éligible** : elle est retirée des propositions ; un trajet déjà saisi est signalé et doit être retiré avant transmission ; une déclaration acceptée ne change pas.
- **Déclaration acceptée avant la liaison avec le service externe** : son reçu peut être émis plus tard, après vérification de l'identité et de l'adhésion aux dates des trajets.
- **Déménagement en cours d'année** : la ville de départ peut être corrigée trajet par trajet ; les trajets déjà saisis ne sont pas recalculés sans l'accord du membre.
- **Ville homonyme** : le membre choisit la bonne commune à l'aide de son code postal ou département.
- **Siège déplacé** : les déclarations transmises ne changent pas ; les brouillons sont recalculés, sauf les distances corrigées par le membre.
- **Membre habitant la ville de départ ou d'arrivée** : la distance entre communes peut être nulle ; le membre peut saisir la distance réelle avec une justification.
- **Bus partant d'un autre lieu que le siège** : le membre corrige la distance avec une justification.
- **Date sur plusieurs jours** : un seul A/R est proposé par défaut ; le membre peut ajuster les kilomètres avec une justification.
- **Deux dates le même jour au même lieu** : le membre est averti d'un possible double compte.
- **Kilomètres nuls, négatifs ou anormalement élevés** : une distance négative est refusée, une distance nulle est signalée et ne donne aucun montant ; au-delà de 1 500 km aller-retour, une justification est demandée.
- **Compte supprimé** : les brouillons disparaissent ; les déclarations acceptées sont conservées pour les obligations comptables.
- **Compte signalé « Mineur »** : pas de déclaration possible, le conducteur étant une autre personne.

## Requirements *(mandatory)*

### Functional Requirements

**Déclaration**

- **FR-001**: Le système MUST permettre à chaque membre d'avoir une seule déclaration par année civile, du 1er janvier au 31 décembre, indépendamment des saisons de l'agenda.
- **FR-002**: Le système MUST répartir les dates passées de l'année, éligibles (FR-003) et visibles par le membre, en deux listes. « À déclarer » : date validée, lieu précisé et réponse « Présent ». « À compléter » : au moins une de ces informations manque (FR-030). Les dates annulées ou refusées et celles où le membre est « Absent » MUST NOT apparaître.
- **FR-003**: Chaque date MUST avoir un état d'éligibilité aux frais kilométriques : À décider (par défaut), Éligible ou Non éligible. Seules les dates « Éligible » MUST être proposées aux membres. Toute personne autorisée à modifier une date MUST aussi pouvoir changer cet état depuis la date.
- **FR-033**: Le système MUST fournir aux logisticiens et aux administrateurs une page d'éligibilité listant les dates d'une année civile, passées et à venir, avec pour chacune : date, titre, lieu, statut, sections, nombre de présents et état d'éligibilité. Les dates annulées ou refusées n'y figurent pas.
- **FR-034**: Cette page MUST permettre de changer l'état d'une date ou de plusieurs dates sélectionnées, de filtrer par état d'éligibilité, statut et section, et d'afficher le nombre de dates « À décider ».
- **FR-035**: Cette page MUST signaler les dates sans lieu ou non validées, avec un lien pour les compléter.
- **FR-036**: Avant de retirer l'éligibilité d'une date déjà utilisée dans des déclarations, le système MUST indiquer combien sont concernées et demander confirmation.
- **FR-030**: Une date MUST figurer dans « À compléter » si au moins une de ces raisons s'applique, et toutes les raisons applicables MUST être affichées :
  - **Lieu non précisé** : le lieu de la date est vide. Un lieu écrit mais non localisé sur la carte n'est pas un manque.
  - **Date non validée** : son statut est « Lead » ou « À valider ». Les statuts « Confirmé », « Terminé » et « Information » valent date validée.
  - **Réponse non précisée** : le membre n'a pas répondu ou a répondu « Je ne sais pas ».
- **FR-031**: Pour chaque raison, le système MUST indiquer comment la lever : lien vers la date pour répondre si les réponses sont encore ouvertes ; sinon, mention qu'un responsable de la date doit la compléter.
- **FR-032**: Les dates « À compléter » MUST NOT compter dans les kilomètres ou les montants, ni bloquer la transmission des autres ; le membre MUST être averti de leur nombre avant de transmettre.
- **FR-004**: Pour chaque date de la liste « À déclarer », le membre MUST préciser son mode de déplacement, sans choix par défaut :
  - **Ma voiture** : distance entre sa ville de résidence et le lieu de la date.
  - **Bus** : distance entre sa ville de résidence et le siège de l'association, où il rejoint le bus avec son véhicule.
  - **Sans ma voiture** : la date n'est pas comptabilisée.
- **FR-037**: Chaque date MUST avoir un sens de trajet : A/R (par défaut), A ou R. A/R compte deux fois la distance ; A et R la comptent une fois.
- **FR-005**: Le système MUST calculer la distance selon le mode choisi. Le membre MUST pouvoir corriger le résultat en donnant une justification ; le contrôleur voit alors la distance calculée et la distance corrigée. Si un des deux lieux n'est pas localisé, le membre saisit la distance lui-même et le contrôleur en est averti.
- **FR-038**: Les contrôleurs MUST pouvoir définir le lieu du siège de l'association. Tant qu'il n'est pas défini, le mode « Bus » MUST demander au membre de saisir la distance.
- **FR-039**: Une déclaration MUST NOT être transmise tant qu'une date de la liste « À déclarer » n'a pas de mode de déplacement.
- **FR-006**: Le système MUST conserver un brouillon jusqu'à la transmission.
- **FR-007**: Le système MUST exiger, à la transmission, la confirmation explicite de la renonciation au remboursement et de l'exactitude des informations, et en garder la date.
- **FR-044**: Les contrôleurs MUST pouvoir fixer, pour chaque année, une date limite de transmission, sans limite par défaut. Passé cette date, le membre ne peut plus transmettre, sauf une déclaration renvoyée « À corriger » ; il voit la date limite dès l'ouverture de sa déclaration.
- **FR-008**: Une déclaration MUST avoir un état parmi : Brouillon, Transmise, À corriger, Acceptée. Le membre ne peut modifier que les états Brouillon et À corriger.

**Véhicule et calcul**

- **FR-009**: Le membre MUST pouvoir renseigner et modifier dans son espace personnel un ou plusieurs véhicules (désignation, type voiture ou deux-roues motorisé, puissance fiscale en CV, électrique ou non) et sa ville de résidence, qu'il saisit lui-même tant que le service externe n'est pas relié. La puissance d'au moins un véhicule et la ville sont obligatoires pour transmettre une déclaration, mais pas pour utiliser le reste de l'application.
- **FR-010**: Le système MUST calculer le montant annuel de chaque véhicule en appliquant à son total de kilomètres de l'année fiscale (d) la formule de la tranche atteinte : d × taux + montant fixe. Le montant affiché par trajet est la part du montant annuel proportionnelle à ses kilomètres, arrondie au centime sans changer le total.
- **FR-011**: Le système MUST afficher le détail du calcul par trajet : mode, départ, arrivée, sens, kilomètres, taux appliqué et montant ; ainsi que le total de l'année, par véhicule et tous véhicules confondus.
- **FR-012**: Le système MUST figer dans la déclaration acceptée les dates, lieux, modes de déplacement, villes de départ, lieux d'arrivée, sens, kilomètres, véhicule, taux et montants.
- **FR-013**: Les logisticiens et les administrateurs MUST pouvoir créer, remplir et corriger un barème par année fiscale (année civile, du 1er janvier au 31 décembre), sans modifier les déclarations déjà acceptées. Les brouillons et les déclarations à corriger sont recalculés ; les déclarations transmises sont signalées au contrôleur.
- **FR-040**: Le barème automobile d'une année MUST se présenter comme le tableau officiel : une ligne par puissance (3 CV et moins, 4 CV, 5 CV, 6 CV, 7 CV et plus) et une colonne par tranche (jusqu'à 5 000 km, de 5 001 à 20 000 km, au-delà de 20 000 km). Chaque case contient un taux par kilomètre, et la tranche centrale aussi un montant fixe. Barème de l'année fiscale 2026 (trajets du 1er janvier au 31 décembre 2026), fourni par l'utilisateur ; il sert de premier barème à saisir et de jeu de vérification :

  | Puissance administrative | Jusqu'à 5 000 km | De 5 001 à 20 000 km | Au-delà de 20 000 km |
  |---|---|---|---|
  | 3 CV et moins | d × 0,529 | (d × 0,316) + 1 065 | d × 0,370 |
  | 4 CV | d × 0,606 | (d × 0,340) + 1 330 | d × 0,407 |
  | 5 CV | d × 0,636 | (d × 0,357) + 1 395 | d × 0,427 |
  | 6 CV | d × 0,665 | (d × 0,374) + 1 457 | d × 0,447 |
  | 7 CV et plus | d × 0,697 | (d × 0,394) + 1 515 | d × 0,470 |

- **FR-041**: Le système MUST permettre de copier le barème de l'année précédente, et MUST afficher l'année concernée et l'auteur de la dernière modification.
- **FR-042**: Le système MUST refuser les valeurs vides, négatives ou non numériques dans un barème mis en service, accepter la virgule ou le point décimal, et avertir si le montant change brusquement au passage d'une tranche à l'autre, signe probable d'une faute de saisie.
- **FR-043**: Chaque barème annuel MUST pouvoir comporter une majoration en pourcentage pour les véhicules électriques et un tableau distinct pour les deux-roues motorisés. Si l'un manque, les membres concernés ne peuvent pas transmettre les trajets de ce véhicule ; les autres ne sont pas bloqués.

**Contrôle et confidentialité**

- **FR-014**: Le contrôle des déclarations, la gestion du barème et l'émission des reçus MUST être réservés aux administrateurs et aux logisticiens, appelés ici « contrôleurs ».
- **FR-015**: Un contrôleur MUST pouvoir accepter une déclaration ou la renvoyer avec un motif obligatoire, mais pas contrôler la sienne.
- **FR-016**: Une déclaration, les véhicules et la ville de résidence d'un membre MUST être visibles seulement de ce membre et des contrôleurs ; ils n'apparaissent ni dans le trombinoscope ni dans les listes de membres.
- **FR-017**: Le système MUST consigner dans le journal d'audit les transmissions, acceptations, renvois, changements d'éligibilité d'une date, changements de barème, émissions et annulations de reçus.
- **FR-018**: Les contrôleurs MUST pouvoir consulter les déclarations par année et par état, et les exporter dans un format lisible par un tableur.
- **FR-019**: À l'acceptation, le système MUST fournir au membre et aux contrôleurs un récapitulatif imprimable, portant la mention qu'il ne vaut pas reçu fiscal.

**Identité et adhésion**

- **FR-020**: Le système MUST demander au membre sa seule ville de résidence (commune et code postal), et MUST NOT lui demander son adresse complète ni d'autres données d'identité dans cette version.
- **FR-021**: Chaque déclaration MUST porter un état d'adhésion : À vérifier, Valide ou Non valide. Avant la liaison avec le service externe, il reste « À vérifier » et le contrôleur vérifie par ses propres moyens.
- **FR-022**: Une fois le service relié, le système MUST refuser l'acceptation d'une déclaration dont l'adhésion n'était pas valide aux dates des trajets retenus.

**Reçu fiscal (après liaison avec le service externe)**

- **FR-025**: Un contrôleur MUST pouvoir émettre le reçu fiscal d'une déclaration acceptée, uniquement si l'identité et l'adresse du membre sont connues, son adhésion valide et les informations légales de l'association renseignées.
- **FR-026**: Le système MUST émettre un seul reçu valide par déclaration, avec un numéro unique et les mentions du modèle officiel en vigueur.
- **FR-027**: Un reçu émis MUST NOT être modifiable ; il peut seulement être annulé avec un motif, puis remplacé sous un nouveau numéro.
- **FR-028**: Un reçu MUST être accessible seulement au membre concerné et aux contrôleurs.
- **FR-029**: Les contrôleurs MUST pouvoir renseigner les informations légales de l'association et de son signataire nécessaires au reçu.

**Cohérence avec l'application**

- **FR-023**: La fonctionnalité MUST être utilisable sur téléphone et disponible dans toutes les langues de l'application.
- **FR-024**: La matrice des droits MUST refléter les nouveaux droits.

### Key Entities

- **Déclaration**: renonciation d'un membre pour une année civile ; état, trajets, totaux, confirmation datée, état d'adhésion, motif de renvoi.
- **Trajet**: déplacement lié à une date de l'agenda ; mode de déplacement, ville de départ, lieu d'arrivée, sens (A/R, A ou R), distance calculée et retenue, véhicule, taux, montant, justification éventuelle.
- **Siège de l'association**: lieu où les membres rejoignent le bus ; arrivée des trajets en mode « Bus ».
- **Ville de résidence**: commune du membre, renseignée dans son espace personnel ; point de départ par défaut de ses trajets.
- **Véhicule**: appartient à un membre ; désignation, type, puissance fiscale, motorisation.
- **Barème**: tableau d'une année fiscale et d'un type de véhicule ; par puissance et par tranche de kilomètres, un taux et un éventuel montant fixe ; majoration électrique ; état en préparation ou en service.
- **Éligibilité d'une date**: état d'une date de l'agenda (À décider, Éligible, Non éligible) ; seul « Éligible » ouvre droit à déclaration.
- **Reçu fiscal**: document numéroté lié à une déclaration acceptée ; état émis ou annulé, montant, date d'émission.
- **Vérification d'adhésion**: résultat pour un membre et une période, avec sa date et sa source.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un membre présent à 20 dates complète et transmet sa déclaration en moins de 10 minutes, sur téléphone comme sur ordinateur.
- **SC-002**: 100 % des montants acceptés correspondent, au centime près, au calcul manuel selon le barème de l'année.
- **SC-003**: Aucune déclaration acceptée ne contient une date où le membre n'était pas « Présent » au moment de l'acceptation, sauf si le contrôleur a vu l'alerte et l'a confirmée.
- **SC-004**: Un contrôleur vérifie une déclaration de 20 trajets en moins de 3 minutes, sans document extérieur, hors vérification de l'adhésion.
- **SC-005**: 90 % des membres transmettent une déclaration complète sans demander d'aide.
- **SC-006**: Aucun membre sans habilitation ne peut consulter la déclaration ou le véhicule d'un autre.
- **SC-007**: 100 % des reçus émis ont un numéro unique et un montant égal au total accepté pour l'année concernée.
- **SC-008**: Un logisticien décide de l'éligibilité de 50 dates en moins de 5 minutes.

## Assumptions

- Le cadre est celui de l'association française : le bénévole renonce expressément au remboursement de frais engagés pour l'association. La trésorerie doit confirmer l'éligibilité de l'association, celle des trajets et le barème en vigueur avant l'ouverture aux membres.
- La réponse « Présent » de l'agenda vaut présence effective ; aucun pointage supplémentaire n'est créé.
- Le membre reste responsable des kilomètres déclarés. Le calcul part de sa ville et non de son adresse : il est approximatif et doit être vérifié.
- En mode « Bus », le membre rejoint le siège avec son propre véhicule ; s'il y va autrement, il choisit « Sans ma voiture ».
- Quand le service externe fournira l'adresse, elle servira au reçu fiscal ; en cas d'écart avec la ville déclarée, le contrôleur en est averti.
- Les tranches s'apprécient par véhicule et par année fiscale. Le tableau fourni s'applique aux trajets de 2026 ; la trésorerie doit vérifier qu'il s'agit bien du barème des trajets de 2026 et non de celui publié en 2026 pour les trajets de 2025. Elle doit aussi confirmer la règle des tranches, la majoration électrique et le barème des deux-roues.
- Seuls les frais kilométriques sont concernés : ni péages, ni stationnement, ni repas, ni billets de train.
- L'application n'effectue aucun remboursement ni écriture comptable.
- La carte grise n'est pas demandée : la puissance est déclarée sur l'honneur.
- **Première livraison** : User Stories 1 à 4 et récapitulatif de la User Story 6. **Livraison ultérieure** : User Story 5 et reçu fiscal (FR-022, FR-025 à FR-029) ; le service externe reste à choisir.
- L'année retenue pour un reçu est celle du trajet ; la trésorerie doit confirmer cette règle, notamment quand la renonciation est signée l'année suivante, par exemple en janvier 2027 pour les trajets de 2026. Elle fixe aussi la date limite de transmission.
- La durée de conservation des déclarations acceptées suit les obligations comptables de l'association.
