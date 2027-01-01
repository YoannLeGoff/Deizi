# Deizi Constitution

## Core Principles

### I. Simplicité d'hébergement

- L'application MUST fonctionner en PHP 8 sur un hébergement mutualisé Apache, et avec le serveur
  intégré de PHP en local.
- Elle MUST NOT exiger de base de données, de framework, de Node.js, ni d'étape de compilation.
- Une nouvelle dépendance ou un service externe MUST être justifié dans le plan, et son
  indisponibilité MUST NOT empêcher l'usage du reste de l'application.

**Raison** : l'association doit pouvoir installer, sauvegarder et reprendre l'outil sans équipe technique.

### II. Données privées et écritures sûres

- Les données MUST rester dans `data/`, jamais versionnées, publiées ni servies directement.
- Toute écriture JSON MUST passer par `update_json_file()` (verrou et remplacement du fichier).
- Toute donnée lue MUST être validée ; une donnée absente ou ancienne MUST rester lisible.
- Seules les données personnelles nécessaires MUST être collectées, et seules les personnes qui en
  ont besoin MUST les voir. La suppression d'un compte MUST traiter ses données liées.

**Raison** : les fichiers contiennent des données de membres, dont des mineurs.

### III. Droits vérifiés par le serveur

- Chaque page et chaque action MUST vérifier les droits côté serveur, même si le lien est masqué.
- Toute modification MUST utiliser POST et vérifier le jeton CSRF ; tout texte affiché MUST être échappé.
- Un changement de droits MUST mettre à jour `RIGHTS_MATRIX` dans le même lot.

**Raison** : la matrice des droits n'a de valeur que si elle décrit les contrôles réels.

### IV. Traçabilité

- Les modifications sensibles (comptes, dates, présences, décisions) MUST être notées dans le journal
  d'audit avec leur auteur, y compris lorsqu'un administrateur agit en tant qu'un membre.
- Le journal MUST NOT contenir de mot de passe, de jeton ni de donnée personnelle superflue.

**Raison** : plusieurs responsables modifient les mêmes données.

### V. Toutes les langues

- Tout texte d'interface MUST avoir une clé dans `lang/fr.php`, langue de référence, et sa traduction
  dans `lang/en.php`, `lang/br.php` et `lang/es.php`.
- `php tools/i18n-check.php` MUST NOT signaler de texte manquant avant une publication.

**Raison** : la publication est refusée si une traduction manque.

### VI. Téléphone d'abord utilisable

- Chaque parcours destiné aux membres MUST être utilisable sur un téléphone et au clavier.
- Une fonction essentielle MUST rester possible si une carte ou un service externe ne répond pas.

**Raison** : les membres consultent et répondent surtout depuis leur téléphone.

### VII. Réutiliser avant d'ajouter

- Le code MUST réutiliser les fonctions communes existantes (`lib/`) et les conventions des pages
  voisines avant d'en créer de nouvelles.
- Un changement MUST rester limité à son besoin ; les noms du code et les commentaires sont en
  anglais, la documentation et les libellés de référence en français.

**Raison** : un projet sans framework reste maintenable par sa régularité.

## Contraintes techniques

- Les fichiers PHP déclarent `strict_types=1`. Les montants sont calculés et stockés en centimes entiers.
- Les dates utilisent le fuseau `Europe/Paris`.
- Les pages MUST passer par l'en-tête commun (`app_header()`), qui pose les en-têtes de sécurité.
- Un secret MUST NOT être écrit dans le dépôt ni envoyé au navigateur.

## Déroulement et vérifications

- Chaque fichier PHP modifié MUST passer `php -l`, et les traductions `tools/i18n-check.php`.
- Les calculs d'argent et les règles de droits MUST être vérifiés par des cas reproductibles.
- Chaque parcours modifié MUST être essayé dans l'application, avec les rôles concernés.
- Les essais MUST NOT altérer les données réelles de `data/`.
- Le README MUST être mis à jour dans le même lot que la fonctionnalité qu'il décrit.
- La publication passe par `tools/deploy.sh` et reste une décision explicite du mainteneur.

## Governance

- Cette constitution prévaut pour les spécifications, plans et tâches produits avec Spec Kit.
- Chaque plan MUST contrôler sa conformité ; tout écart MUST être écrit et justifié dans le plan.
- Une modification passe par un commit dédié et explique sa raison.
- Version : MAJEURE si un principe est retiré ou redéfini, MINEURE s'il est ajouté ou étendu,
  CORRECTIVE pour une clarification.
- La conformité est revue à chaque plan et avant chaque publication.

**Version**: 1.0.0 | **Ratified**: 2027-01-01 | **Last Amended**: 2027-01-01
