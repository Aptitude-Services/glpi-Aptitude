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
| `src/NotificationTargetReport.php` | Notifications du circuit, lien personnel par destinataire | existant |
| `src/Signature.php` | Signatures électroniques : enregistrement, sceau, état, jetons par destinataire, zone de signature | **2.2** |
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
| `front/ack.php` | Page publique du lien personnel : rapport, accusé de réception, signature du client | **2.2** |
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
| 1 | Informations générales | client final = `entities_id_client` ; contrat (nom · numéro) ; ticket = `glpi_tickets.id` + titre ; type, priorité ; niveau `data.level` ; ouverture `tickets.date` ; prise en charge `takeintoaccountdate` ; résolution `solvedate` ; intervenant ; équipement(s) `data.equipment` (pré-rempli par `glpi_items_tickets`) ; mode d'intervention `data.mode` | existe |
| 2 | Description et impact | `data.incident_start`, `degraded_services` (service impacté), `users_affected`, `symptoms` (pré-rempli par `tickets.content`) ; `interruption` est saisi mais non imprimé (disponibilité du trimestriel) | existe |
| 3 | Chronologie | `data.timeline` pré-rempli par `Builder::timeline` : ouverture, prise en charge, changements de statut (`glpi_logs`, option 12), suivis et tâches publics, solutions, résolution, clôture | existe |
| 4 | Diagnostic | `data.cause_category` (intitulé *Catégories de cause*), `diag_state` (pastille), `diagnosis` (Analyse) | existe |
| 5 | Solution | `data.workaround_state` / `workaround`, `fix_state` / `fix` ; sans détail saisi, solution acceptée du ticket (`glpi_itilsolutions`) | existe |
| 6 | Respect des engagements (SLA) | cible et réalisé de la prise en charge (`time_to_own` / `takeintoaccountdate`) et de la résolution (`time_to_resolve` / `solvedate`), heures comptées selon le calendrier du SLM (`Builder::slaInfo`) ; sans SLA : « Aucun engagement de délai associé à ce ticket » | existe (calculé, hors formulaire) |
| 7 | Tests de validation | `data.tests` (test effectué, résultat attendu, résultat *Conforme* / *Non conforme*) | existe |
| 8 | Temps passé | `data.time_spent` (date, intervenant, tâche, durée) pré-rempli par `Builder::timeSpent` depuis `glpi_tickettasks.actiontime` (catégorie de tâche) ; total | existe |
| 9 | Actions de suivi | `data.followups` (action, responsable, échéance) | existe |
| 10 | Clôture | `closedate` du ticket, `data.recurrence` (*Première occurrence* / *Récurrent*), `satisfaction`, `closure_reason` | existe |
| — | Signatures, annexes | **Intervenant** (`users_id`, `date_submit`), **Validé par** (`users_id_validator`, `date_validation`), **Pour le client** (`client_rep_name`, `client_rep_role`, « Lu et approuvé ») ; `data.annexes` | existe (`Renderer::signatures`) |

Mise en page : maquette « Rapport curatif » (Design.html, 4 pages A4). Page de garde, puis une feuille par page
(`Renderer::pageGroups()` : 01–04, 05–08, 09–10 avec signatures et annexes), chacune avec l'en-tête (marque, type de
document, référence) et le pied « <marque> · Document confidentiel », « Page n / N ». Les mêmes feuilles sont
affichées dans GLPI (`Renderer::body()`) et dans la page imprimable (`Renderer::document()`) ; à l'impression le
pied est dessiné dans la marge basse (`@page`) et compte les pages réelles, et l'en-tête est répété si une feuille
déborde. Le PDF serveur (lot 4) devra reprendre ce découpage.

Le préventif (`Renderer::preventif()`, 01 Contexte, 02 Équipements, 03 Synthèse, 04 Contrôles réalisés,
05 Opérations, 06 Anomalies et recommandations, 07 Indicateurs, 08 Suite à donner) et le trimestriel
(`Renderer::trimestriel()`) utilisent les mêmes briques que le curatif : `cells()`, `block()`, `table()` avec
largeurs de colonnes, `kpi()` (carte avec pastille `objective()`), `targetTable()` (« Engagement / Objectif /
Réalisé / Statut », comme le tableau SLA) et `priorityBadge()`. Les sections du formulaire du préventif portent
les mêmes numéros (`Schema::preventif()`).

## 5. Droits et visibilité

### Droits de profil (Administration › Profils › onglet Rapports)

| Droit | Valeurs | Usage |
|---|---|---|
| `plugin_rapport_report` | Lire, Créer, Modifier, Purger, **Valider** (1024), **Envoyer** (2048), **Confirmer la réception et signer** (4096) | Curatif, préventif, trimestriel |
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

## 5 bis. Signatures électroniques

| Table | Contenu |
|---|---|
| `glpi_plugin_rapport_signatures` | Une ligne par signature : rôle (`author`, `validator`, `client`), signataire, décision et réserves, image PNG et son origine (`image_source` : `drawn`, `imported`, depuis la 2.3), méthode (`session`, `link`), empreinte du contenu, IP, navigateur, date UTC, sceau, annulation |
| `glpi_plugin_rapport_recipients` | Destinataires d'un envoi et leur jeton personnel (64 caractères hexadécimaux) |
| `glpi_plugin_rapport_usersignatures` | Signature mémorisée de chaque intervenant, et son origine (`image_source`) |

- **Empreinte** : `Report::computeContentHash()` couvre la référence, le type, l'intitulé, le ticket, le contrat,
  les entités, la période, le rédacteur et les données (contenu figé compris), **hors** nom du valideur et date
  de validation. Les trois signataires signent donc la même empreinte.
- **Figement** : le contenu repris de GLPI est figé à la soumission (`Report::hasFrozenSnapshot()`) ; la validation
  ajoute seulement le valideur et l'empreinte de validation (`fingerprint`).
- **État** (`Signature::state()`) : `valid` si l'empreinte signée égale l'empreinte actuelle et que le sceau est bon ;
  `outdated` si le rapport a changé depuis ; `altered` si l'enregistrement a été modifié (sceau HMAC-SHA256 avec la clé GLPI).
- **Image** : `Signature::sanitizeImage()` ré-encode le PNG avec GD (taille, dimensions, nombre minimal de points tracés) ;
  aucun contenu fourni par le client n'est affiché sans ce ré-encodage.
- **Image importée (2.3)** : traitée dans le navigateur (`Signature::padScript()`) : PNG ou JPG de 2 Mo au plus, réduit à
  1 600 px, luminance du papier prise au 75e centile, pixels plus clairs que (papier − 30) transparents, opacité
  progressive jusqu'à (papier − 120), recadrage sur l'encre, puis dessin dans le cadre. Le serveur reçoit le cadre en PNG,
  contrôlé par `sanitizeImage()` comme un tracé ; le fichier d'origine n'est jamais envoyé (champ fichier sans `name`).
  Le champ caché `signature_source` donne l'origine (`Signature::source()` : `imported`, sinon `drawn`).
- **Origine et sceau** : `image_source` n'entre dans le sceau que pour une image importée ; les signatures tracées, dont
  celles d'avant la 2.3, gardent exactement le même sceau. Changer l'origine en base rend la signature « altérée ».
  L'origine est notée dans l'historique (« (image importée) ») mais n'est pas imprimée.
- **Lien personnel** : `NotificationTargetReport::addAdditionnalUserInfo()` crée un jeton par destinataire à l'envoi
  (GLPI construit alors un message par destinataire). `Report::findByToken()` accepte aussi l'ancien jeton commun (`ack_token`).
- **Page publique** `front/ack.php` (sans session, pare-feu `STRATEGY_NO_CHECK`) : accusé de réception, puis signature.
  Réponses `no-store`, `noindex`, `Referrer-Policy: no-referrer`.
- **Journal** : chaque signature ajoute une ligne à l'historique du rapport. La notification `sign` prévient le rédacteur et le valideur.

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

Ces couleurs servent à la présentation COMEX. Les rapports HTML / PDF suivent la maquette « Rapport curatif » :
bleu nuit #1B2333, orange #EE7D22 (`Renderer::DESIGN_ACCENT`, utilisé à la place de `EntityConfig::DEFAULT_COLOR`),
pastilles d'état de la maquette, polices Inter, Space Grotesk et JetBrains Mono servies par le plugin
(`public/fonts`, licence OFL). Une ESN peut définir sa propre couleur (marque blanche) : elle remplace l'orange.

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
| 4 | `Brand` + `PdfDocument` : PDF serveur pour les 3 types, signatures et certificat compris, PDF scellé, pièce jointe à l'envoi |
| 5 | COMEX : consolidation, KPI, graphiques, exports PDF et PPTX, archivage |
| 6 | Tests fonctionnels (sur le modèle de `formule`), traductions |

Écarts de la v2 corrigés au lot 2 :
- `front/report.form.php` : l'enregistrement passe par `Report::prepareInputForUpdate()` (plus de `saveDetails()`),
  l'envoi transmet la liste des adresses saisies (`emails`) à `send()`, et le bouton « Je confirme avoir reçu ce
  rapport » appelle `confirmReception()` (l'ancien `markReceived()` n'existait plus) ;
- `front/report.print.php` existe : bouton « Imprimer / PDF » du formulaire et lien des notifications.

Reste : `front/report.pdf.php` appelle `generatePdf()` et `getPdfFilename()`, supprimés en v2. Aucun lien n'y mène ;
il sera refait avec `PdfDocument` (lot 4).
