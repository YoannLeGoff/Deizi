# Contrat des pages

« Contrôleur » désigne les rôles `logistician` et `admin` (`LOGISTICS_ROLES`). « Déclarant » désigne un membre dont le rôle figure dans `MILEAGE_DECLARANT_ROLES` : `logistician` et `admin` dans un premier temps. Toute action utilise POST et le jeton CSRF, puis redirige.

| Adresse | Accès | Rôle |
|---|---|---|
| `account.php?onglet=frais` | déclarant ; ancien déclarant qui a encore des données | Liens vers `mileage-profile.php` et, pour un déclarant, `mileage.php` |
| `mileage.php?annee=AAAA` | déclarant ; ancien déclarant : ses déclarations acceptées, en lecture | Sa déclaration : « À déclarer » et « À compléter » |
| `mileage-action.php` | déclarant, sur sa déclaration ; ancien déclarant : `delete_draft` seulement | `save`, `submit`, `delete_draft` |
| `mileage-city.php?cp=NNNNN` | déclarant | Communes du code postal, en JSON |
| `mileage-print.php?id=…` | membre concerné, contrôleur ; déclaration transmise ou acceptée ; jamais « en tant que » | Récapitulatif et renonciation |
| `mileage-admin.php?onglet=eligibilite` | contrôleur | Dates de l'année, filtres, case « Éligible » par date |
| `mileage-admin.php?onglet=declarations` | contrôleur | Liste, détail, contrôle |
| `mileage-admin.php?onglet=baremes` | contrôleur | Tableau par année |
| `mileage-admin.php?onglet=reglages` | contrôleur ; conditions d'ouverture et conservation : `admin` | Siège, délais, missions, informations |
| `mileage-admin.php?onglet=archives` | contrôleur | Recherche par membre et année ; consultation notée au journal |
| `mileage-admin-action.php` | contrôleur | `set_eligibility`, `accept`, `return`, `exclude_trip`, `save_scale`, `copy_scale`, `save_settings`, `save_opening` (`admin` seulement), `set_accounted`, `export` |
| `mileage-profile.php` (lien depuis « Mon compte »), actions `mileage_profile`, `mileage_export` et `mileage_delete` | déclarant lui-même, une fois la fonctionnalité ouverte ; ancien déclarant : copie et suppression seulement ; jamais « en tant que » | Véhicules, ville, copie de ses données |
| `event-action.php`, champ `mileage` | personne pouvant modifier la date | Éligibilité depuis la date |
| `attendance-log.php`, entrées « Frais kilométriques » | contrôleur ; masquées aux organisateurs | Journal d'audit ; les changements d'éligibilité restent visibles avec ceux de la date |

## Réponses d'erreur

| Cas | Réponse |
|---|---|
| Non connecté | redirection vers la connexion |
| Déclaration d'un autre membre | 404, sans révéler son existence |
| Rôle insuffisant | 403 |
| Méthode autre que POST | 405 |
| Version dépassée | retour à la page avec un message, sans écriture |
| Règle non respectée | retour à la page, brouillon conservé, trajets signalés |

## Exports CSV

Déclarations acceptées de l'année seulement, hors archives ; sans les trajets écartés ou faits « Sans ma voiture ». Les km calculés et retenus sont ceux du trajet complet, retour compris.

- **Trajets** : membre, date, lieu, mission, mode, sens, départ, arrivée, km calculés, km retenus, justification, véhicule, puissance, montant.
- **Comptable** : membre, année des trajets, date de renonciation, montant, date de comptabilisation.
