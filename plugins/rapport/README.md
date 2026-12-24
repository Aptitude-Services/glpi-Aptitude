# Rapport – plugin GLPI 11 / 12

Rapports d'intervention Aptitude Support, avec un circuit de validation commun.

| Rapport | Créé depuis | Contenu |
|---|---|---|
| **Curatif** | onglet *Rapport curatif* d'un ticket (un seul par ticket) | Repris automatiquement : description, chronologie (suivis, tâches et solution publics), contrat (celui du ticket, sinon celui qui couvre l'équipement du ticket, avec le plugin Formules), délais TTO/TTR tenus ou dépassés, temps passé (tâches du ticket). Saisi par l'ingénieur : impact, catégorie de cause, analyse, solution, tests, actions de suivi, récurrence, satisfaction client, état de la correction définitive, durée d'interruption (non imprimée, elle sert à la disponibilité du trimestriel). |
| **Préventif** | onglet *Rapports* d'un contrat (une visite = un rapport) | Équipements du contrat et contrôles types actifs proposés d'office. Chaque élément est noté *Conforme*, *À surveiller*, *Non conforme* ou *Sans objet*. Recommandations avec priorité et conclusion. |
| **Trimestriel** | onglet *Rapports* d'un contrat (trimestre + année) | Calculé à partir des curatifs et préventifs **validés** de la période : volumes, délais tenus, disponibilité, causes, corrections, contrôles, état du parc, plan d'action. Saisi : commentaires du plan d'action et synthèse. |

## Circuit

```
Brouillon ──signer et soumettre──▶ À valider ──signer et valider──▶ Validé (figé) ──envoyer──▶ Envoyé ──▶ Reçu ──▶ Signé par le client
    ▲                                  │                                                   (accusé de réception, puis signature)
    └─────────────renvoyer─────────────┘  (avec motif : la signature de l'intervenant est annulée)
```

- Seul un **brouillon** est modifiable.
- **Soumettre** exige la signature de l'intervenant. Le contenu (données reprises de GLPI comprises) est figé dès
  la soumission : le valideur signe exactement ce que l'intervenant a signé.
- **Valider** exige le droit *Valider* et la signature du valideur. Ce n'est **jamais possible pour le rédacteur** du rapport.
- **Envoyer** : chaque destinataire reçoit un **lien personnel** (page publique `front/ack.php`) pour consulter le
  rapport, en accuser réception et le signer. Les liens des envois antérieurs à la 2.2 restent valables.
- La réception peut aussi être saisie par l'équipe (*Marquer comme reçu*).
- **Côté client** (interface simplifiée) : une fois envoyé, le rapport curatif apparaît dans l'onglet
  *Rapport curatif* de son ticket, avec le bouton *Je confirme avoir reçu ce rapport* et le formulaire de signature.
  Son menu a une rubrique *Rapports* > *Curatif*, *Préventif*, *Trimestriel* (rapports envoyés de ses entités).
  Avant l'envoi, le client ne voit rien.

## Signatures électroniques (2.2)

Trois signatures sur chaque rapport, curatif, préventif et trimestriel : **intervenant** (à la soumission),
**valideur** (à la validation), **client** (après l'envoi, par son lien personnel ou depuis GLPI).

- Signature manuscrite tracée à la souris, au doigt ou au stylet. Chaque signataire coche aussi une case de consentement.
  Les intervenants peuvent mémoriser leur signature pour les rapports suivants.
- **Image de signature (2.3)** : au lieu de tracer, chaque signataire (intervenant, valideur, client dans GLPI ou par
  son lien) peut cliquer sur *Importer une image* sous le cadre et choisir le scan ou la photo de sa signature
  (PNG ou JPG, 2 Mo au plus). Le navigateur rend le fond transparent (papier blanc ou gris clair), recadre l'image
  sur l'encre et la place dans le cadre, avec l'étiquette *Image importée · fond blanc retiré*. On peut la compléter
  au stylet, la remplacer ou l'effacer. Une image sans signature lisible (page blanche, fond trop sombre) est refusée.
  Préférer un scan ou une photo bien éclairée, encre foncée.
- L'origine de la signature (tracée ou importée) est enregistrée avec la preuve et notée dans l'historique
  du rapport (*Signé par l'intervenant : … (image importée)*). Elle n'est pas imprimée : une image importée
  s'affiche sur le rapport comme un tracé. Une signature mémorisée garde son origine.
- Le client indique son nom et sa fonction, et choisit *Lu et approuvé* ou *Lu et approuvé, avec réserves* (réserves obligatoires dans ce cas).
  Sa signature vaut accusé de réception.
- Chaque signature enregistre la date (heure locale et UTC), la méthode (compte GLPI ou lien personnel), l'adresse IP,
  le navigateur et l'**empreinte SHA-256 du contenu signé**. Un sceau HMAC (clé GLPI) protège l'enregistrement.
- Le rapport affiche les trois signatures (nom, date, tracé), sans certificat ni empreinte imprimés : ces preuves
  restent enregistrées dans GLPI. Une signature valide n'a pas de mention ; toute modification du rapport après
  une signature, ou toute altération de l'enregistrement, est signalée sur la signature
  (*Contenu modifié après la signature*, *Signature altérée*).
- Marque blanche : le logo de l'ESN (onglet *Rapports* de l'entité) remplace son nom sur la page de garde et
  dans l'en-tête des pages. Il est figé avec le rapport à la soumission.
- Renvoyer un rapport pour correction annule la signature de l'intervenant : il signe à nouveau à la soumission suivante.
- La notification *Rapport – signé par le client* prévient le rédacteur et le valideur (réserves comprises).

## Règles de calcul du trimestriel

- **Un ticket n'est compté que s'il a un rapport curatif validé** (ou envoyé, ou reçu) rattaché au contrat. En brouillon, le trimestriel affiche un avertissement listant les tickets du contrat sans rapport validé. Cette liste n'est jamais transmise au client.
- Un incident est placé dans le trimestre selon la date d'ouverture de son ticket, et une visite selon sa date.
- Disponibilité = 1 − (cumul des durées d'interruption ÷ durée de la période).
- État du parc : la visite la plus récente de la période fait foi pour chaque équipement.
- Plan d'action : recommandations des visites, plus les incidents dont la correction définitive n'est pas terminée (priorité haute).
- Champs comptables (à garder renseignés) : catégorie de cause, durée d'interruption, état de la correction définitive, contrat du curatif, résultat de chaque contrôle et de chaque équipement, recommandations et leur priorité.

## Installation

1. Copier le dossier `rapport` dans `plugins/`.
2. *Configuration > Plugins* : installer, puis activer.
3. *Administration > Profils > (profil) > onglet Rapports* : attribuer les droits.
   - Ingénieurs : Lire, Créer, Modifier. Un profil limité à ses contrats (plugin custombranding) ne crée un
     préventif ou un trimestriel que pour les siens.
   - Responsables : la même chose, plus **Valider**.
   - Clients (profil Self-Service) : **Lire** et **Confirmer la réception** (seuls droits proposés
     sur un profil de l'interface simplifiée). Le client doit se reconnecter.
   - Le profil Super-Admin et le profil utilisé pour l'installation reçoivent tous les droits.
   - **COMEX › Lire** : profil « Direction ». Le droit ne suffit pas : le profil doit être attribué
     à l'utilisateur sur l'**entité racine, en récursif**, et l'entité active doit être la racine.
     Sinon le COMEX est entièrement masqué (pas d'entrée de menu, page en 404). Seul le Super-Admin
     reçoit ce droit à l'installation. Les droits modifiés s'appliquent à la reconnexion.

Menu : rubrique **Rapports** > *Curatif*, *Préventif*, *Trimestriel*, *COMEX*.
4. *Configuration > Intitulés > Rapport* : adapter les **catégories de cause** et les **23 contrôles types**. La liste fournie est un exemple à remplacer par la liste officielle.
5. Vérifier l'adresse d'expéditeur et l'URL de l'application (*Configuration > Générale*) : le lien de confirmation envoyé au client est construit à partir de cette URL.

**Mise à jour** (2.2 → 2.3 : nouvelle colonne `image_source` dans les tables des signatures) : remplacer le dossier,
puis `php bin/console plugin:install rapport -u <admin>`, `php bin/console plugin:activate rapport` et
`php bin/console cache:clear`. Les signatures déjà enregistrées restent valides (origine : tracée).

## Présentation COMEX

*Rapports > COMEX* : le bouton **PowerPoint** d'un trimestriel validé ou envoyé télécharge
`COMEX_<référence>.pptx`, construit sur le modèle de la charte `templates/comex.pptx`.

- 11 diapositives : couverture, synthèse, tickets, engagements, incidents, préventif, réalisations,
  recommandations, feuille de route, plan d'action (une diapositive par tranche de 7 actions), décisions attendues.
- Données : contenu figé du trimestriel. Les **décisions attendues** viennent du tableau « Décisions COMEX » du
  trimestriel ; la colonne **Enjeu (présentation COMEX)** donne le texte sous chaque décision.
- Graphiques natifs, modifiables dans PowerPoint. Polices à installer : Montserrat et Montserrat Light.
- Pour faire évoluer la charte, remplacer `templates/comex.pptx` en gardant ses dispositions 2 (contenu) et 3
  (couverture) et le logo de la première diapositive.

## Mise en page des rapports

Format de la maquette « Rapport curatif » (4 pages A4), le même dans GLPI, à l'impression et dans le PDF :

- page 1 : page de garde (marque, « Document confidentiel », type de rapport, client et site, référence,
  contrat, ticket ou visite, date, intervenant) ;
- curatif : page 2 = sections 01 à 04, page 3 = 05 à 08, page 4 = 09, 10, signatures et annexes ;
- préventif : 01–03, 04, 05–08 ; trimestriel : 01–02, 03–04, 05–06, 07–10 (pas de maquette pour ces deux
  types : découpage proposé) ;
- préventif et trimestriel reprennent les éléments de la maquette : grilles « libellé / valeur », blocs gris
  (synthèse, appréciation, faits marquants), tableaux, cartes d'indicateurs, tableau « Engagement / Objectif /
  Réalisé / Statut » et pastilles d'état (*Conforme*, *À surveiller*, *Non conforme* ; *Atteint*, *Non atteint* ;
  priorité *Haute* en rouge, *Moyenne* en orange) ;
- ticket : sa référence propre au client, « T-00042 » (plugin custombranding 1.2.0), jamais son identifiant
  interne. Elle est lue à l'affichage : les données et les signatures des rapports déjà validés ne changent pas ;
- chaque page : en-tête (marque, document, référence) et pied « <marque> · Document confidentiel », « Page n / N ».
  À l'impression, une page trop longue continue sur la suivante, avec l'en-tête.

## Charte

- Rapports : bleu nuit **#1B2333** et orange **#EE7D22** de la maquette ; polices Inter, Space Grotesk et
  JetBrains Mono, fournies par le plugin (`public/fonts`, licence OFL). Une ESN peut définir sa couleur dans
  l'onglet *Rapports* de son entité (marque blanche).
- Présentation COMEX : couleur institutionnelle **#f58436**, couleur associée **#a85a25**.
- Les entités sont affichées par leur nom seul (« Client Test »), sans le chemin « Root entity > ESN Test > ».

## Limites de cette version

- **COMEX** : la page liste les trimestriels validés ou envoyés de la période, chacun avec sa présentation
  PowerPoint. Les indicateurs consolidés multi-clients et l'export PDF du COMEX ne sont pas encore implémentés
  (`ARCHITECTURE.md`, § 6 et 7).
- Le valideur est toute personne ayant le droit *Valider* (sauf le rédacteur). Le lien hiérarchique « supérieur du rédacteur » n'est pas vérifié.
- Signatures : signature électronique simple (pas de certificat qualifié ni de code à usage unique par e-mail).
  Le PDF scellé côté serveur, avec les signatures, n'est pas encore produit (lot 4) : le client imprime la page en PDF depuis son navigateur.
- La liste des équipements d'un préventif est celle du contrat au moment de la création du rapport.

## Structure

Architecture détaillée (correspondance des 10 sections du curatif, droits, PDF / PPTX, lots) :
[ARCHITECTURE.md](ARCHITECTURE.md).

```
rapport/
├── setup.php              Hooks, onglets, menu, pare-feu de ack.php
├── hook.php               Tables, données initiales, droits, désinstallation
├── src/
│   ├── Report.php         Rapport : droits, circuit, formulaires, recherche
│   ├── Menu.php           Rubrique « Rapports » et ses 4 entrées
│   ├── Comex.php          Accès COMEX (entité racine) et page de synthèse
│   ├── Schema.php         Champs saisis par type
│   ├── Builder.php        Pré-remplissage et calculs
│   ├── Quarterly.php      Calculs du trimestriel
│   ├── Renderer.php       Rendu HTML commun à l'écran et à l'impression
│   ├── ComexDeck.php      Présentation PowerPoint COMEX d'un trimestriel
│   ├── Pptx/              Génération PPTX (paquet, diapositives, graphiques)
│   ├── EntityConfig.php   Code, charte et contacts par entité
│   ├── NotificationTargetReport.php Notifications du circuit
│   ├── CauseCategory.php  Intitulé « Catégories de cause »
│   ├── ControlTemplate.php Intitulé « Contrôles types »
│   └── ProfileTab.php     Onglet des droits sur les profils
├── templates/
│   └── comex.pptx         Modèle PowerPoint de la charte
└── front/
    ├── report.php         Listes Curatif / Préventif / Trimestriel
    ├── report.form.php    Formulaire et actions du circuit
    ├── report.print.php   Version imprimable (PDF par le navigateur)
    ├── report.pdf.php     PDF serveur d'un rapport validé (lot 4, hors service)
    ├── comex.php          Synthèse COMEX (404 hors entité racine)
    ├── comex.pptx.php     Présentation PowerPoint d'un trimestriel (COMEX)
    └── ack.php            Confirmation de réception (public, par jeton)
```
