# Formules de contrat (plugin GLPI)

Reproduit le modèle « formule » de l'application de ticketing Django :
le type de contrat est un modèle (SLA + critères + forfait) dont chaque contrat hérite.

**Contenu final d'un contrat = critères de la formule + suppléments − exclusions.**

État : **0.6.0** (testée sur la pile locale GLPI 12, Docker). La version 0.1.0 a été installée et testée sur GLPI 11.0.14 (dev, Docker) : 34 tests fonctionnels
(catalogue, formule, contrat, référence, offre, critère de règle, couverture, P3/P4, escalade, alertes) et rendu des onglets.
La 0.2.0 (onglets à interrupteurs, ajout de critères, catalogue initial) n'a pas encore été testée dans GLPI.

## Ce qui est en place

| Besoin | Où |
|---|---|
| Catalogue des critères (code unique, catégorie, ordre, actif) | Configuration > Intitulés > Critères de service / Catégories de critère (`src/Criterion.php`, `src/CriterionCategory.php`) |
| Catalogue initial : les 24 critères de l'Excel des formules, en 6 catégories | Créés une seule fois à l'installation ou à la mise à jour (`plugin_formule_seed_criteria()` dans `hook.php`) |
| Les 5 formules de l'Excel (STARTER, BRONZE, SILVER, GOLD, PLATINUM) : type de contrat, description, critères inclus | Créées ou réalignées une seule fois, au passage en 0.4.0 (`plugin_formule_apply_excel()` dans `hook.php`) |
| Formule = type de contrat natif + SLM obligatoire, critères inclus, forfait, actif | Onglet « Formule » du type de contrat (`src/Formula.php`) |
| Accès aux formules : entrée « Types de contrats » dans le menu Gestion, juste après « Contrats » (droit de lire les intitulés requis). Une fois sur la page, GLPI surligne *Configuration > Intitulés*, comme pour tout intitulé | Hooks `menu_toadd` (`setup.php`) et `redefine_menus` (`plugin_formule_redefine_menus()` dans `hook.php`) |
| Héritage formule → contrat, suppléments, exclusions, badges | Onglet « Contenu de l'offre » du contrat (`src/ContractOffer.php`) |
| Forfait de tickets : celui de la formule, sauf nombre saisi sur le contrat (vide des deux côtés = illimité). Chaque ticket rattaché au contrat, le plus souvent par son équipement, en consomme un. Le client est prévenu quand il crée le dernier ; ensuite la création est refusée, avec la raison dans le formulaire. Notre équipe peut toujours créer un ticket, et il compte aussi. Comptés : les tickets du contrat, hors corbeille, depuis le début du contrat ou son dernier renouvellement (tacite reconduction). Un ticket sans contrat n'est ni compté ni refusé. L'onglet « Contenu de l'offre » du contrat montre les tickets utilisés et restants | `src/TicketQuota.php` ; `public/js/ticketquota.js` affiche le refus et l'avertissement dans le formulaire du portail |
| Personnaliser le contrat d'un client (cocher un critère hors formule, en exclure un, créer un critère sur mesure, forfait) : super-administrateur seulement (profil qui peut modifier les profils, au sens de GLPI : Super-Admin). Les autres comptes, admin Aptitude comme compte client (utilisateur ou admin d'une entité), voient l'onglet grisé, sans bouton Enregistrer, même avec le droit de modifier les contrats ; un envoi forcé est refusé | `ContractOffer::canEditOffer()` |
| Écran des critères : une carte par catégorie, un interrupteur par critère, compteurs « cochés / total », recherche | `src/CriteriaBoard.php`, commun aux deux onglets |
| Ajouter un critère absent de la liste depuis l'onglet (nom, description) : créé dans le catalogue, puis inclus dans la formule ou ajouté en supplément du contrat | Bouton « Ajouter un critère » de chaque catégorie (droit de créer des intitulés requis) ; code unique déduit du nom |
| Une grille SLA par formule : couverture 8x5 (horaires, pause facultative non comptée dans les délais, 5 jours ouvrés au plus) ou 24x7, et délais P1–P4 de réponse, d'intervention et de résolution | Onglet « Objectifs SLA » du SLA (`src/SlaObjective.php`, enregistré par `front/slaobjective.form.php`) |
| Ce que GLPI utilise, tenu à jour à chaque enregistrement : calendrier « Couverture <SLA> » (8x5) ou aucun (24x7), SLA GLPI « Temps de prise en charge » (délai de réponse) et « Temps de résolution » par priorité, règles métier « SLA <formule> – P<n> (<priorité>) » (à la création et à la mise à jour du ticket) | `SlaObjective::store()` ; une case vide supprime son SLA GLPI. Le délai d'intervention n'a pas d'équivalent GLPI : il est seulement enregistré |
| Liste des SLA : colonnes Nom et Couverture, filtre Couverture (8x5 / 24x7) | Option de recherche 31501 (`src/SlmCoverage.php`) |
| « Niveaux de services » s'appelle « SLA » (français), sans toucher au cœur | Traduction locale `files/_locales/core_formule/fr_FR.php`, écrite à l'installation, supprimée à la désinstallation |
| Fiche d'un SLA : onglets horizontaux « Objectifs SLA » puis « Historique » ; onglets natifs « Niveau de service », « SLA », « OLA » et « Tous » masqués (le formulaire de création reste natif) | `public/css/slm.css`, `public/js/slm.js`, chargés sur les pages des SLA seulement (`plugin_formule_slm_page()` dans `setup.php`) |
| Statut d'un contrat calculé, jamais saisi : **Actif** (dernier jour inclus ; toujours en tacite reconduction, avec la fin de la période en cours), **Expiré**, **À venir**, **À compléter** (date de début ou durée manquante). Calculé à chaque lecture : juste sans tâche planifiée ni ouverture du contrat. Le statut natif de GLPI n'est plus enregistré (valeurs existantes gardées en base) et sa colonne est remplacée | `src/ContractStatus.php` (même règle en PHP et en SQL), colonne et filtre 31511 |
| Liste des contrats sans la colonne « Coût - Coût total » de GLPI, retirée de toutes les vues à l'installation, une seule fois (la remettre dans GLPI est respecté) | `plugin_formule_remove_contract_cost_column()` dans `hook.php` |
| « Date de fin » dans la fiche contrat, après la durée : la choisir calcule la durée, changer la date de début ou la durée la recalcule. Rien de plus n'est enregistré (GLPI garde la date de début et la durée en mois) : une date de fin entre deux mois est ramenée au dernier jour du nombre de mois le plus proche (120 au plus), avec un message. Absente pour un compte qui ne peut pas modifier le contrat | `templates/contract_end_date.html.twig`, même règle que `src/ContractStatus.php` |
| Alertes avant la fin d'un contrat, puis le dernier jour (5, 3 et 1 mois avant par défaut) : une notification par échéance, active ou non. À notre équipe ; aux administrateurs du client aussi si la case du contrat est cochée | `src/ContractAlert.php`, `src/NotificationTargetContractAlert.php`, tâche `contractalert` |
| Onglet « SLA » du contrat, en lecture seule, aussi pour les clients : couverture, heures d'intervention et délais P1–P4 de la formule | `src/ContractSla.php`, `templates/contract_sla.html.twig` ; se règle dans l'onglet « Objectifs SLA » du SLA |
| Ingénieurs responsables d'un contrat : assignés d'office à ses tickets et prévenus (voir ci-dessous) | Bas de la fiche contrat, colonne et filtre « Responsable » (31521), absents pour un compte client (`src/ContractEngineer.php`) |
| « Commentaires » en dernier dans la fiche contrat, après « Période d'alerte » | `templates/contract_info.html.twig` |
| Échéances de ces alertes réglées par entité, super-administrateur seulement (profil qui peut modifier les profils) | Onglet « Échéances des contrats » de l'entité (`src/ContractAlertSetting.php`, enregistré par `front/contractalertsetting.form.php`) |

### Ingénieurs responsables

- **Désigner** : fiche du contrat, champ *Responsable*, un ou plusieurs. Proposés : les
  utilisateurs actifs de l'équipe (habilités sur l'entité racine) dont le profil peut être en charge d'un
  ticket. Réservé à ceux qui modifient les contrats et voient tous les tickets : un ingénieur
  limité à ses tickets ne se donne pas ceux d'un autre. Chaque changement est noté dans l'historique.
- **Invisible pour le client** : ni le champ de la fiche, ni la colonne, ni le filtre ; les lignes de l'historique du
  contrat qui nomment un responsable sont retirées (plugin custombranding).
- **Nouveau ticket** : les ingénieurs des contrats liés sont assignés, à défaut ceux du contrat de
  l'équipement, puis du contrat par défaut de l'entité, puis de tous les contrats en cours de l'entité. Le ticket
  passe « En cours (attribué) », sans compter comme pris en charge : le délai de réponse court toujours.
- **Toujours un ingénieur** : il suffit que le client ait un contrat en cours et que chaque contrat ait un ingénieur. Un contrat sans ingénieur actif
  affiche un avertissement dans sa fiche : ses tickets ne sont assignés à personne. Dès qu'un ingénieur y est
  choisi, ses tickets non résolus lui reviennent.
- **Jamais demandé** : le formulaire de création de l'équipe n'a plus *Attribué à*, où GLPI met d'office la
  personne qui crée le ticket ; une ligne *Ingénieur* explique qui sera assigné. Un groupe ou un fournisseur prévu par
  le gabarit de ticket est gardé. Sur un ticket existant, *Attribué à* reste modifiable. Seule exception : un gabarit
  qui rend ce champ obligatoire le garde (`templates/ticket_engineer.html.twig`).
- **Ticket créé par l'équipe** : l'équipement n'est pas demandé (c'est le client qui le choisit dans son formulaire).
  Le ticket va à l'ingénieur du contrat par défaut du client choisi dans *Entité*, sinon à ceux de tous ses contrats en
  cours.
- **Prévenir** : une seule notification GLPI « Nouvel utilisateur dans les assignés ». Il faut les
  notifications actives, celle-ci active, et une adresse dans la fiche de l'ingénieur. La fiche contrat
  affiche un avertissement si GLPI ne peut pas prévenir.
- **Contrat choisi ou corrigé ensuite** : ses ingénieurs sont assignés et prévenus. Tant que personne n'a pris
  le ticket en charge, ceux des autres contrats en sont retirés.
- **Ingénieurs changés dans le contrat** : ses tickets non résolus suivent, sans message. Un ticket garde
  toujours au moins un assigné ; un ticket résolu ne change pas.
- **Qui voit quoi** : plugin custombranding, carte *Profils de l'équipe*, *Ses tickets seulement*.

### Alertes de fin de contrat

Il faut les notifications de GLPI actives (*Configuration > Notifications*), une adresse d'administrateur et la tâche
planifiée de GLPI (cron, *Configuration > Actions automatiques > contractalert*, chaque jour).

- **Choisir les échéances** : *Administration > Entités*, une entité, onglet *Échéances des contrats*. Quatre cases, et un bouton « + »
  pour en ajouter (12 échéances au plus), de 1 à 60 mois avant la fin, et le dernier jour. Sans réglage propre, une entité suit son entité parente ; l'entité racine sert donc
  de réglage général. Tout vider = aucune alerte pour cette entité. Chaque changement est noté dans l'historique de l'entité.
- **Effet d'un changement** : immédiat sur les contrats concernés. Les alertes à venir sont recalculées, celles déjà parties ne
  repartent pas. Un contrat déjà entré dans une nouvelle échéance (60 jours au plus) est signalé au prochain passage de la tâche,
  seulement s'il n'a encore franchi aucune échéance de la période.
- **Nouvelle échéance** : sa notification (« Contrat – 6 mois avant la fin ») est créée active, avec les modèles et les
  destinataires d'une notification d'échéance existante.
- **Activer ou désactiver une échéance pour toutes les entités** : *Configuration > Notifications*, « Contrat – 5 mois avant la fin », etc. Texte et
  destinataires s'y règlent aussi. Sans la case « Prévenir aussi le client », aucun compte client ne reçoit rien, même membre
  d'un profil ou d'un groupe destinataire.
- **Une seule fois** : une ligne par contrat, dernier jour et échéance (`glpi_plugin_formule_contractalerts`), marquée avant l'envoi.
- **Rattrapage** : une échéance non envoyée (tâche arrêtée, notifications coupées, aucun destinataire) reste en attente 60 jours.
  Si plusieurs sont en retard pour un contrat, seule la plus proche de la fin part.
- **Contrat déjà proche de sa fin** : les échéances passées quand il est enregistré ne partent pas.
- **Dates modifiées** : échéances recalculées aussitôt. En tacite reconduction, chaque période a les siennes.
- L'état de chaque échéance s'affiche sur la fiche du contrat, pour notre équipe.

Les alarmes de contrat de GLPI (*Entités > Notifications > Alarmes sur les contrats*) sont indépendantes : les laisser
désactivées pour ne pas recevoir deux fois l'information. En tacite reconduction, GLPI affiche sa propre « date de
reconduction » d'après la durée ; le plugin suit la périodicité de renouvellement si elle est renseignée.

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

Grille de départ de chaque SLA (celle de l'application, identique pour les 5 formules ; à ajuster dans l'onglet) :

| Priorité | Délai de réponse | Délai d'intervention | Délai de résolution |
|---|---|---|---|
| P1 | 30 min | 2 h | 2 h |
| P2 | 30 min | 3 h | 4 h |
| P3 | 2 h | 4 h | 8 h |
| P4 | 4 h | 8 h | 24 h |

Pas encore dans GLPI : mode de facturation, engagement contractuel.

### Mise à jour 0.10.0 → 0.10.1

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin). L'activité d'un contrat (Support N2 ou N3) est
retirée, en attendant une nouvelle définition : ni champ, ni choix obligatoire à la création, ni colonnes et filtres
(options 31512 à 31519 : activité, éditeur et escalade, produit et équipe N3), ni ligne dans le courriel d'alerte de fin. Les
colonnes quittent les vues de la liste, personnelles comprises. Les valeurs déjà saisies restent dans la table
`glpi_plugin_formule_contractinfos`, sans être lues. Les critères « Support N1 / N2 » et « Support N3 expert » des formules ne
changent pas.

### Mise à jour 0.9.0 → 0.10.0

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin). Le forfait de tickets n'est plus informatif :
une fois épuisé, le client ne peut plus créer de ticket sur ce contrat. Saisir le forfait de chaque formule (onglet
« Formule » du type de contrat) : ses contrats le suivent, y compris les contrats existants. Un contrat dont le nombre
était différent de celui de sa formule le garde ; vider le champ pour qu'il suive la formule. Sans forfait saisi, rien ne
change. Les tickets déjà créés comptent : vérifier « Utilisés / restants » sur chaque contrat juste après la mise à jour.

### Mise à jour 0.8.1 → 0.9.0

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin). L'onglet « Objectifs SLA » a une ligne
« Pause » pour les couvertures 8x5. Les couvertures déjà enregistrées n'ont pas de pause : la saisir, puis enregistrer.
Les nouveaux tickets en tiennent compte ; les échéances déjà posées ne sont pas recalculées.

### Mise à jour 0.8.0 → 0.8.1

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin). La catégorie de critères « Supervision &
Monitoring », deux fois le même mot, s'appelle « Supervision ». Les critères, les formules et les contrats ne changent pas.

### Mise à jour 0.7.x → 0.8.0

`plugin:install` crée la table `glpi_plugin_formule_contractengineers` et ajoute la colonne « Ingénieurs
responsables » à la liste des contrats. Aucun contrat n'a de responsable au départ : rien ne change avant le choix.

### Mise à jour 0.7.0 → 0.7.1

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin). La colonne « Coût - Coût total » quitte la
liste des contrats, vues personnelles comprises. Les coûts enregistrés ne changent pas.

### Mise à jour 0.5.0 → 0.6.0

`plugin:install` puis `plugin:activate` (la mise à jour désactive le plugin), puis `cache:clear`. Les contrats existants
passent « À qualifier » (activité retirée en 0.10.1).

### Mise à jour 0.4.0 → 0.5.0

Configuration > Plugins > Formules de contrat : **Mettre à jour**, puis **Activer** (ou `plugin:install` puis `plugin:activate`
en console), puis `cache:clear` pour le nouveau libellé « SLA ». Trois tables sont créées. À ce moment-là :

- chaque formule de l'Excel encore **sans SLA** en reçoit un, à son nom (un SLA du même nom déjà créé à la main est repris) :
  couverture de l'Excel (STARTER, BRONZE, SILVER : 8x5 du lundi au vendredi, 08:00–17:00 ; GOLD, PLATINUM : 24x7),
  grille de départ ci-dessus, SLA GLPI et règles métier créés ;
- une formule **déjà reliée à un SLA** le garde tel quel : ouvrir son onglet « Objectifs SLA » et **Enregistrer**
  crée calendrier, SLA GLPI et règles ;
- les règles générées sont remises d'aplomb (noms, SLA) à chaque mise à jour du plugin.

À la désinstallation, les règles générées et le libellé « SLA » sont retirés ; les SLA, SLA GLPI et calendriers restent.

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
| Critère de règle « Formule du contrat ». Ticket sans contrat connu : formule du contrat en cours de l'entité ; s'il y en a plusieurs, celle dont l'échéance est la plus proche (à égalité, la 24x7). Le contrat n'est pas rattaché au ticket, et l'ouverture hors des heures couvertes n'est pas bloquée pour autant | Règles métier des tickets (`hook.php`, `src/TicketSla.php`) |
| Contrat rattaché à un ticket déjà ouvert (à la main, ou par un équipement ajouté) : ses délais remplacent les précédents, comptés depuis l'ouverture du ticket. Un SLA ou une échéance choisis à la main restent ; un ticket résolu ne change pas | Hooks `item_add` et `item_purge` de `Ticket_Contract` (`src/TicketSla.php`) |
| Contrat du ticket déduit de l'équipement : le ticket prend le contrat qui liste l'équipement dans son onglet « Éléments » (contrat non supprimé, non échu, de l'entité du ticket ou d'une entité parente récursive). Un contrat choisi à la main reste prioritaire ; sans équipement couvert, GLPI garde le contrat par défaut de l'entité | Hook `pre_item_add` du ticket (avant les règles métier, donc SLA de la bonne formule) et hook `item_add` de `Item_Ticket` pour un équipement ajouté plus tard à un ticket sans contrat (`src/ItemContract.php`) |
| Blocage hors couverture (client) / marquage (technicien). La pause d'une couverture 8x5 ne bloque pas : le ticket est accepté, son délai démarre à la reprise | Hook `pre_item_add` du ticket (`src/Coverage.php`) |
| Ouverture limitée à P3/P4, escalade P2/P1 justifiée (suivi privé). Le contrôle porte sur la priorité que GLPI enregistrera, y compris celle qu'il recalcule quand l'urgence ou l'impact change ; en cas de refus, l'urgence et l'impact saisis sont aussi abandonnés | Hooks du ticket (`src/Coverage.php`) |
| Client (interface simplifiée) : urgence *Moyenne* (P3) ou *Basse* (P4) seulement, dans la question « Urgence » des formulaires comme à la création du ticket ; les techniciens gardent toutes les urgences | `Coverage::restrictClientUrgency()`, appelé à l'initialisation du plugin |
| Alertes de fin de licence à seuils multiples (5, 3, 1 mois par défaut) | Tâche planifiée `licensealert` (`src/LicenseAlert.php`) |

## Paramétrage dans GLPI (natif)

1. **Entités** : Aptitude (racine) > ESN > clients finaux. Les clients en vente directe sont placés sous Aptitude.
   Un contrat est créé dans l'entité du client final. Le vendeur est l'entité parente.
2. **Calendriers** (Configuration > Calendriers) : « Heures ouvrées », « 24x7 »…
3. **SLA par formule** (Configuration > SLA) : onglet *Objectifs SLA* du SLA « GOLD » ; le plugin tient
   le calendrier, les SLA GLPI (prise en charge et résolution, P1 à P4) et les règles métier.
4. **Formule** : Gestion > Types de contrats (ou Configuration > Intitulés > Types de contrat) > « GOLD » > onglet *Formule* (choisir son SLA).
5. **Règles métier des tickets** : générées, 6 par formule (une par priorité GLPI), sur ce modèle :
   « Formule du contrat = GOLD » ET « Priorité = Très haute » → SLA « GOLD – P1 – Délai de réponse » + « GOLD – P1 – Délai de résolution »,
   à la création et à la mise à jour (l'escalade recalcule les échéances). Ne pas les modifier à la main.
6. **Contrat par défaut de l'entité** (onglet Assistance de l'entité) : rattache le contrat aux tickets du client.
   Facultatif pour les SLA : sans lui, un ticket sans équipement prend les délais d'un contrat en cours du client.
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
- [x] Statut « Expiré » automatique à la fin du contrat.
- [ ] Date de fin libre. Aujourd'hui GLPI utilise début + durée en mois.
- [ ] Le collecteur de mails crée les tickets hors couverture en les marquant : décider s'il doit les refuser.
- [ ] Traductions (`locales/`), droits dédiés si `dropdown` / `contract` ne suffisent pas.
- [ ] Délai d'intervention : enregistré seulement ; à brancher (OLA, tâche planifiée ou rapport) quand son usage sera décidé.
- [ ] Après désinstallation puis réinstallation, les SLA déjà créés gardent leurs SLA GLPI mais perdent leur grille : enregistrer chaque onglet « Objectifs SLA ».
