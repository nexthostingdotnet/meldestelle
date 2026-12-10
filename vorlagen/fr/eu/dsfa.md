# Analyse d'impact relative à la protection des données (trame, art. 35 RGPD) : service interne de signalement

Version générale selon la directive (UE) 2019/1937 – non adaptée au droit national.

{{organisation}} · Date : {{datum}} · Cadre juridique : {{rechtsordnung}}

Cette trame doit être vérifiée et complétée par l'organisation et validée avec le délégué à la protection des données. Elle ne remplace pas une évaluation propre.

## 1. Description du traitement
- Finalité : réception et traitement des signalements au titre de la directive (UE) 2019/1937 via {{kanal_adresse}}.
- Personnes concernées : lanceurs d'alerte, personnes citées, personnes chargées du traitement.
- Données : contenu du signalement, pièces jointes, coordonnées volontaires, numéro de dossier ; éventuellement des catégories particulières selon l'art. 9 RGPD.
- Fonction responsable : {{stelle}}. Règle de suppression : {{loeschfrist}}

## 2. Description technique (préremplie)
- L'application fonctionne dans l'installation Nextcloud existante de {{organisation}}.
- Les signalements et pièces jointes sont stockés de manière chiffrée.
- Clés : lieu de conservation {{schluessel_ort}}. Une clé de secours est conservée séparément.
- L'application n'enregistre pas d'adresses IP. Le journal du serveur web doit être configuré de façon à ne pas enregistrer d'adresses IP [confirmer la configuration].
- Accès anonyme : le lanceur d'alerte reçoit un numéro de dossier et un code. Avec eux, il utilise la boîte sans compte.
- Rôles : personne chargée du traitement (accès aux dossiers attribués), suppléant, administrateur (technique, sans accès au contenu).
- Suppression automatique à l'expiration du délai.
- Les accès aux dossiers sont journalisés.

## 3. Nécessité et proportionnalité
- Base juridique : art. 6, par. 1, point c) RGPD en lien avec les dispositions nationales transposant la directive [indiquer la loi].
- Minimisation des données : champs obligatoires limités au nécessaire, identification facultative.
- Limitation de la conservation : voir la règle de suppression.
- Droits des personnes concernées : informations selon les art. 13 et 14 RGPD, limitations documentées.

## 4. Risques
| Risque | Conséquence possible | Probabilité / gravité | Mesure | Risque résiduel |
|---|---|---|---|---|
| Accès non autorisé | Identité du lanceur d'alerte révélée | [ ] | Chiffrement, concept de rôles | [ ] |
| Réidentification via les journaux | Perte de l'anonymat | [ ] | Journal du serveur web sans IP | [ ] |
| Perte de la clé | Perte de données | [ ] | Clé de secours, sauvegarde | [ ] |
| Fausse accusation | Atteinte à la réputation | [ ] | Examen, confidentialité | [ ] |
| Conservation trop longue | Violation de la limitation de conservation | [ ] | Suppression automatique | [ ] |

## 5. Résultat
[Évaluation globale, risque résiduel, le cas échéant consultation de l'autorité de contrôle (art. 36 RGPD)]

Réexamen de l'analyse : [indiquer la date / périodicité]. Participants : [délégué à la protection des données, représentants du personnel, informatique].
