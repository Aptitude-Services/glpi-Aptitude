# Tableau de bord avancé (advanceddashboard)

Plugin GLPI 12 qui enrichit les **tableaux de bord natifs** de GLPI, sans moteur parallèle :
ses cartes, widgets et filtres s'ajoutent à « Ajouter un widget » de n'importe quel tableau de bord.

## Ce que le plugin ajoute

### Indicateurs comparés à la période précédente

Groupe **Pilotage avancé** dans « Ajouter un widget ». Chaque indicateur affiche sa valeur,
l'écart avec la période précédente de même durée (flèche verte si mieux, rouge si moins bien),
une courbe de tendance (période précédente en pointillés) et l'objectif.

| Carte | Calcul |
|---|---|
| Tickets créés | Tickets ouverts sur la période. |
| Tickets résolus | Tickets dont la date de résolution tombe dans la période. |
| Tickets en cours (backlog) | Tickets ni résolus ni clos à la fin de la période, comparés à la fin de la période précédente. |
| Respect du SLA de résolution | Tickets résolus sur la période avec une échéance de résolution : part résolue avant l'échéance. |
| Respect du SLA de prise en charge | Tickets créés sur la période avec une échéance de prise en charge : part prise en charge avant l'échéance. Les tickets dont l'échéance n'est pas encore passée sont ignorés. |
| Délai moyen de prise en charge | Moyenne du délai de prise en charge des tickets créés sur la période et déjà pris en charge. |
| Délai moyen de résolution | Moyenne du délai de résolution (hors attente) des tickets résolus sur la période. |
| Taux de réouverture | Solutions proposées sur la période qui ont été refusées (ticket rouvert). |
| Résolution directe | Tickets résolus sur la période par un seul technicien, sans mise en attente ni solution refusée. |

Les délais sont ceux calculés par GLPI : en heures ouvrées si l'entité a un calendrier.

**Période** : celle du filtre natif « Date de création » du tableau de bord ; sans filtre, les
30 derniers jours. La période précédente a la même durée et la précède immédiatement.

### Autres cartes

- **Âge des tickets en cours** : répartition par ancienneté (< 24 h, 1 à 3 j, 3 à 7 j, 7 à 30 j, > 30 j).
- **Activité et SLA par client** : par entité, tickets créés, en cours, résolus, délai moyen et SLA.
- **Charge et performance par technicien** : par technicien attribué, mêmes colonnes.
- **Respect des SLA sur 12 mois** : courbes mensuelles du SLA de résolution et de prise en charge.
- **Créations de tickets par jour et par heure** : carte de chaleur.
- **Plugin Rapport** (s'il est actif et que l'utilisateur voit les rapports) :
  rapports d'intervention par statut, causes des incidents relevées dans les curatifs validés ou envoyés.

Les cartes et les lignes des classements renvoient vers la recherche des tickets correspondants.

### Nouveaux types de widgets

Indicateur avec tendance, jauge (zones vert / orange / rouge), carte de chaleur, classement, et pour
les tableaux par profil : **panneau** (liste d'actions, chiffres, onglets, parc), **anneau avec légende**
(répartition, survol de la légende) et **anneau de pourcentage** (repère de l'objectif, état en clair).
L'état (urgent, à surveiller, OK) est toujours donné par une icône et un texte, jamais par la couleur seule.

### Nouveaux filtres

**Contrat**, **Priorité** (choix multiple) et **Fournisseur** (attribué). Ils s'appliquent aussi
aux cartes natives des tickets (et, pour Priorité et Fournisseur, des changements et problèmes).

### Tableau de bord « Pilotage – Direction »

Créé à l'installation, public : il est visible par tout profil ayant le droit de voir les tableaux
de bord. Il est modifiable comme tout tableau de bord, et l'installation ne l'écrase jamais.
Il figure aussi dans « Réinitialiser » pour retrouver sa disposition d'origine.

### Tableaux par profil

Créés à l'installation (et à la mise à jour 1.1.0 s'ils manquent), jamais écrasés ensuite :

| Tableau | Pour | Cartes |
|---|---|---|
| **Vue générale** | Super-Admin, Admin, Supervisor | À traiter, Activité, tickets en cours par statut, tickets créés par catégorie, état du parc, activité par client, parc |
| **Ma journée** | Technician, Hotliner, profils « Ingénieur… » | Mes tickets (onglets à traiter / en retard / en attente / non attribués de mes groupes), Aujourd'hui (tâches planifiées), mes tickets par priorité et par statut, mes délais respectés, parc, mes rapports |
| **Mes demandes et mon parc** | profils dont le nom contient « client » (interface standard) | Mes demandes (avec « Répondre »), parc, statut, catégories, délais, rapports d'intervention (PDF) |

Chaque tableau est partagé avec les profils de l'interface standard dont le nom correspond (bouton
« Partager » du tableau pour ajuster). Un profil sans le droit « Tableau de bord » ne voit que les
tableaux partagés avec lui ; les préférences des utilisateurs ne sont pas modifiées (chacun choisit
son tableau par défaut dans ses préférences). Les clients de l'interface simplifiée gardent l'accueil
du plugin custombranding : GLPI n'y affiche pas de tableau de bord.

« À traiter » regroupe : tickets en retard ou qui dépasseront leur délai dans l'heure, nouveaux tickets
non attribués depuis plus de 2 h, clients sous l'objectif de délai (au moins 5 tickets résolus sur la
période), rapports à valider (droit Valider), contrats sans reconduction tacite à échéance dans les
60 jours ; pour qui peut modifier la configuration, notifications en échec et actions automatiques bloquées.
Les alertes de supervision sont les tickets dont le titre commence par « [Zabbix] » (media type Zabbix → GLPI).

## Objectifs

*Configuration > Plugins > Tableau de bord avancé* (clé à molette, droit de modifier la configuration).

| Objectif | Défaut |
|---|---|
| Respect du SLA de résolution (minimum) | 95 % |
| Respect du SLA de prise en charge (minimum) | 95 % |
| Délai moyen de prise en charge (maximum) | 1 h |
| Délai moyen de résolution (maximum) | 8 h |
| Taux de réouverture (maximum) | 5 % |
| Résolution directe (minimum) | 70 % |

Un minimum est vert à partir de l'objectif, orange jusqu'à 10 points en dessous, rouge au-delà.
Un maximum est vert jusqu'à l'objectif, orange jusqu'à 1,5 fois l'objectif, rouge au-delà.

## Droits et périmètre

Chaque carte ne compte que les tickets que l'utilisateur peut voir : entités actives, droits de son
profil sur les tickets (« Voir tous », « Voir mes tickets », « Voir les tickets de mon groupe »…) et
filtres du tableau de bord. Un profil sans aucun droit de lecture des tickets voit une carte verrouillée.
Les cartes Rapport suivent les règles du plugin Rapport (les profils clients ne voient que les rapports envoyés).

## Limites connues

- Un ticket rouvert perd sa date de résolution : dans l'historique du backlog, il est compté comme
  en cours depuis sa création.
- Les cartes Rapport n'acceptent que les filtres Date de création, Date de modification et Entité :
  les autres filtres natifs se fient au nom de colonnes (`type`, `users_id`) qui n'ont pas le même
  sens dans la table des rapports.
- Le lien vers la recherche n'est pas proposé pour les indicateurs calculés sur les solutions (taux de réouverture).

## Installation

1. Copier le dossier dans `plugins/advanceddashboard`.
2. *Configuration > Plugins* : installer puis activer (ou `php bin/console plugin:install --username=<admin> advanceddashboard`
   puis `php bin/console plugin:activate advanceddashboard`).

Le plugin n'a pas de table. La désinstallation supprime ses objectifs, le tableau « Pilotage – Direction »
et les tableaux par profil ;
les autres tableaux de bord qui utilisaient ses cartes afficheront « carte vide ».

Compatibilité : GLPI 12.0, PHP 8.2 ou plus.
