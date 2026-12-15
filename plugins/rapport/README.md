# Rapport – plugin GLPI 11 / 12

Rapports d'intervention Aptitude Support, avec un circuit de validation commun.

| Rapport | Créé depuis | Contenu |
|---|---|---|
| **Curatif** | onglet *Rapport curatif* d'un ticket (un seul par ticket) | Repris automatiquement : description, chronologie (suivis, tâches et solution publics), contrat (celui du ticket, sinon celui qui couvre l'équipement du ticket, avec le plugin Formules), délais TTO/TTR tenus ou dépassés. Saisi par l'ingénieur : impact, catégorie de cause, cause, solution, tests, actions de suivi, durée d'interruption, état de la correction définitive. |
| **Préventif** | onglet *Rapports* d'un contrat (une visite = un rapport) | Équipements du contrat et contrôles types actifs proposés d'office. Chaque élément est noté *Conforme*, *À surveiller*, *Non conforme* ou *Sans objet*. Recommandations avec priorité et conclusion. |
| **Trimestriel** | onglet *Rapports* d'un contrat (trimestre + année) | Calculé à partir des curatifs et préventifs **validés** de la période : volumes, délais tenus, disponibilité, causes, corrections, contrôles, état du parc, plan d'action. Saisi : commentaires du plan d'action et synthèse. |

## Circuit

```
Brouillon ──soumettre──▶ À valider ──valider──▶ Validé (figé) ──envoyer──▶ Envoyé ──confirmation──▶ Reçu
    ▲                        │
    └───────renvoyer─────────┘  (avec motif)
```

- Seul un **brouillon** est modifiable.
- **Valider** exige le droit *Valider* et n'est **jamais possible pour le rédacteur** du rapport.
- À la validation, le contenu complet est figé en JSON (`frozen_content`). L'affichage, le PDF et l'envoi n'utilisent plus que ce contenu figé.
- **Envoyer** : PDF en pièce jointe, et un lien de confirmation de réception unique pour le client (page publique `front/ack.php`, confirmation par bouton).
- La réception peut aussi être saisie par l'équipe (*Marquer comme reçu*).
- **Côté client** (interface simplifiée) : une fois envoyé, le rapport curatif apparaît dans l'onglet
  *Rapport curatif* de son ticket, avec le bouton *Je confirme avoir reçu ce rapport*. Son menu a une
  rubrique *Rapports* > *Curatif*, *Préventif*, *Trimestriel* (rapports envoyés de ses entités). Avant l'envoi, le
  client ne voit rien.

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
   - Ingénieurs : Lire, Créer, Modifier.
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

## Charte

- Couleur institutionnelle **#f58436**, couleur associée **#a85a25** : couleur par défaut des documents
  (en-tête, titres, filets) et de la présentation COMEX. Une ESN peut définir sa couleur dans l'onglet
  *Rapports* de son entité (marque blanche).
- Les entités sont affichées par leur nom seul (« Client Test »), sans le chemin « Root entity > ESN Test > ».

## Limites de cette version

- **COMEX** : la page liste les trimestriels validés ou envoyés de la période, chacun avec sa présentation
  PowerPoint. Les indicateurs consolidés multi-clients et l'export PDF du COMEX ne sont pas encore implémentés
  (`ARCHITECTURE.md`, § 6 et 7).
- Le valideur est toute personne ayant le droit *Valider* (sauf le rédacteur). Le lien hiérarchique « supérieur du rédacteur » n'est pas vérifié.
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
