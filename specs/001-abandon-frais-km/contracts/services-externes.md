# Contrat des services externes

Appels faits par le serveur, en HTTPS, avec un délai de 5 secondes, sans redirection vers un autre domaine. Aucun nom, identifiant ou adresse n'est envoyé. Une erreur n'efface rien et laisse la saisie manuelle possible.

## Communes

`GET https://geo.api.gouv.fr/communes?codePostal={5 chiffres}&fields=nom,code,codesPostaux,centre`

Réponse utilisée : `nom`, `code`, `centre.coordinates` dans l'ordre **longitude, latitude**. Une liste vide signifie « code postal inconnu ».

## Itinéraire

`GET https://data.geopf.fr/navigation/itineraire?resource=bdtopo-osrm&profile=car&optimization=fastest&start={lng},{lat}&end={lng},{lat}&getSteps=false&getBbox=false&distanceUnit=kilometer`

- Réponse utilisée : `distance`, `start`, `end`.
- Rejetée si la distance est absente ou négative, ou si `start` ou `end` s'écarte de plus de 2 km du point demandé.
- La géométrie est ignorée et la taille de la réponse plafonnée.
- Distance simple arrondie au dixième de kilomètre, puis mise en cache.

## Identité et adhésion (seconde livraison)

Service à choisir. Données attendues : identité, adresse, périodes d'adhésion, date de vérification. Une indisponibilité laisse l'état « À vérifier » et bloque seulement l'émission du reçu.
