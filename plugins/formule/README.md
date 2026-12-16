# Formules de contrat (plugin GLPI)

Reproduit le modèle « formule » de l'application de ticketing Django :
le type de contrat est un modèle (SLA + critères + forfait) dont chaque contrat hérite.

**Contenu final d'un contrat = critères de la formule + suppléments − exclusions.**

État : **0.4.0**. La version 0.1.0 a été installée et testée sur GLPI 11.0.14 (dev, Docker) : 34 tests fonctionnels
(catalogue, formule, contrat, référence, offre, critère de règle, couverture, P3/P4, escalade, alertes) et rendu des onglets.
La 0.2.0 (onglets à interrupteurs, ajout de critères, catalogue initial) n'a pas encore été testée dans GLPI.

## Ce qui est en place

| Besoin | Où |
|---|---|
| Catalogue des critères (code unique, catégorie, ordre, actif) | Configuration > Intitulés > Critères de service / Catégories de critère (`src/Criterion.php`, `src/CriterionCategory.php`) |
| Catalogue initial : les 24 critères de l'Excel des formules, en 6 catégories | Créés une seule fois à l'installation ou à la mise à jour (`plugin_formule_seed_criteria()` dans `hook.php`) |
| Les 5 formules de l'Excel (STARTER, BRONZE, SILVER, GOLD, PLATINUM) : type de contrat, description, critères inclus | Créées ou réalignées une seule fois, au passage en 0.4.0 (`plugin_formule_apply_excel()` dans `hook.php`) |
| Formule = type de contrat natif + SLM obligatoire, critères inclus, forfait, actif | Onglet « Formule » du type de contrat (`src/Formula.php`) |
| Héritage formule → contrat, suppléments, exclusions, badges | Onglet « Contenu de l'offre » du contrat (`src/ContractOffer.php`) |
| Écran des critères : une carte par catégorie, un interrupteur par critère, compteurs « cochés / total », recherche | `src/CriteriaBoard.php`, commun aux deux onglets |
| Ajouter un critère absent de la liste depuis l'onglet (nom, description) : créé dans le catalogue, puis inclus dans la formule ou ajouté en supplément du contrat | Bouton « Ajouter un critère » de chaque catégorie (droit de créer des intitulés requis) ; code unique déduit du nom |

La description de la formule (couverture, clients visés…) reste dans le champ natif
« Commentaires » du type de contrat. Ce qui est **inclus** se coche dans l'onglet « Formule ».

## Référence : l'Excel des formules

En cas d'écart avec l'ancienne application de ticketing, **l'Excel commercial fait foi** (décision du 16/12/2026).

| Formule | Horaires | Prise en charge | Critères inclus |
|---|---|---|---|
| STARTER (ex-FREE) | 8x5 | 4h | Support N1 / N2, Support N3 expert |
| BRONZE | 8x5 | J+1 | Support N1 / N2, Reporting trimestriel, Gestion des vulnérabilités, Gestion des spares |
| SILVER | 8x5 | 4h | Support N1 / N2, Support N3 expert, Supervision disponibilité, Changements : Mineurs, Reporting trimestriel, Gestion des vulnérabilités, Gestion des spares |
| GOLD | 24x7 | 2h | Support N1 / N2, Support N3 expert, Supervision disponibilité et performance, Analyse logs sécurité, Détection (Basique), Réponse (Guidée), Changements : Standards, Revue firewall (Périodique), Durcissement (Recommandé), Reporting mensuel + Comité trimestriel, Conformité (Partiel), Gestion des vulnérabilités, Gestion des spares |
| PLATINUM | 24x7 | 1h | Support N1 / N2, Support N3 expert, Supervision disponibilité et performance, Analyse logs sécurité (corrélée SOC), Détection (Avancée SOC), Réponse (Active), Changements : Illimités (hors projet), Revue firewall (Trimestrielle), Durcissement (Proactif), Reporting mensuel + Comité trimestriel, Comité de pilotage, Conformité (ISO / PCI / Audit), Gestion des vulnérabilités |

Pas encore dans GLPI : délais par priorité (SLM), forfait de tickets, mode de facturation, engagement contractuel.

### Mise à jour 0.3.0 → 0.4.0

Configuration > Plugins > Formules de contrat : **Mettre à jour**, puis **Activer**. Aucune table ne change. À ce moment-là, une seule fois :

- le critère « Analyse logs sécurité » (GOLD) est ajouté juste avant « Analyse logs sécurité (corrélée SOC) » (PLATINUM) ;
- les 5 types de contrat sont créés, ou retrouvés sous leur nom (le type FREE est renommé STARTER) ;
  leur description et leurs critères inclus sont remplacés par ceux de l'Excel ;
- une formule créée n'a pas de SLM : le choisir dans l'onglet « Formule » (sans SLM, pas de contrôle de couverture ni de SLA) ;
  une formule existante garde son SLM, son forfait et son état actif ;
- les contrats de ces types suivent leur formule : un supplément désormais inclus, ou une exclusion d'un critère
  qui n'est plus inclus, est retiré.

Une formule modifiée ensuite dans GLPI n'est plus réécrite (marqueur `excel_formulas_applied`).

### Mise à jour 0.2.0 → 0.3.0

Configuration > Plugins > Formules de contrat : **Mettre à jour**, puis **Activer**. Aucune table ne change.
Pour que le rattachement fonctionne, chaque contrat doit lister ses équipements (onglet « Éléments » du contrat)
et le ticket doit mentionner l'équipement (section « Éléments » du ticket, ou question « Équipement » du formulaire client).

### Mise à jour 0.1.0 → 0.2.0

Configuration > Plugins > Formules de contrat : **Mettre à jour**, puis **Activer**.
Les 23 critères sont créés à ce moment-là (sauf ceux qui existent déjà, même code ou même nom).
Les tables ne changent pas.
| Type de contrat obligatoire (formule active) | Hook `pre_item_add` / `pre_item_update` du contrat |
| Référence `APT<n>-<JJMM>/COM/<AAAA>`, compteur journalier, figée | `src/Reference.php`, écrite dans le champ natif « Numéro » |
| Critère de règle « Formule du contrat » | Règles métier des tickets (`hook.php`, `src/Coverage.php`) |
| Contrat du ticket déduit de l'équipement : le ticket prend le contrat qui liste l'équipement dans son onglet « Éléments » (contrat non supprimé, non échu, de l'entité du ticket ou d'une entité parente récursive). Un contrat choisi à la main reste prioritaire ; sans équipement couvert, GLPI garde le contrat par défaut de l'entité | Hook `pre_item_add` du ticket (avant les règles métier, donc SLA de la bonne formule) et hook `item_add` de `Item_Ticket` pour un équipement ajouté plus tard à un ticket sans contrat (`src/ItemContract.php`) |
| Blocage hors couverture (client) / marquage (technicien) | Hook `pre_item_add` du ticket (`src/Coverage.php`) |
| Ouverture limitée à P3/P4, escalade P2/P1 justifiée (suivi privé). Le contrôle porte sur la priorité que GLPI enregistrera, y compris celle qu'il recalcule quand l'urgence ou l'impact change ; en cas de refus, l'urgence et l'impact saisis sont aussi abandonnés | Hooks du ticket (`src/Coverage.php`) |
| Client (interface simplifiée) : urgence *Moyenne* (P3) ou *Basse* (P4) seulement, dans la question « Urgence » des formulaires comme à la création du ticket ; les techniciens gardent toutes les urgences | `Coverage::restrictClientUrgency()`, appelé à l'initialisation du plugin |
| Alertes de fin de licence à seuils multiples (5, 3, 1 mois par défaut) | Tâche planifiée `licensealert` (`src/LicenseAlert.php`) |

## Paramétrage dans GLPI (natif)

1. **Entités** : Aptitude (racine) > ESN > clients finaux. Les clients en vente directe sont placés sous Aptitude.
   Un contrat est créé dans l'entité du client final. Le vendeur est l'entité parente.
2. **Calendriers** (Configuration > Calendriers) : « Heures ouvrées », « 24x7 »…
3. **SLM par formule** (Assistance > Niveaux de services) : un SLM « GOLD » avec son calendrier,
   et 8 SLA (TTO et TTR pour P1 à P4).
4. **Formule** : Configuration > Intitulés > Types de contrat > « GOLD » > onglet *Formule*.
5. **Règles métier des tickets**, 8 par formule, sur ce modèle :
   « Formule du contrat = GOLD » ET « Priorité = Très haute » → SLA TTO « GOLD P1 » + SLA TTR « GOLD P1 ».
   Cocher « à la création » et « à la mise à jour » pour que l'escalade recalcule les échéances.
6. **Contrat par défaut de l'entité** (onglet Assistance de l'entité) : rattache le contrat aux tickets du client.
7. **Matrice de priorité** (Configuration > Générale > Assistance) : aucune combinaison
   urgence × impact accessible au client ne doit dépasser *Moyenne* (P3).
   Le plugin ramène à P3 une priorité saisie plus haute, mais la matrice est calculée après son contrôle.
8. **Profils des techniciens** (onglet Assistance, ligne Tickets) : droit « Modifier la priorité » pour escalader
   avec le champ Priorité. Sans ce droit, l'escalade passe par l'urgence et l'impact, avec la même justification.
9. **Ingénieurs affectés** : onglet natif « Utilisateurs » du contrat.
10. **Solutions couvertes** : onglet natif « Éléments » du contrat (licences, ordinateurs, actifs personnalisés).

Correspondance des priorités : P1 = 5 (Très haute) ou 6 (Majeure), P2 = 4 (Haute), P3 = 3 (Moyenne), P4 = 2 (Basse).

## Reste à faire

- [x] Tester sur une instance (installation, onglets, hooks, critère de règle).
- [x] Champ de justification d'escalade (`post_item_form`) : placé dans le formulaire principal du ticket (vérifié dans les gabarits 11 et 12).
- [ ] Recette manuelle dans l'interface (saisie d'une formule, d'un contrat, d'un ticket).
- [ ] Ouverture en P3/P4 pour un technicien sans le droit « Modifier la priorité » : GLPI recalcule la priorité depuis l'urgence et l'impact après le contrôle du plugin, un ticket peut donc s'ouvrir en P2/P1.
- [ ] Envoi réel des alertes de licence : `NotificationTarget` dédié (ESN, client final, managers) et page de réglage des seuils.
- [ ] Alertes pour le matériel (fin de garantie) et les actifs personnalisés.
- [ ] Import Excel des solutions (PhpSpreadsheet est fourni par GLPI) : modèle téléchargeable, contrôle de tout le fichier avant enregistrement, rapport des lignes fautives.
- [ ] Statut « Expiré » automatique à la fin du contrat.
- [ ] Date de fin libre. Aujourd'hui GLPI utilise début + durée en mois.
- [ ] Le collecteur de mails crée les tickets hors couverture en les marquant : décider s'il doit les refuser.
- [ ] Traductions (`locales/`), droits dédiés si `dropdown` / `contract` ne suffisent pas.
