# Module « Rapports » – architecture technique

Plugin `rapport` (GLPI 11 / 12). Ce document décrit la cible ; la colonne **État** de chaque
tableau distingue ce qui existe, ce qui est livré dans le lot 1 et ce qui reste à faire.

## 1. Principes

- **Un seul plugin, une seule table de rapports.** Curatif, préventif et trimestriel sont des lignes de
  `glpi_plugin_rapport_reports`. Les données saisies sont dans le JSON `data` (décrit par `Schema`) ; les
  données reprises de GLPI sont recalculées tant que le rapport est en brouillon, puis figées à la
  validation (`data.snapshot`, empreinte SHA-256).
- **Le COMEX n'est pas stocké comme un rapport.** C'est une synthèse calculée à la demande à partir des
  trimestriels **validés** de toutes les entités. Aucune ligne COMEX dans la table : rien ne peut fuiter par
  la recherche, les listes, les notifications ou l'API. L'archivage d'un COMEX généré (document GLPI rattaché
  à l'entité racine) est prévu au lot 5.
- **GLPI reste la source.** Tickets, contrats, SLA, entités, utilisateurs, groupes, lieux, fournisseurs,
  sources de demande et formules (plugin `formule`) sont lus, jamais dupliqués avant la validation.
- **Une seule vérification par règle d'accès** : `Report::can*()` pour les rapports, `Comex::canUse()` pour le
  COMEX. Le menu, les pages et les exports appellent ces mêmes fonctions.

## 2. Arborescence

| Fichier | Rôle | État |
|---|---|---|
| `setup.php` | Hooks, menu « Rapports », onglets, pare-feu de `ack.php` | lot 1 |
| `hook.php` | Tables, migrations, droits `plugin_rapport_report` et `plugin_rapport_comex`, désinstallation, restriction de recherche | lot 1 |
| `src/Menu.php` | Rubrique de menu « Rapports » et ses 4 entrées | **lot 1** |
| `src/Comex.php` | Contrôle d'accès COMEX (entité racine), page de synthèse | **lot 1** (squelette) |
| `src/ProfileTab.php` | Onglet « Rapports » des profils : droits rapports + droit COMEX | lot 1 |
| `src/Report.php` | Rapport : droits, circuit, formulaires, recherche | existant |
| `src/Schema.php` | Champs saisis par type, validation, formulaire | existant |
| `src/Builder.php` | Reprise des données GLPI (ticket, SLA, chronologie, contrat) | existant, à compléter (lot 3) |
| `src/Quarterly.php` | Calculs du trimestriel | existant |
| `src/EntityConfig.php` | Code, charte (nom, couleur, logo) et contacts par entité | existant |
| `src/Renderer.php` | Rendu HTML commun écran / impression | existant |
| `src/NotificationTargetReport.php` | Notifications du circuit | existant |
| `src/Export/PdfDocument.php` | PDF serveur : en-tête, pied de page, pagination, confidentialité | lot 4 |
| `src/ComexDeck.php` | Présentation COMEX d'un trimestriel : une méthode par diapositive | **lot 5** (PPTX) |
| `src/Pptx/Deck.php` | Paquet PPTX : reprise du modèle, diapositives, notes, graphiques, enregistrement | **lot 5** |
| `src/Pptx/Slide.php` | Formes, textes, images, tableaux d'une diapositive ; ajustement des textes | **lot 5** |
| `src/Pptx/Chart.php` | Graphiques natifs (barres, anneau, courbes) et leur classeur Excel intégré | **lot 5** |
| `src/Export/Brand.php` | Charte unique pour l'écran, le PDF et le PPTX | lot 4 |
| `front/report.php` | Listes Curatif / Préventif / Trimestriel (`?type=`) | **lot 1** |
| `front/comex.php` | Page COMEX (404 hors entité racine) | **lot 1** |
| `front/report.form.php` | Création par type (`?type=`), formulaire et actions du circuit | **lot 2** |
| `front/report.print.php` | Version imprimable (`Renderer::document()`), PDF par le navigateur | **lot 2** |
| `front/report.pdf.php` | Téléchargement du PDF serveur | existant, hors service jusqu'au lot 4 |
| `front/comex.pptx.php` | Téléchargement de la présentation COMEX d'un trimestriel (404 hors COMEX) | **lot 5** |
| `front/comex.export.php` | Export PDF consolidé du COMEX | lot 5 |
| `front/ack.php` | Confirmation de réception par jeton (public) | existant |
| `templates/comex.pptx` | Modèle PowerPoint de la charte (thème, masques, logo, icônes) | **fourni** (modèle « comex_aptitude ») |

## 3. Navigation

Rubrique de premier niveau **Rapports** (`Menu::SECTOR = 'rapports'`), placée avant *Configuration* :

| Entrée | Destination | Visible si |
|---|---|---|
| Curatif | `front/report.php?type=curatif` | droit Rapports › Lire |
| Préventif | `front/report.php?type=preventif` | droit Rapports › Lire |
| Trimestriel | `front/report.php?type=trimestriel` | droit Rapports › Lire |
| COMEX | `front/comex.php` | `Comex::canUse()` (voir § 5) |

- Chaque liste s'ouvre filtrée sur son type. Les critères restent modifiables, mais la visibilité est imposée
  par le moteur de recherche (entités, statut pour les clients), quel que soit le filtre.
- La création reste contextuelle : curatif depuis l'onglet du ticket, préventif et trimestriel depuis l'onglet
  du contrat, ou via le bouton « Ajouter » de l'entrée de menu, qui ouvre `front/report.form.php?type=<type>` avec
  le seul formulaire de ce type. Sans type, la page propose de choisir le type. Le COMEX n'a pas de lien en dehors
  de son entrée de menu.
- Interface simplifiée (clients) : entrée « Rapports », limitée aux rapports envoyés.
- GLPI met le menu en cache dans la session et ne le recalcule pas au changement d'entité active.
  `plugin_init_rapport()` l'invalide dès que la visibilité du COMEX ne correspond plus à l'entité active.

## 4. Rapport curatif : correspondance données GLPI → 10 sections

*Auto* = repris de GLPI tant que le rapport est en brouillon, puis figé à la validation. *Saisi* = champ `data.*`.

### En-tête

| Donnée | Source | Mode | État |
|---|---|---|---|
| Référence `RPT-CUR-<ESN>-<client>-<année>-NNN` | compteur `glpi_plugin_rapport_sequences` | auto, attribuée à la création | existe |
| Titre de l'incident | `glpi_tickets.name` → `reports.name` | auto | existe |
| Site | `glpi_tickets.locations_id` → `glpi_locations.completename` | auto | lot 3 |
| Équipement / service | `glpi_items_tickets` (+ `data.equipment`) | auto + saisi | existe |
| Statut, priorité du ticket | `glpi_tickets.status`, `priority` | auto | existe |
| Badge de validation | `reports.status`, `date_validation` | auto | existe |
| Dates de rédaction / validation | `reports.date_creation`, `date_submit`, `date_validation` | auto | existe |

### Sections

| # | Section | Données → source | État |
|---|---|---|---|
| 1 | Informations du ticket | Client = `entities_id_esn` ; client final = `entities_id_client` ; ticket = `glpi_tickets.id` ; signalement = `tickets.date` ; intervention = 1re tâche publique (`glpi_tickettasks.begin`) ; clôture = `solvedate` / `closedate` ; contrat = `glpi_contracts.num` + niveau = formule (`glpi_contracttypes.name`, ex. BRONZE) + calendrier du SLM (ex. 8×5) ; site = `locations_id` ; techniciens = `glpi_tickets_users` type 2 + `glpi_groups_tickets` type 2, rôle = titre de l'utilisateur (`usertitles_id`) ou saisi ; équipement = `glpi_items_tickets` ; demandeur = `glpi_tickets_users` type 1 ; canal = `requesttypes_id` ; prestataire = `glpi_suppliers_tickets` type 2, à défaut l'ESN | existe en partie (client, ticket, dates, équipement, intervenant) ; le reste au lot 3 |
| 2 | Respect des SLA | Prise en charge : `time_to_own` vs `takeintoaccountdate` ; résolution : `time_to_resolve` vs `solvedate` ; attente `sla_waiting_duration` ; heures comptées selon le calendrier du SLM (`Builder::slaInfo`) | existe (affiché en section 6, à remonter en 2 au lot 3) |
| 3 | Description et impact | `data.symptoms` (pré-rempli par `tickets.content`), `incident_start`, `interruption`, `degraded_services`, `users_affected` | existe |
| 4 | Chronologie | `Builder::timeline` : ouverture, prise en compte, changements de statut (`glpi_logs`, option 12), suivis et tâches publics, solutions, résolution, clôture | existe |
| 5 | Diagnostic | `data.cause_category` (intitulé *Catégories de cause*), `diag_state`, `diagnosis` | existe |
| 6 | Solution appliquée | `data.workaround_state` / `workaround`, `fix_state` / `fix`, solutions du ticket (`glpi_itilsolutions`) ; horodatage de début `data.workaround_start` / `fix_start` | existe ; horodatages au lot 3 |
| 7 | Tests de validation | `data.tests` (test, résultat) | existe |
| 8 | Temps passé | `data.time_spent` (phase, durée, couverture au contrat / hors contrat) ; pré-remplissage depuis `glpi_tickettasks.actiontime` + catégorie de tâche | existe ; pré-remplissage au lot 3 |
| 9 | Actions de suivi | `data.followups` (action, responsable, échéance, ticket lié) | existe |
| 10 | Clôture et validation | `data.closure_reason`, `client_confirmation`, `client_rep_name` / `role` ; 3 blocs : **Intervenant** (`users_id`, `date_submit`), **Validation hiérarchique** (`users_id_validator`, `date_validation` ; supérieur via `users_id_supervisor`), **Représentant du client** (`received_by` / `users_id_ack`, `date_received`, état en attente / confirmé) | existe (`Renderer::signatures`) |

Mise en page récurrente : mention de confidentialité, référence en pied de page et pagination « Page n / N ».
Ces éléments sont dessinés par `PdfDocument::Header()` / `Footer()` (lot 4) et repris à l'écran par
`Renderer::header()` / `footer()` (déjà en place).

## 5. Droits et visibilité

### Droits de profil (Administration › Profils › onglet Rapports)

| Droit | Valeurs | Usage |
|---|---|---|
| `plugin_rapport_report` | Lire, Créer, Modifier, Purger, **Valider** (1024), **Envoyer** (2048), **Confirmer la réception** (4096) | Curatif, préventif, trimestriel |
| `plugin_rapport_comex` | Lire (consulter et exporter) | COMEX |

### Règles

| Contrôle | Curatif / Préventif / Trimestriel | COMEX |
|---|---|---|
| Profil | `plugin_rapport_report` | `plugin_rapport_comex` › Lire |
| Entité | Entité du rapport : celle du client final, ou celle de l'ESN en mode récursif. Appliquée par GLPI (recherche, `checkEntity`, `canViewItem`) | Habilitation **récursive** du profil actif sur l'entité 0 **et** entité 0 comprise dans les entités actives |
| Clients (sans droit de rédaction) | Rapports envoyés uniquement (`plugin_rapport_addDefaultWhere`) | jamais |
| Menu | entrée visible avec Lire | entrée absente sans les trois conditions |
| URL directe | `Report::check()` → accès refusé | **404** : la page n'existe pas pour l'utilisateur |
| Données agrégées | — | trimestriels validés lus avec la restriction d'entité de GLPI (à la racine : toutes les entités) |

Les trois conditions COMEX sont regroupées dans `Comex::canUse()`. Le droit seul ne suffit pas : un profil
« Direction » attribué sur une ESN ou un client ne voit rien. Le même profil attribué récursivement sur la
racine voit le COMEX, tant que l'entité active est la racine.

## 6. Exports et charte graphique

| Besoin | Choix | Raison |
|---|---|---|
| PDF (tous types) | **TCPDF via `GLPIPDF`** (fourni par GLPI, LGPL-3.0) | Aucune dépendance à ajouter. `Header()` / `Footer()` surchargés pour le logo, la couleur, la référence, « Confidentiel » et « Page n / N ». Polices TTF embarquées (Montserrat, déjà fournie par `custombranding`). Le HTML du PDF reste en tableaux et styles en ligne, comme en v1. |
| PDF, si le rendu TCPDF ne suffit pas | Dompdf 3.x (LGPL-2.1) | Meilleur support CSS. mPDF est écarté : GPL-2.0-only, incompatible avec la licence GPLv3+ du plugin. |
| PPTX COMEX | **Modèle PowerPoint de la charte + génération OOXML** (`ZipArchive` + DOM, extension `zip` déjà exigée) | La charte est garantie par le modèle lui-même (masques, thème, polices, logo). Graphiques natifs DrawingML, modifiables dans PowerPoint ; le classeur embarqué est produit avec PhpSpreadsheet, déjà fourni par GLPI. |
| PPTX, alternative | PhpOffice/PhpPresentation | La version stable 1.2.0 exige PhpSpreadsheet ≤ 4, or GLPI 12 embarque la 5.10. Seule la branche de développement est compatible : à reconsidérer quand une version stable le sera. |

Charte des rapports :

| Rôle | Couleur | Usage |
|---|---|---|
| Couleur institutionnelle | **#f58436** (C0 M59 J88 N0) | aplats, filets, en-tête, barres (`--brand`) |
| Couleur associée | **#a85a25** (C25 M71 J100 N15) | titres et textes de marque sur fond blanc (`--brand-dark`) |
| États | #4d704c (conforme), #a85a25 (à surveiller), #b3261e (non conforme), #5f5f66 (sans objet) | identiques dans le HTML et le PPTX |

`EntityConfig::DEFAULT_COLOR` est l'orange de la charte. Une ESN peut définir sa propre couleur (marque blanche) :
`Renderer` en dérive alors la teinte foncée des textes. Les rapports figés avec l'ancienne couleur par défaut
(`#1f3864`) s'affichent avec la charte. Police : Montserrat, puis les polices système.

Les entités sont affichées par leur **nom seul** (« Client Test »), jamais par leur chemin (« Root entity > ESN Test
> Client Test ») : `EntityConfig::entityName()`, colonnes de recherche sur `glpi_entities.name`, et
`EntityConfig::shortName()` pour les noms complets figés dans les rapports validés auparavant.

Reste à faire (lot 4) : `Brand` pour regrouper ces valeurs, et `PdfDocument` pour un PDF serveur.

### Présentation COMEX (PPTX)

Bouton **PowerPoint** sur chaque trimestriel validé ou envoyé de la page COMEX → `front/comex.pptx.php?id=`.
Mêmes conditions que la page (`Comex::canUse()`), plus `Comex::canExport()` : sinon 404.

`Pptx\Deck` ouvre `templates/comex.pptx`, garde le thème, les masques, les dispositions et les médias, et retire
les diapositives d'exemple. `ComexDeck` construit les diapositives sur les dispositions 3 (couverture) et 2
(contenu), à partir du contenu figé du trimestriel (`snapshot['quarterly']`) et des décisions saisies.

| # | Diapositive | Données |
|---|---|---|
| 1 | Couverture | contrat, client final, période, n° de contrat |
| 2 | Synthèse | état global, 4 KPI, faits marquants, points d'attention |
| 3 | Tickets | volumes par mois (barres), répartition par état (anneau), résolus / ouverts par priorité |
| 4 | Engagements | jauges TTO / TTR / disponibilité, disponibilité mensuelle (courbe), dépassements |
| 5 | Incidents | catégories ITIL (ou causes), équipements, incidents récurrents |
| 6 | Préventif | visites, contrôles, non-conformités, état du parc par site |
| 7 | Réalisations | actions terminées sur le trimestre |
| 8 | Recommandations | matrice impact × effort (gains rapides d'abord), liste des 5 premières |
| 9 | Feuille de route | 4 mois, couloirs par priorité, échéances (en rouge si échues) |
| 10+ | Plan d'action | tableau de 7 lignes par diapositive (« suite » au-delà) |
| dernière | Décisions attendues | tableau « Décisions COMEX » du trimestriel (décision + enjeu), prochain comité |

Les graphiques sont natifs et modifiables (« Modifier les données » : classeur produit avec PhpSpreadsheet). Les
textes sont ajustés sans rendu (réduction de la taille, puis coupure avec « … ») ; les polices Montserrat et
Montserrat Light doivent être installées sur les postes qui ouvrent la présentation.

COMEX consolidé (reste du lot 5) : période = un trimestre ou une année. Contenu : KPI consolidés (volumes, respect des TTO / TTR,
disponibilité, causes principales), tendances sur 4 trimestres, top clients et contrats, risques et plan
d'action, à partir de `Quarterly::compute()` appliqué à chaque contrat puis consolidé.

## 7. Lots

| Lot | Contenu |
|---|---|
| **1 – fait** | Menu « Rapports » et 4 entrées, droit COMEX, `Comex::canUse()`, listes par type, page COMEX (sources de la période), invalidation du menu, document d'architecture |
| **2 – fait** | `report.print.php`, `report.form.php` réaligné sur `Report` v2, création par type |
| 3 | Curatif : sections dans l'ordre du modèle (SLA en 2), champs manquants de la section 1, horodatages de solution, pré-remplissage du temps passé |
| 4 | `Brand` + `PdfDocument` : PDF serveur pour les 3 types, pièce jointe à l'envoi |
| 5 | COMEX : consolidation, KPI, graphiques, exports PDF et PPTX, archivage |
| 6 | Tests fonctionnels (sur le modèle de `formule`), traductions |

Écarts de la v2 corrigés au lot 2 :
- `front/report.form.php` : l'enregistrement passe par `Report::prepareInputForUpdate()` (plus de `saveDetails()`),
  l'envoi transmet la liste des adresses saisies (`emails`) à `send()`, et le bouton « Je confirme avoir reçu ce
  rapport » appelle `confirmReception()` (l'ancien `markReceived()` n'existait plus) ;
- `front/report.print.php` existe : bouton « Imprimer / PDF » du formulaire et lien des notifications.

Reste : `front/report.pdf.php` appelle `generatePdf()` et `getPdfFilename()`, supprimés en v2. Aucun lien n'y mène ;
il sera refait avec `PdfDocument` (lot 4).
