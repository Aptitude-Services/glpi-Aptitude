# Rapport – plugin GLPI 11 / 12

Rapports d'intervention Aptitude Support, avec un circuit de validation commun.

| Rapport | Créé depuis | Contenu |
|---|---|---|
| **Curatif** | onglet *Rapport curatif* d'un ticket (un seul par ticket) | Repris automatiquement : description, chronologie (suivis, tâches et solution publics), contrat, délais TTO/TTR tenus ou dépassés. Saisi par l'ingénieur : impact, catégorie de cause, cause, solution, tests, actions de suivi, durée d'interruption, état de la correction définitive. |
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
   - Le profil Super-Admin et le profil utilisé pour l'installation reçoivent tous les droits.
4. *Configuration > Intitulés > Rapport* : adapter les **catégories de cause** et les **23 contrôles types**. La liste fournie est un exemple à remplacer par la liste officielle.
5. Vérifier l'adresse d'expéditeur et l'URL de l'application (*Configuration > Générale*) : le lien de confirmation envoyé au client est construit à partir de cette URL.

## Limites de cette version

- **COMEX** (présentation PowerPoint cumulant les trimestriels) : pas encore implémenté. Il faudra ajouter `phpoffice/phppresentation`.
- Le valideur est toute personne ayant le droit *Valider* (sauf le rédacteur). Le lien hiérarchique « supérieur du rédacteur » n'est pas vérifié.
- La liste des équipements d'un préventif est celle du contrat au moment de la création du rapport.

## Structure

```
rapport/
├── setup.php              Hooks, onglets, menu, pare-feu de ack.php
├── hook.php               Tables, données initiales, droits, désinstallation
├── src/
│   ├── Report.php         Rapport : droits, circuit, formulaires, recherche
│   ├── Builder.php        Pré-remplissage et calculs (dont trimestriel)
│   ├── Renderer.php       Rendu HTML commun à l'écran et au PDF
│   ├── CauseCategory.php  Intitulé « Catégories de cause »
│   ├── ControlTemplate.php Intitulé « Contrôles types »
│   └── ProfileTab.php     Onglet des droits sur les profils
└── front/
    ├── report.form.php    Formulaire et actions du circuit
    ├── report.pdf.php     PDF d'un rapport validé
    └── ack.php            Confirmation de réception (public, par jeton)
```
