# Quickstart: vérifier l'abandon de frais

Ne jamais essayer sur les vraies données. Travailler sur une copie, sans `data/`.

```bash
PHP=/Applications/XAMPP/xamppfiles/bin/php
COPIE="$(mktemp -d)/deizi"
rsync -a --exclude data --exclude .git ./ "$COPIE/"
cd "$COPIE" && mkdir -p data
"$PHP" setup-admin.php
"$PHP" -S localhost:8001 -t . router.php
```

Créer ensuite des comptes fictifs : un artiste, un manager, un organisateur, deux logisticiens et un logisticien signalé mineur. Pendant le pilote, « le membre » des parcours ci-dessous est un logisticien.

## Vérifications automatiques

```bash
"$PHP" tools/mileage-check.php
"$PHP" tools/i18n-check.php
for f in *.php lib/*.php; do "$PHP" -l "$f" || break; done
```

Cas attendus avec le tableau de [spec.md](./spec.md), pour 6 CV :

| Distance annuelle | Montant |
|---|---|
| 1 000 km | 665,00 € |
| 5 000 km | 3 325,00 € |
| 6 000 km | 3 701,00 € |
| 20 000 km | 8 937,00 € |
| 20 001 km | 8 940,45 € |
| 1 000 km, électrique à 20 % | 798,00 € |

## Parcours à essayer

1. **Ouverture** : sans les confirmations de l'administrateur, le membre ne peut pas déclarer.
2. **Éligibilité** : marquer plusieurs dates ; le membre ne voit que les dates éligibles.
3. **Deux listes** : une date sans lieu, non validée ou sans réponse est dans « À compléter », avec chaque raison.
4. **Distances** : Pontivy–Vannes en A/R, puis A ; mode Bus avec le siège ; lieu à Madrid, qui doit demander une saisie manuelle.
5. **Transmission** : essayer sans mode, sans mission, sans renonciation, puis complète ; vérifier le texte et la date.
6. **Délai** : avec une date limite passée, la transmission est refusée ; prolongée, l'avertissement fiscal apparaît.
7. **Contrôle** : renvoyer, écarter un trajet, accepter ; un contrôleur ne peut pas traiter sa propre déclaration.
8. **Confidentialité** : un artiste qui ouvre le récapitulatif d'un autre reçoit une erreur 404 ; un mineur ne peut pas déclarer.
9. **Panne** : services externes coupés, la saisie manuelle fonctionne.
10. **Suppression d'un compte** : le profil et le brouillon disparaissent, la déclaration acceptée reste.
11. **Téléphone** : refaire les parcours 3 à 5 à 390 px de large, dans les quatre langues.
12. **Pilote** : l'onglet « Frais kilométriques » de « Mon compte » apparaît pour un logisticien et un administrateur, et rien ne s'affiche sur l'accueil ; l'onglet est absent pour un artiste, un manager et un organisateur, qui reçoivent une erreur 403 sur `mileage.php`. Un logisticien devenu artiste garde seulement la lecture de ses déclarations acceptées, la copie et la suppression de ses données.
