# Custom Branding – plugin GLPI 10 / 11 / 12

Personnalise l'identité visuelle de GLPI **sans modifier le cœur** de l'application :

- nom de l'application (GLPI 11/12) : remplace « GLPI » dans le titre des onglets
  (« Accueil - Aptitude » au lieu de « Accueil - GLPI »), dans le pied des e-mails de
  notification (« Généré automatiquement par Aptitude ») et dans le libellé affiché par les
  applications de double authentification ; vide = « GLPI » ;
- logo principal (barre latérale dépliée) ;
- logo réduit (barre latérale repliée) ; à défaut, le logo principal est réutilisé ;
- logos par entité : chaque entité (un client, une sous-entité) peut avoir ses logos,
  hérités par ses sous-entités (voir ci-dessous) ;
- logo et arrière-plan (image et/ou couleur) de la page de connexion ;
- lien « Aide » sous le cadre de connexion (GLPI 12) : masquable. La liste
  « Source de connexion » se masque, elle, par l'option native de GLPI
  (*Configuration > Générale > Configuration générale*, « Afficher la liste des sources
  d'authentification sur la page de login ») ;
- texte sous le logo de la page de connexion (activité, slogan…, 80 caractères au plus) ;
  vide = aucun texte ;
- copyright de la page de connexion : le texte de GLPI (« GLPI Copyright (C) … Teclib' »)
  peut être remplacé par celui de l'entreprise (`{year}` = année en cours) ou masqué ;
- page de connexion en deux colonnes (option) : illustration à gauche, formulaire à droite
  (voir ci-dessous) ;
- logo du tableau de bord en plein écran (ou intégré) : logo de la page de connexion
  sur fond blanc, logo principal en thème sombre (chacun remplace l'autre s'il manque) ;
- favicon ;
- palette : couleur primaire, texte sur primaire, liens, fond et texte du menu ; chaque
  couleur se choisit dans la fenêtre du navigateur ou se tape en code hexadécimal
  (`#1a2b3c`, `#abc`, avec ou sans `#`, minuscules acceptées) ;
- police : dix polices au choix (Montserrat, Inter, Poppins, Roboto…), avec une graisse
  réglable pour les titres, les boutons et le texte (voir ci-dessous) ;
- nom de l'entité : un utilisateur voit son entité sans les entités parentes ni
  « (Arborescence) » (voir ci-dessous) ;
- menu : masquer les entrées inutiles (PDU, Baies, Global…) ou une section entière
  (Gestion, Outils…) pour tous les profils (voir ci-dessous) ;
- menu *Parc* en deux entrées (GLPI 12) : *Hardware* (tout le matériel) et *Software* (les
  applications à protéger), chacune avec ses filtres (voir ci-dessous) ;
- profils de l'équipe (GLPI 12) : masquer *Administration* et *Configuration* pour certains
  profils, et limiter un profil à ses tickets (voir ci-dessous) ;
- en-tête (GLPI 12) : une cloche de notifications pour tous les profils, une seule recherche
  par page, plus de bouton *Find menu* (voir ci-dessous) ;
- import d'un parc (GLPI 12) : créer les équipements d'un client depuis un fichier Excel
  (voir ci-dessous) ;
- onglets de l'accueil : masquer *Vue personnelle*, *Vue globale*, *Flux RSS*, *Tous*…
  pour tous les profils (voir ci-dessous) ;
- intitulés : masquer des groupes ou des intitulés de la page *Configuration > Intitulés*
  (voir ci-dessous) ;
- langues : ne proposer que certaines langues (français et anglais, par exemple) dans les
  listes de langues (voir ci-dessous) ;
- portail self-service moderne (option, GLPI 11/12) : menu en colonne à gauche, barre du
  haut avec recherche et bouton « Nouveau ticket », accueil avec indicateurs et tableau
  des tickets filtrable (voir ci-dessous) ;
- formulaires du catalogue de services (« Signaler un incident »…, GLPI 11/12) : dans
  une réponse texte, courte (Titre…) ou longue (Description…), la première lettre tapée
  passe en majuscule. Les réponses e-mail et nombre ne changent pas, le texte collé non
  plus ; sur mobile, c'est le clavier qui s'en charge.

### Page de connexion en deux colonnes

Option *Page de connexion > Mise en page en deux colonnes*. La page de connexion devient
une carte blanche posée sur un fond crème :

- à gauche, l'illustration : celle livrée avec le plugin (technicien du support,
  `public/images/login-illustration.jpg`) ou l'image déposée dans *Illustration de la page
  de connexion* (environ 900 × 1100 px, portrait). Sous 768 px de large, elle passe en bandeau
  en haut de la carte (seul le milieu de l'image est visible) ; téléphone couché : masquée ;
- à droite, le logo de la page de connexion (affiché à 38 px de haut : préférer le logo
  horizontal), centré au-dessus du formulaire et sans titre, le texte sous le logo s'il est
  renseigné, les champs avec leur icône,
  « Se souvenir de moi » et « Mot de passe oublié ? » sur une même ligne, le bouton orange,
  puis le copyright ;
- un bouton pour afficher le mot de passe et une alerte « Majuscules verrouillées ».

La couleur et l'image d'arrière-plan de la page de connexion ne sont alors pas utilisées.
Le lien « Aide » et le copyright suivent leurs réglages habituels. Les autres pages
anonymes (mot de passe oublié, erreur de connexion…) gardent la présentation de GLPI.

- Feuille de style : `resources/login-split.css`, insérée dans `front/branding.css.php` ;
  elle ne vise que le cadre qui contient `#login_name`.
- Script : `resources/login-split.js`, servi par `front/login.js.php` avec ses textes
  traduits (les traductions du plugin ne sont chargées qu'après `plugin_init`). Sans
  JavaScript, la page reste utilisable : le lien « Mot de passe oublié ? » reste sous le
  bouton.

### Police et graisses

Carte **Police** du formulaire de configuration. Une fois la police choisie, trois listes
règlent sa graisse, avec un exemple mis à jour à chaque choix, avant l'enregistrement :

| Liste | Graisses de GLPI remplacées | D'origine |
|---|---|---|
| Titres et texte en gras | 600 et 700 | SemiBold et Bold |
| Boutons et noms des champs | 500 | Medium |
| Texte | 400 | Regular |

*Adapter la taille automatiquement* (coché d'origine) donne à chaque police une taille qui
lui fait occuper la même place qu'Inter, la police pour laquelle les écrans de GLPI sont
dessinés : les menus, boutons et colonnes gardent leurs proportions. Décoché, la police
garde sa taille propre.

Polices proposées, graisses disponibles et taille adaptée :

| Police | Graisses | Taille |
|---|---|---|
| DM Sans | 100 à 900 | 101 % |
| Inter | 100 à 900 | 100 % |
| Manrope | 200 à 800 | 102 % |
| Montserrat, Montserrat Alternates | 100 à 900 | 94 % |
| Open Sans | 300 à 800 | 100 % |
| Plus Jakarta Sans | 200 à 800 | 101 % |
| Poppins | 100 à 900 | 95 % |
| Roboto | 100 à 900 | 107 % |
| Work Sans | 100 à 900 | 97 % |

La liste n'offre que les graisses de la police choisie. Inter est la police d'origine de
GLPI : la choisir ici sert à régler ses graisses.

Le plugin ne change pas les règles de GLPI : il sert un autre fichier pour la graisse
demandée. Les écrans des autres plugins suivent donc aussi. Les autres graisses gardent leur
propre fichier. Tout vient du serveur GLPI, rien d'un service extérieur, et le navigateur ne
télécharge que les fichiers utilisés par la page (5 à 95 Ko chacun).

Caractères couverts : langues d'Europe de l'Ouest et centrale. Pour les autres (cyrillique,
grec…), le navigateur prend une police du poste. Les italiques ne sont pas embarqués : le
navigateur penche lui-même le texte.

Ajouter une police : déposer ses fichiers et sa licence dans `public/fonts/<clé>/`, puis
ajouter une ligne à `PluginCustombrandingFont::FONTS`. Sa taille est la largeur moyenne de
quelques phrases en Inter divisée par leur largeur dans cette police. Elle passe par
`size-adjust` (Chrome et Edge 92, Firefox 92, Safari 17) ; un navigateur plus ancien l'ignore.

### Entrées du menu masquées

Carte *Menu* du formulaire : une case par entrée du menu principal (interface standard),
groupées par secteur (Parc, Assistance, Gestion…), plus le lien « Tableau de bord » des
secteurs qui en ont un. Chaque secteur a aussi un interrupteur *Masquer toute la section*
(sauf *Configuration*, qui contient *Plugins*) : la section entière disparaît, y compris
les entrées qu'un plugin ou une mise à jour de GLPI y ajoutera. Les cases de ses entrées
sont repliées mais gardées : en réaffichant la section, on retrouve ses entrées masquées
une par une. Les entrées cochées disparaissent, pour tous les profils :

- du menu latéral ; un secteur dont toutes les entrées sont masquées disparaît aussi ;
- de la recherche « Chercher dans le menu » ;
- des types proposés pour rattacher un élément à un contrat : onglet *Éléments affectés* du
  contrat et action groupée *Ajouter un élément* de la liste des contrats
  (`inc/contracttypes.class.php`). *Salle serveur* suit l'entrée *Data centers*,
  *Instance de base de données* suit *Bases de données*, et les composants suivent
  *Composants* (secteur *Configuration*). Les éléments déjà rattachés restent affichés et
  peuvent être retirés. *Utilisateur*, ajouté par GLPI, reste toujours proposé. Si tous les
  types étaient masqués, la liste resterait entière.

Ce n'est pas un réglage de droits : une page masquée reste accessible par son adresse et
par les liens des autres pages, avec ses boutons « Ajouter », « Modèles »… en haut de page
(le fil d'Ariane s'arrête alors au secteur : « Accueil > Parc »). Pour interdire une page, retirer le droit dans le profil. L'interface simplifiée
(Self-Service) n'est pas concernée, ni les entrées du portail que voit un admin client : voir
*Entrées masquées du menu*, dans « Portail self-service moderne ».

- Hook `redefine_menus` (`inc/menu.class.php`), appelé par GLPI avant chaque affichage du
  menu : un changement s'applique dès la page suivante, y compris pour les utilisateurs
  déjà connectés.
- La liste proposée est le menu de l'administrateur qui configure, complété à leur place
  des entrées que son profil ne voit pas faute de droit (ex. *Changements*, *Problèmes*) :
  elles restent masquables pour les profils qui les voient. Une entrée masquée qui n'y
  figure pas (plugin désactivé, entrée qu'un autre type ajoute à la sienne comme
  *Créer un ticket*, sans le droit) reste masquée à l'enregistrement.
- *Configuration > Plugins* n'est jamais masquable : il mène à la page de réglage.
- Stockage : clé `menu_hidden`, objet JSON `{ secteur: [clé d'entrée, …] }` ;
  `__dashboard` désigne le lien « Tableau de bord », `__sector` la section entière
  (ex. `{"management":["__sector"]}`).
- Hors production (environnement de développement ou de test), GLPI régénère le menu de
  la session à chaque appel : la page de réglage le refiltre après avoir lu le menu.

### Menu Parc : Hardware et Software

GLPI 12, interface standard, tous les profils (`inc/assetmenu.class.php`). Le menu *Parc* n'a plus une
entrée par type de matériel, mais deux entrées :

- **Hardware** : tout le matériel dans une seule liste. C'est la liste *Global* de GLPI, sans les
  licences, certificats et applicatifs qu'elle y mélange. En haut, des filtres avec leur nombre : *Tous*,
  *Postes de travail*, *Serveurs*, *AP*, *Routeur*, *Switch*, *Imprimantes*… Chacun ouvre la liste native
  du type, avec toutes ses colonnes (modèle, lieu…). Un ordinateur est un serveur selon son type : ceux
  réglés dans le plugin `perimetre`, sinon d'après le nom du type (« serveur », « server »,
  « virtuelle »). *Ajouter* propose les types que le profil peut créer.
  Le matériel réseau a un filtre par type utilisé, sous le nom donné dans *Configuration > Intitulés >
  Types de matériel réseau*, et la colonne *Type d'élément* de *Tous* affiche ce nom. Les fiches sans type
  sont sous *Réseau sans type* ; si aucune fiche n'a de type, il n'y a qu'un filtre *Matériels réseau*.
- **Software** : les applications du client à protéger. Ce sont les *Applicatifs* de GLPI, déplacés de
  *Gestion* vers *Parc* : contrats, tickets, documents et serveurs liés fonctionnent comme avant. Les
  filtres suivent le statut des applications. À ne pas confondre avec les *Logiciels* de GLPI,
  programmes installés sur les ordinateurs, qui gardent leur entrée si elle n'est pas masquée.

À l'installation ou à la mise à jour, une seule fois : trois statuts proposés aux seuls applicatifs
(*Protégé*, *En cours*, *À protéger*), et les colonnes des deux listes, si elles étaient encore celles de
GLPI : statut, fabricant et numéro de série pour *Hardware* ; type, statut, éléments rattachés,
environnement et contrat pour *Software*. Les statuts se renomment ou se suppriment dans
*Configuration > Intitulés > Statuts des éléments* : ils ne sont pas recréés. Ils restent dans GLPI
après une désinstallation du plugin, comme les applicatifs.

- Un type masqué (carte *Menu*, ou onglet *Types* de l'entité pour un client) n'est ni dans les filtres
  ni dans la liste. La carte *Menu* a une case *Software* dans *Parc* ; *Hardware* disparaît quand tous
  les types de matériel sont masqués.
- Aucun droit ne change : *Software* demande le droit *Applicatifs* du profil (onglet *Gestion*).
- Stockage : clé `software_states` (couleur de chaque statut dans la liste).

### Profils de l'équipe

Carte *Profils de l'équipe* (GLPI 12), une ligne par profil de l'interface standard, sauf ceux
que les clients créent pour leur entité :

- *Administration* et *Configuration* : le menu entier disparaît pour ce profil. Seul l'affichage
  change, pas les droits. On ne peut pas masquer *Configuration* à son propre profil.
- *Ses tickets seulement* : le profil ne voit que les tickets qui lui sont attribués (à lui ou à
  un de ses groupes) et ceux dont il est demandeur ou observateur, même quand ils sont nouveaux.
  Les droits *Voir tous les tickets* et *Voir les nouveaux tickets* du profil sont retirés le temps
  de la session : listes, fiches, recherche, tableaux de bord et API suivent. L'onglet *Tickets* d'un
  contrat ne montre que les siens. Le profil enregistré dans GLPI ne change pas : le réglage
  décoché, tout revient.
- Un ticket assigné à personne n'est vu que par les profils qui voient tous les tickets. Avec le
  plugin formule, cela n'arrive que si le contrat du ticket n'a pas d'ingénieur actif (sa fiche
  l'affiche), ou si le client n'a aucun contrat en cours.
- *Ses contrats seulement* (avec le plugin formule) : le profil ne voit que les contrats dont
  l'utilisateur est responsable (`inc/teamcontracts.class.php`). Liste, recherche, exports, fiche et API
  suivent, ainsi que l'onglet *Contrats* d'un matériel, d'un ticket ou d'un fournisseur, les listes
  où l'on choisit un contrat, les rapports et le tableau de bord. La carte des contrats de la *Vue
  globale* de l'accueil, qui compte ceux de tout le monde, est retirée. Un contrat sans responsable n'est vu
  que par les autres profils. Le profil garde ses droits : il lui faut celui de lire les contrats.
  Il ne crée pas de contrat, puisqu'il ne peut pas en désigner le responsable.
  Limites : le nombre à côté du titre d'un onglet *Contrats* compte tous les contrats, et une
  colonne de contrat ajoutée à la liste des matériels les nomme tous.
- *Un client à la fois* (avec le plugin formule) : voir [ci-dessous](#un-client-à-la-fois).
- Réglage d'origine : toutes les options pour les profils dont le nom contient « ingénieur » ou
  « engineer », rien pour les autres.
- Un compte client n'est jamais concerné, même avec un profil réglé ici.
- Qui reçoit les tickets d'un contrat : plugin formule, champ *Responsable* de la
  fiche contrat.
- Stockage : clé `team_profiles`, ex.
  `{"9":{"hide":["admin","config"],"own_tickets":true,"own_contracts":true,"one_client":true}}`,
  vide = réglage d'origine (`inc/teamprofiles.class.php`).

### Un client à la fois

Pour un ingénieur responsable de plusieurs clients : il va chez un client, et tout son écran ne
concerne que lui. Pour s'occuper d'un autre, il en part et va chez l'autre. Option de la carte
*Profils de l'équipe* (GLPI 12, plugin formule).

- **Ses clients** (`inc/clientlist.class.php`) : les entités où il est *Responsable* d'un contrat, et
  celles où un ticket non clos lui est assigné (à lui ou à un de ses groupes). Les sous-entités d'un
  client en font partie, sauf celles qui ont leur propre contrat : ce sont d'autres clients.
  L'entité racine est à part, sans ses sous-entités. Sans aucun client, la page le dit et rien
  d'autre ne s'ouvre : désigner les responsables avant d'activer l'option.
  Être responsable ne donne aucun droit : le profil doit être habilité sur l'entité du client, ou sur
  une entité parente avec *Récursif*. Sinon la page de choix nomme le client fermé, et le champ
  *Responsable* de la fiche contrat le signale.
- **Page de choix** (`front/clientspace.php`, `inc/clientchoice.class.php`) : la première page après la
  connexion. Une porte par client, avec son logo, le nombre de tickets en cours, ceux en retard,
  et un contrat terminé ou qui finit dans les 60 jours (hors reconduction tacite). Jamais de ticket.
  Un contrat n'y est nommé que si son nom n'est pas celui du client.
  Un ingénieur qui n'a qu'un client y entre directement. Le logo du bandeau est toujours celui de
  l'entité de l'ingénieur (la plus haute où son profil est habilité), à défaut le logo général.
- **Chez un client** (`inc/clientspace.class.php`) : son entité est l'entité active de GLPI, et rien
  d'autre que la page de choix ne la change (ni le sélecteur d'entités, ni `force_entity` dans une
  adresse, ni le lien d'un courriel). Listes, fiches, compteurs, planning, recherche et cloche
  suivent. Le menu porte *Changer de client* sous le logo du client ; un client sans logo à lui
  y est nommé. Son nom est devant le titre d'un ticket, sur la réponse et sur son bouton (*Envoyer à…*).
  Une réponse privée s'annonce comme une note interne. Le contrat du ticket est en tête de ses champs.
- **Lien vers la fiche d'un autre de ses clients** : la fiche ne s'ouvre pas, une page propose d'aller
  chez lui.
- **Plusieurs onglets** : la session de GLPI est la même pour tous. Quand un onglet passe chez un
  autre client, ceux restés chez le premier se bloquent (`public/js/clientspace.js`). Le serveur refuse
  aussi ce qu'ils envoient (code 409) : chaque requête dit de quel client est la page. Le texte commencé
  est retrouvé avec *Revenir chez…*.
- **Couleurs** : celles de l'application, les mêmes chez tous les clients. Un client se reconnaît à son
  nom et à son logo.
- Un ticket urgent chez un autre client ne se voit que sur la page de choix.
- L'API n'est pas concernée.
- Vérifier : avec un profil réglé ici, responsable d'un contrat chez deux clients, ouvrir un onglet chez
  chacun. Le premier doit se bloquer ; *Revenir chez…* doit rendre le texte commencé et bloquer le second.
  Le lien d'un ticket de l'autre client doit proposer d'aller chez lui.

### En-tête : cloche, recherche unique

- **Cloche** (`inc/bell.class.php`, `front/bell.php`, `public/js/bell.js`) : à droite de l'en-tête,
  pour tous les profils. Elle liste, dans la limite des tickets que l'utilisateur voit, les nouveaux
  tickets, ceux qui lui sont attribués et qu'il n'a pas pris en compte, et ceux où un client a
  répondu en dernier. En interface simplifiée sans le portail : ses tickets en attente. Le contenu
  est relu à chaque page, au retour sur l'onglet et de temps en temps tant que l'utilisateur est
  actif. Le portail garde sa propre cloche.
  Le chiffre ne compte que ce que l'utilisateur n'a pas encore vu (`inc/bellread.class.php`, une table
  en base : la lecture le suit d'un poste à l'autre). Ouvrir la cloche l'efface ; les tickets y restent
  tant qu'ils attendent quelque chose, un trait rouge devant ceux qui n'avaient pas été vus. Il
  revient pour du nouveau : ticket créé, ticket attribué, réponse d'un client, et sur le portail un ticket
  remis en attente.
  Une session expirée ne relance pas de connexion.
- **Une seule recherche** (`public/css/header.css`) : quand la page a sa propre recherche visible
  (accueil du portail, catalogue de services, base de connaissances, liste avec *Afficher le
  formulaire de recherche*), celle de l'en-tête est masquée. Une liste dont la recherche est repliée
  derrière son icône garde celle de l'en-tête.
- ***Find menu*** : le bouton est masqué pour tous ; le raccourci clavier de GLPI reste.

### Importer un parc depuis un fichier Excel

Menu *Parc > Importer un parc* : les équipements d'un client sont créés depuis un fichier rempli à
part, au lieu d'être saisis un par un.

1. **Modèle** : *Télécharger le modèle Excel*. Un onglet par type d'équipement (postes de travail,
   serveurs, matériels réseau, imprimantes, téléphones, moniteurs, périphériques) et un onglet
   *Software* pour les applications, sauf les types masqués du menu, et un mode d'emploi. Il peut être
   envoyé au client : il ne contient ni lieu, ni utilisateur, ni nom de client.
2. **Client, contrat, fichier** : le contrat est facultatif ; seuls les contrats en cours du client
   sont proposés, et le seul est choisi d'office.
3. **Aperçu** : lignes à créer, déjà dans le parc, en erreur, et valeurs qui seront ajoutées aux
   listes. Rien n'est créé avant *Importer*.
4. **Compte rendu** : nombre d'équipements créés, lignes à corriger. Le fichier corrigé peut être
   importé de nouveau.

Règles :

- colonnes : nom (obligatoire), numéro de série, numéro d'inventaire, type, fabricant, modèle, lieu
  (« Site > Salle »), statut, utilisateur, commentaires. Un autre fichier que le modèle convient si
  ses onglets et ses titres ont un nom reconnu (« PC », « Marque », « N° de série »…) ;
- onglet *Software* : nom, numéro de série, type, fabricant, statut et commentaires seulement. Une autre
  colonne est ignorée, et l'aperçu le dit. Les applications créées sont associables à un ticket ;
- une ligne est ignorée si son numéro de série est déjà chez le client, ou son nom quand elle n'a pas
  de numéro de série (corbeille et sous-entités comprises). Un numéro de série connu d'une autre
  entité est signalé, sans la nommer ;
- fabricant, type, modèle et lieu absents sont créés si le profil en a le droit, après les
  dictionnaires de GLPI ; un statut inconnu est laissé vide ;
- utilisateur : identifiant, e-mail ou prénom et nom d'un compte habilité sur l'entité ; sinon le
  texte est noté dans *Usager* ;
- onglet *Serveurs*, type vide : « Serveur », sinon la fiche passerait pour un poste ;
- 1000 équipements et 5 Mio par fichier (et `upload_max_filesize` de PHP).

Accès : notre équipe seulement (ni compte client, ni interface simplifiée), avec le droit de créer au
moins un type d'équipement. Le client se choisit parmi les entités actives : un ingénieur « un client
à la fois » n'importe que chez le client où il se trouve. L'entrée se masque comme les autres
(carte *Menu*).

### Onglets de l'accueil masqués

Carte *Onglets de l'accueil* du formulaire : une case par onglet de la page d'accueil de
l'interface standard (*Tableau de bord*, *Vue personnelle*, *Vue groupe*, *Vue globale*,
*Flux RSS*, *Tous*). Les onglets cochés disparaissent, pour tous les profils, de la barre
d'onglets et de la liste qui la remplace sur petit écran ; *Tous* n'affiche plus que les
onglets restants. Décocher une case réaffiche l'onglet.

- GLPI affiche toujours *Vue personnelle*, *Vue globale* et *Tous*, sans réglage ni point
  d'accroche côté serveur : le retrait se fait dans le navigateur (`resources/hometabs.js`,
  servi par `front/hometabs.js.php` sur la seule page d'accueil). La feuille de style cache
  les liens dès le premier affichage (GLPI 11/12).
- Si l'onglet ouvert (le dernier consulté, que GLPI garde) est masqué, le premier onglet
  restant s'ouvre et devient l'onglet courant.
- Une page qui n'aurait plus aucun onglet hors *Tous* (ex. utilisateur sans tableau de bord,
  toutes les vues masquées) reste telle que GLPI l'affiche.
- Ce n'est qu'un affichage : le contenu d'un onglet masqué reste accessible par son
  adresse, selon les droits. Pour retirer *Flux RSS* par les droits : ligne *Flux RSS
  publics* du profil (onglet *Outils*).
- Stockage : clé `home_tabs_hidden`, liste JSON de noms (`dashboard`, `personal`, `group`,
  `global`, `rss`, `all`), ex. `["personal","rss","all"]`.

### Fiche utilisateur : champs masqués

Carte *Champs de la fiche utilisateur* : une case par champ facultatif de la fiche
utilisateur, rangés comme dans le formulaire (*Identité*, *Compte*, *Préférences*,
*Coordonnées*). Les champs cochés disparaissent, pour tous les profils, du formulaire de
création, de la fiche d'un utilisateur et de *Mon compte*. Décocher une case réaffiche le
champ ; *Revenir aux réglages d'origine* recoche la sélection d'origine (à enregistrer).

- Réglage d'origine (tant que la carte n'a jamais été enregistrée) : deuxième prénom, dates
  de validité, commentaires, téléphone 2, mobile, catégorie, groupe par défaut, fuseau
  horaire.
- Jamais proposés : identifiant, nom, prénom, courriel, mot de passe, profil et entité de
  création, actif, image, authentification.
- *Langue* et *Utiliser GLPI en mode* ne figurent que dans *Mon compte* ; *Surnom* seulement
  s'il est activé dans la configuration de GLPI.
- Ce n'est qu'un affichage (feuille de style, GLPI 11/12) : la valeur d'un champ masqué
  reste en base, modifiable par l'API, les imports et les règles.
- Stockage : clé `user_fields_hidden`, liste JSON de noms de champs, `[]` = aucun champ
  masqué, vide = réglage d'origine.

### Fiche utilisateur : onglets retirés

Carte *Onglets de la fiche utilisateur* : une case par onglet de la fiche utilisateur, avec
les intitulés et icônes de GLPI (ceux de la fiche de l'administrateur qui règle). Les
onglets cochés disparaissent, pour tous les profils, de la barre d'onglets, de la liste qui
la remplace sur petit écran et de la vue *Tous*.

- Réglage d'origine : *Réservations*, *Liens* et *Certificats*.
- Toujours affichés : l'onglet principal et *Habilitations*.
- Le contenu d'un onglet retiré n'est plus envoyé, même par son adresse directe
  (`…/user.form.php?id=…&forcetab=Reservation$1`) : hooks `pre_show_tab` / `post_show_tab`.
  Les titres sont cachés par la feuille de style ; le script `resources/formtabs.js` (servi
  par `front/usertabs.js.php` sur la seule fiche utilisateur) cache la liste des petits
  écrans et ouvre le premier onglet restant si l'onglet gardé par GLPI est retiré.
- Les données ne changent pas : une réservation, un lien ou un certificat reste lié à
  l'utilisateur et visible depuis l'autre objet.
- Stockage : clé `user_tabs_hidden`, liste JSON de clés d'onglets de GLPI
  (ex. `["Reservation$1","ManualLink$1"]`), `[]` = aucun onglet retiré, vide = réglage
  d'origine.

### Fiche contrat : champs masqués et onglets retirés

Cartes *Champs de la fiche contrat* et *Onglets de la fiche contrat* : même fonctionnement
que pour la fiche utilisateur (mêmes classes de base `formfields.class.php` et
`formtabs.class.php`), pour tous les profils.

- Champs proposés, rangés en *Général* (statut, lieu, numéro, commentaires), *Dates et
  reconduction* (date de début, durée initiale, préavis, périodicité du contrat,
  reconduction, alertes par mail) et *Facturation* (numéro comptable, périodicité de
  facturation, nombre max d'éléments). Jamais proposés : le nom et le type (la formule du
  client, lue par les plugins formule et rapport).
- *Heures d'intervention* (semaine, samedi, dimanche) : bloc proposé en entier. GLPI ne s'en sert
  dans aucun calcul (les délais viennent des SLA) ; les valeurs saisies restent en base.
- Onglets proposés : ceux du premier contrat enregistré, plugins compris (*Rapports*,
  *Contenu de l'offre*…). Toujours affiché : l'onglet principal.
- Réglage d'origine (choix du 2026-12-21) : champs *Statut*, *Lieu*, *Numéro comptable* et,
  depuis le 2026-12-22, *Heures d'intervention* ; onglets *Coûts*, *Fournisseurs*, *Liens*, *Notes* et *Base de connaissances*.
- *Heures d'intervention* est masqué une fois de plus au passage en 1.5.0, même si un réglage
  avait été enregistré sans lui ; le décocher ensuite est respecté.
- **Ordre des onglets** (`public/js/contracttabsorder.js`) : Contrat, Contenu de l'offre, SLA,
  Éléments affectés, Tickets, Rapports, les autres (*Documents*…), puis Historique et Tous.
- Les données ne changent pas : coûts, fournisseurs, liens, notes restent liés au contrat
  (un fournisseur reste visible depuis sa fiche).
- Stockage : clés `contract_fields_hidden` (ex. `["states_id","locations_id"]`) et
  `contract_tabs_hidden` (ex. `["ContractCost$1","Notepad$1"]`) ; script
  `front/contracttabs.js.php` sur la seule fiche contrat.

### Équipements d'un contrat

GLPI 12, interface standard (`inc/contractitems.class.php`). L'onglet *Éléments affectés* d'un contrat
est la liste de ses équipements : nom, type, numéro de série, statut. Il remplace celui de GLPI, où il
fallait choisir un type, puis un équipement, un par un.

- **Ajouter des équipements** ouvre une fenêtre avec les équipements du client qui ne sont pas encore
  dans le contrat : recherche, filtre par type, *Tout sélectionner*. Un clic sur une ligne la
  sélectionne, un autre l'enlève ; *Ajouter N équipements* les rattache en une fois.
- **Croix** en bout de ligne : retire l'équipement du contrat, après confirmation. Sa fiche ne change pas.
- **Nouveau contrat** : le même choix est en bas du formulaire. Les équipements sont rattachés à
  l'enregistrement ; si GLPI refuse le contrat (formule manquante…), le choix est gardé.
- **Compte client**, ou profil sans droit de modifier le contrat : la liste seule.

Règles :

- sont proposés le matériel et les applications du menu *Parc* : entité du contrat (et sous-entités s'il
  les couvre), hors corbeille et gabarits, sans les types masqués du menu ni ceux que le profil ne peut
  pas lire. Le nom de l'entité est affiché quand il y en a plusieurs ;
- un équipement déjà dans un autre contrat en cours est signalé, pas refusé. Le plugin `formule` ne
  décompte ses tickets que d'un contrat, le plus récent. L'autre contrat n'est nommé que si le profil
  peut le lire ;
- *Nombre max d'éléments* est respecté. GLPI propose 1 sur un nouveau contrat ; le plugin propose
  *Illimité*. Les contrats existants gardent leur valeur ;
- le serveur revérifie chaque équipement (droits, entité, type, nombre) : la fenêtre n'est qu'un confort ;
- licences, utilisateurs et autres éléments déjà rattachés restent dans la liste, avec leur croix. Pour
  en ajouter : leur fiche, onglet *Contrats*, ou *Actions > Ajouter un élément* dans la liste des
  contrats ;
- un gabarit de contrat garde l'onglet de GLPI ; ses éléments sont recopiés dans le contrat créé, en plus
  de ceux choisis.

### Fiches de matériel : onglets retirés

Carte *Onglets des fiches de matériel* : même fonctionnement que pour les fiches utilisateur et
contrat (même classe de base `formtabs.class.php`), pour tous les profils.

- Un seul réglage pour tous les types : ordinateurs, matériels réseau, moniteurs, imprimantes,
  téléphones, périphériques, baies, châssis, PDU, équipements passifs et matériels non gérés.
- Onglets proposés : ceux d'un matériel de chaque type enregistré, plugins compris. Toujours
  affiché : l'onglet principal.
- Réglage d'origine (choix du 2026-12-24) : *Lignes téléphoniques*, *Base de connaissances*,
  *Problèmes*, *Changements*, *Projets*, *Liens*, *Notes*, *Réservations*, *Certificats*,
  *Domaines* et *Applicatifs*.
- Les données ne changent pas : un problème, une note ou un certificat reste lié au matériel.
- Stockage : clé `asset_tabs_hidden` (ex. `["Item_Line$1","Notepad$1"]`), `[]` = aucun onglet
  retiré, vide = réglage d'origine ; script `front/assettabs.js.php` sur les seules fiches de
  matériel.

### Fiche ordinateur : champs masqués

Carte *Champs de la fiche ordinateur* : même fonctionnement que pour les fiches utilisateur et
contrat (même classe de base `formfields.class.php`), pour tous les profils : création,
modification, gabarits et lecture seule.

- Champs proposés, rangés en *Général* (statut, lieu, commentaires), *Matériel* (type, fabricant,
  modèle, numéros de série et d'inventaire), *Utilisateurs et responsables* (utilisateur, groupe,
  usager, usager numéro, technicien et groupe responsables) et *Réseau et inventaire* (réseau, UUID,
  source de mise à jour). Jamais proposé : le nom.
- Réglage d'origine (choix du 2026-12-23) : *Groupe*, *Technicien responsable*, *Groupe
  responsable*, *Réseau*, *UUID* et *Source de mise à jour*. *Type* en faisait partie jusqu'au
  2026-12-28 ; un réglage déjà enregistré le garde masqué tant qu'on ne le décoche pas.
- *Type* est la sous-catégorie de l'ordinateur (bureau, portable, serveur, machine virtuelle…). Le plugin
  perimetre s'en sert pour reconnaître les serveurs : masqué, il n'est plus rempli que par
  l'inventaire, un gabarit, un import ou une action groupée.
- *Utilisateur* est un compte GLPI ; *Usager* est un texte libre, rempli par l'inventaire avec le
  nom de la session ouverte sur le poste.
- Seule la fiche change : les colonnes des listes et la recherche gardent ces champs. Le matériel
  réseau a sa propre carte (ci-dessous) ; les autres matériels (imprimantes, téléphones…) ne sont
  pas concernés.
- Stockage : clé `computer_fields_hidden` (ex. `["uuid","networks_id"]`), `[]` = aucun champ
  masqué, vide = réglage d'origine.

### Fiche matériel réseau : champs masqués

Carte *Champs de la fiche matériel réseau* : même fonctionnement que pour la fiche ordinateur
(classe `networkfields.class.php`), pour tous les profils : création, modification, gabarits et
lecture seule.

- Champs proposés : ceux de la fiche ordinateur, plus la mémoire (*Matériel*), *Sysdescr* et
  l'identifiant SNMP (*Réseau et inventaire*). Jamais proposé : le nom.
- Réglage d'origine : aucun champ masqué. Le réglage de la fiche ordinateur ne change rien ici, et
  inversement.
- *Sysdescr*, l'identifiant SNMP, l'UUID, la mémoire et la source de mise à jour sont remplis par
  l'inventaire réseau, qui continue de le faire quand ils sont masqués.
- Stockage : clé `network_fields_hidden` (ex. `["uuid","ram"]`), `[]` ou vide = aucun champ masqué.

### Fiche Software : champs masqués, onglets retirés

Une application du menu *Software* est un applicatif de GLPI, dont la fiche a les champs et les onglets d'un
matériel. Deux cartes l'allègent, pour tous les profils, avec le même fonctionnement que les précédentes.

- *Champs de la fiche Software* (`softwarefields.class.php`). Réglage d'origine (choix du 2026-12-31) :
  *Lieu*, *Numéro d'inventaire*, *Utilisateur*, *Groupe*, *Usager*, *Usager numéro*, *Technicien
  responsable*, *Groupe responsable*, *Images* et *QR code* masqués. Restent *Statut*, *Type*,
  *Fabricant*, *Numéro de série*, *Environnement d'applicatif* et *Commentaires*. Jamais proposés : le nom
  et *Associable à un ticket*, sans lequel le client ne peut pas ouvrir de ticket sur l'application :
  GLPI 12 le propose décoché, le plugin le coche sur une nouvelle fiche. Les fiches existantes ne changent
  pas.
  Sans QR code ni image enregistrée, la colonne de droite disparaît et les champs prennent toute la largeur.
- *Onglets de la fiche Software* (`softwaretabs.class.php`). Réglage d'origine : *Certificats*, *Domaines*,
  *Base de connaissances*, *Problèmes*, *Changements*, *Projets*, *Liens* et *Notes* retirés, comme pour le
  matériel. Le réglage est à part : *Éléments* (les serveurs de l'application) a la même clé que l'onglet
  *Applicatifs* d'un matériel, retiré d'origine.
- Stockage : clés `software_fields_hidden` et `software_tabs_hidden`, même format que les autres fiches,
  vide = réglage d'origine ; script `front/softwaretabs.js.php` sur la seule fiche d'une application.

### Ticket : champs masqués

Carte *Champs du ticket* : même fonctionnement (classe `ticketfields.class.php`), pour tous les
profils, à la création comme sur un ticket existant.

- Champs proposés : *Général* (type, catégorie, source de la demande, lieu) et *Suivi* (contrat,
  durée totale, ID externe). Jamais proposés : date d'ouverture, statut, urgence, impact, priorité.
- Rubriques proposées : *Éléments*, *Niveaux de services* et *Liaisons*, masquées à la création
  seulement. Un ticket existant les garde : elles montrent son équipement, ses délais et les
  tickets liés. L'équipement est choisi par le client dans son formulaire. *Éléments* reste
  affichée quand le ticket est ouvert depuis la fiche d'un équipement, déjà rattaché.
- Réglage d'origine (choix du 2026-12-24) : *Catégorie*, *ID externe* et les trois rubriques.
- Un champ rendu obligatoire par le gabarit de ticket reste affiché : sans lui, GLPI refuserait
  d'enregistrer.
- Les valeurs déjà saisies sont conservées. Les règles métier, les actions groupées et l'API
  peuvent toujours remplir ces champs ; les listes et la recherche les gardent.
- Problèmes et changements ne sont pas concernés.
- Stockage : clé `ticket_fields_hidden` (ex. `["externalid"]`), `[]` = aucun champ masqué, vide =
  réglage d'origine.

### Intitulés masqués

Carte *Intitulés* du formulaire : les groupes de la page *Configuration > Intitulés*
(Général, Assistance, Types, Modèles…, puis un groupe par plugin : *Rapport*, *Formules de
contrat*…), chacun replié, avec le nombre d'intitulés masqués. Dans un groupe, une case par
intitulé et un interrupteur *Masquer tout le groupe* (à moitié coché quand une partie
seulement est masquée). Les intitulés cochés disparaissent, pour tous les profils :

- de la page *Intitulés* (aussi de son champ « Rechercher ») ; un groupe dont tous les
  intitulés sont masqués disparaît aussi ;
- de « Chercher dans le menu » (*Configuration > Intitulés > …*).

Affichage seulement : un intitulé masqué garde ses valeurs, reste accessible par son
adresse (fil d'Ariane complet) et reste proposé dans les formulaires qui l'utilisent.

- Script : `resources/dropdowns.js`, servi par `front/dropdowns.js.php` (session requise)
  précédé des adresses des intitulés masqués, ajouté sur la seule page `front/dropdown.php`
  (le modèle de GLPI n'a pas de point d'accroche serveur pour cette liste). Il retire les
  liens puis les groupes vides et recalcule la grille ; la grille reste invisible le temps
  du tri.
- « Chercher dans le menu » : hook `redefine_menus` (`inc/menu.class.php`), qui vide les
  intitulés masqués du menu de la session.
- Un intitulé masqué qui n'est pas proposé (droit absent, plugin désactivé) reste masqué
  à l'enregistrement.
- Stockage : clé `dropdowns_hidden`, liste JSON de classes (ex. `["PDUType","RackModel"]`) ;
  les classes ne dépendent pas de la langue, contrairement aux noms des groupes.

### Portail self-service moderne

Option *Portail self-service > Présentation moderne* (GLPI 11 et 12 ; grisée sur GLPI 10).
Elle ne change que l'interface simplifiée (profil Self-Service) :

- **menu en colonne à gauche** (écrans ≥ 992 px) aux couleurs « Fond du menu » et « Texte
  du menu » : logo, *Tableau de bord*, la rubrique *Assistance* (les formulaires des tuiles de
  l'accueil : « Créer un ticket », « Demander un service »… ; *Catalogue de services* ;
  *Mes tickets*), *Réservations*, *FAQ*, les rubriques des plugins (« Rapports »). Une rubrique se
  déplie dans la colonne ; l'utilisateur, son profil et son entité en bas. L'entrée de la page
  courante est surlignée (un ticket ouvert surligne *Mes tickets*). Sous 992 px, le menu
  natif (bouton ☰) est conservé ;
- **barre du haut** sur toutes les pages : recherche d'un ticket (titre ou
  numéro ; depuis une autre page, elle ouvre l'accueil filtré), cloche avec le nombre de
  tickets en attente pas encore vus (elle ouvre l'onglet *En attente*, ce qui l'efface), bouton « Nouveau ticket » (un seul
  formulaire : lien direct ; plusieurs : menu déroulant ; absent des pages de création :
  formulaires, catalogue de services) ;
- **accueil** : quatre indicateurs (tickets en cours avec demandes / incidents et part prise
  en charge, tickets en attente d'action, résolus ce mois avec l'écart au mois dernier,
  temps moyen de prise en charge sur 90 jours), la carte *Vos équipements* (voir plus bas), puis
  le tableau *Tickets récents* :
  onglets En cours / En attente / Résolus-clos, filtres texte, statut et date de création, tri par
  colonne, pagination 10 / 25 / 50, clic sur la ligne pour ouvrir le ticket. Colonnes : référence,
  titre, type, date d'ouverture, demandeur, priorité, dernière modification, statut.

Les tickets et les chiffres sont ceux que l'utilisateur voit dans GLPI (mêmes critères que
la liste *Mes tickets* et les tableaux de bord : demandeur, observateur, groupe, validation
selon le profil ; entités actives). L'accueil affiche les 500 tickets modifiés le plus
récemment ; au-delà, un message renvoie vers la recherche avancée.

**Vos équipements** (`inc/clientassets.class.php`) : nombre total, nombre par type de matériel
(Imprimantes, Téléphones…) et, dans chacun, par type renseigné sur les fiches. Le matériel réseau n'a pas
de titre commun : ses types (Switch, Pare-feu…) sont affichés directement, comme les filtres de
*Hardware*. Sans aucun type sur les fiches, la carte garde *Matériels réseau*.

- Types comptés : ceux du menu *Parc*, types ajoutés compris, sauf ceux décochés dans l'onglet
  *Types* de l'entité (les ordinateurs, sans réglage). L'admin client et l'utilisateur lisent
  donc les mêmes chiffres. Logiciels, câbles, cartouches et consommables ne sont pas comptés.
- Entités actives, sans la corbeille ni les gabarits : chaque nombre est celui de la liste qu'il
  ouvre. L'utilisateur, qui n'a pas accès aux listes, n'a pas de lien.
- La carte est absente si le profil ne peut voir aucun type : droit de lecture pour l'admin client,
  « éléments associables à un ticket » (profil, onglet *Assistance*) pour l'utilisateur.

Fonctionnement :

- Tableau de bord : hook `display_central` (`inc/portal.class.php`), rendu côté serveur ;
  le tableau reste lisible sans JavaScript (tous les tickets, sans filtre).
- Éléments natifs de l'accueil (bandeau de recherche, tuiles, onglets) masqués en CSS
  seulement si le tableau de bord est présent (`:has(.cb-portal)`) : en cas d'erreur,
  l'accueil de GLPI réapparaît.
- Menu : hook `redefine_menus` (libellés, rubrique *Assistance*). Le formulaire d'incident
  de GLPI, s'il a gardé son nom d'origine (« Signaler un incident »), s'affiche « Créer un
  ticket » dans le menu, le bouton « Nouveau ticket » et le titre de sa page ; un formulaire
  renommé par l'administrateur garde le nom choisi.
- *Entrées masquées du menu* (`inc/portalmenu.class.php`) : une case par formulaire des
  tuiles (de toutes les entités), plus *Catalogue de services*, *Réservations* et *FAQ*. Les
  entrées cochées disparaissent du menu des utilisateurs Self-Service et des admins clients,
  ainsi que du bouton « Nouveau ticket » (formulaires et catalogue). Exception : si tout ce
  qu'un compte peut ouvrir est masqué, le bouton garde ses formulaires (le catalogue seulement
  s'il n'a pas de formulaire), pour que ce compte puisse toujours créer un ticket. Le bouton
  n'est absent que si aucun formulaire n'est ouvert au
  compte (contrôle d'accès du formulaire, tuiles du profil ou de l'entité) et que le catalogue
  est désactivé. *Tableau de bord* et *Mes tickets* restent toujours affichés. Les droits ne
  changent pas : la page reste accessible par son adresse.
- Feuille de style : `resources/portal.css`, insérée dans `front/branding.css.php` pour un
  utilisateur connecté sur l'interface simplifiée.
- Script : `resources/portal.js`, servi par `front/portal.js.php` avec ses textes traduits.
- Stockage : clé `portal_layout` (`modern` ou vide) ; clé `portal_menu_hidden`, liste JSON
  (`form_<identifiant>`, `approval`, `create_ticket`, `reservation`, `faq`), ex.
  `["form_2","reservation","faq"]`, vide = menu complet.

### Nom de l'application

GLPI 11 et 12 lisent le nom de l'application dans `$CFG_GLPI['app_name']` (« GLPI » par
défaut) : titre des onglets (`templates/layout/parts/head.html.twig`), pied des notifications
(`NotificationTemplate`) et émetteur affiché par les applications de double authentification
(`TOTPManager::getIssuer()`, simple libellé : les codes déjà configurés restent valables).

- `setup.php` remplace cette valeur à l'initialisation du plugin, sur toutes les pages
  (connexion comprise), en CLI et pour les tâches automatiques : GLPI charge sa
  configuration avant d'initialiser les plugins.
- Texte sur une ligne, 50 caractères au plus, échappé à l'affichage par GLPI.
- Le nom complète le titre, il ne peut pas le supprimer : un nom vide garderait le tiret
  final (« Accueil - »), d'où le retour à « GLPI ».
- GLPI 10 écrit « GLPI » en dur dans le titre : le champ y est désactivé.
- Stockage : clé `app_name` (texte ou vide).

### Langues proposées

Option *Langues > Langues proposées* : GLPI propose toutes les langues dont le fichier de
traduction est installé, sans réglage pour en retirer. Les langues non retenues disparaissent
des listes de langues : menu utilisateur, *Mon compte > Préférences*, fiche utilisateur,
valeurs par défaut de la configuration et formulaires de traduction (notifications,
intitulés…). La page de connexion de GLPI n'affiche pas de liste de langues. Aucune langue
choisie = toutes les langues (comportement de GLPI).

- Filtre d'affichage seulement : un utilisateur qui utilise déjà une autre langue la garde
  (elle reste affichée dans sa liste) jusqu'à ce qu'il en choisisse une retenue.
- Script : `resources/languages.js`, servi par `front/languages.js.php` (session requise)
  précédé des codes retenus. Il vise les `<select name="language">`, y
  compris ceux des onglets chargés plus tard ; Select2 relit les options à chaque ouverture.
- Stockage : clé `languages` (codes séparés par des virgules, ex. `fr_FR,en_GB`, ou vide).

### Logos par entité

Onglet **Logo** de la fiche d'une entité (*Administration > Entités*) : logo principal et
logo réduit propres à cette entité. Les utilisateurs voient dans le menu le logo de leur
entité active ; une entité sans logo prend celui de son parent le plus proche qui en a un,
et à défaut le logo général de la configuration du plugin.

Exemple : Aptitude > JSON > JSON Abidjan. JSON dépose son logo : les utilisateurs de JSON
et de JSON Abidjan le voient. JSON Abidjan dépose ensuite le sien : seuls ses utilisateurs
le voient. Changer d'entité dans le sélecteur change le logo.

- Les deux logos viennent toujours de la même entité ; s'il en manque un, l'autre le
  remplace (jamais le logo réduit d'un parent à côté du logo principal d'un enfant).
- Droits : il faut pouvoir modifier les entités (*Entités* / *Modifier* dans le profil) et
  avoir accès à l'entité. L'administrateur d'un client change donc les logos de son entité
  et de ses sous-entités, pas ceux des autres clients ni de l'entité racine.
- Les logos d'une entité ne sont servis (`front/asset.php?slot=…&entity=<id>`) qu'à un
  utilisateur connecté qui a accès à cette entité ; le logo d'un parent est servi au nom de
  l'entité active, sans donner accès au parent. Sans session : 404.
- Le tableau de bord en plein écran prend aussi le logo principal de l'entité.
- La page de connexion garde le logo général : avant la connexion, l'entité n'est pas connue.
- Stockage : `files/_plugins/custombranding/entities/<id>/logo_main.<ext>` et
  `logo_reduced.<ext>`, mêmes contrôles que les logos généraux. Une entité supprimée
  définitivement emporte ses logos (hook `item_purge`).

### Nom de l'entité affiché

GLPI affiche le chemin complet de l'entité active, avec ses entités parentes, dans
l'en-tête, le menu utilisateur et le sélecteur d'entités, même quand l'utilisateur
n'est pas habilité sur ces parentes. Le plugin fait commencer ce nom à la première
entité sur laquelle l'utilisateur a une habilitation.

- En-tête et menu utilisateur : hook `change_entity` (`inc/entitypath.class.php`),
  appliqué à la connexion et à chaque changement d'entité.
- Sélecteur d'entités : `public/js/entitypath.js` raccourcit les entrées de premier
  niveau de la réponse de `ajax/entitytreesons.php` (GLPI 11/12).
- Un utilisateur habilité sur l'entité racine voit toujours le chemin complet.
- Le suffixe « (Arborescence) » ou « (Arborescence complète) » ajouté par GLPI est retiré,
  pour tous les profils (« ANAGED » au lieu de « ANAGED (Arborescence) ») : les sous-entités
  restent incluses, seul le libellé change.
- Seul le libellé change : droits et données visibles restent ceux de GLPI.
  Ailleurs (colonne « Entité » des listes, fiches), GLPI affiche toujours le chemin complet.

Compatibilité : **GLPI 10.0.18 → 12.0.x** (sources de 10.0, 11.0 et 12.0 vérifiées).
Le code reste compatible PHP 7.4 pour GLPI 10 ; GLPI 12 exige lui-même PHP 8.3+.
GLPI 10.0.18 est la première version qui expose les hooks `*_anonymous_page`
nécessaires pour habiller la page de connexion. La borne haute (`12.0.99`) est
définie dans `setup.php` : la relever seulement après vérification sur GLPI 13.

### Notes GLPI 12

- **CSRF** : GLPI 12 ne vérifie plus de jeton mais l'origine de la requête
  (en-têtes `Sec-Fetch-Site` / `Origin`). `Html::closeForm()` n'émet plus de jeton :
  le même code fonctionne en 10, 11 et 12.
- **API supprimées** : `Html::displayNotFoundError()` et `Plugin::getWebDir()` ne sont
  utilisées que sur GLPI 10 (branches conditionnelles) ; en 11/12 le plugin lève une
  `NotFoundHttpException` et construit ses URL sous `/plugins/custombranding`.
- `inc/includes.php` (inclusion dépréciée en 12) n'est inclus que sous GLPI 10.
- Inchangés depuis GLPI 11 : routage `front/` et `public/`, pare-feu
  (`Firewall::addPluginStrategyForLegacyScripts`), hooks CSS/JS/en-tête, sélecteurs
  `.glpi-logo` et variables CSS de la palette.

## Espace client (GLPI 12)

Règles et écrans propres aux **comptes clients**, repris le 2026-12-21 de l'ancien plugin
« Espace client ». Un compte client est un compte dont le profil actif n'a **aucune
habilitation sur l'entité racine** (un utilisateur ou l'admin d'un client). C'est
le profil qui compte, pas l'entité choisie dans le sélecteur : un technicien Aptitude qui se
place sur un client reste un compte Aptitude (`inc/clientaccount.class.php`). Les comptes
Aptitude, la ligne de commande et les tâches automatiques ne sont pas concernés.

Rien à régler : ces fonctions sont actives dès GLPI 12 et ne font rien en GLPI 10 ou 11.

### Frise d'étapes du ticket

En haut d'un ticket, le client voit où en est sa demande :

**Reçu → [Validation] → Pris en charge → Résolu → Clos**

Avec le réglage par défaut de GLPI (*Entités > Assistance > Afficher les propriétés du
ticket en self-service* = Non), un client ne voit sinon qu'une pastille de couleur à côté
du titre. La frise reprend la maquette validée le 2026-12-21 (canevas « Suivi des tickets
côté client »).

| Statut GLPI | Étape en cours | Précision affichée |
|---|---|---|
| Nouveau | Reçu | « En attente de prise en charge » |
| Nouveau ou Validation, validation demandée | Validation | « En attente de validation », « Validation refusée » (orange) ou « Validée · en attente de prise en charge » |
| En cours (attribué), pas encore pris en compte (ingénieur assigné d'office par le contrat) | Reçu | « En attente de prise en charge » |
| En cours (attribué) | Pris en charge | « Par le support Aptitude » (nom de l'application, carte *Nom de l'application* ; à défaut « Un technicien s'en occupe ») |
| En cours (planifié) | Pris en charge | « Intervention le 15/12 à 14:00 » : début de la prochaine tâche planifiée que l'utilisateur peut voir ; sinon « Intervention planifiée » |
| En attente | Pris en charge, en orange avec une pause | Motif d'attente choisi par le technicien ; sans motif, « En attente » |
| Résolu | Résolu | « À confirmer » si l'utilisateur peut approuver la solution, suivi de « clôture auto le 22/12 » si l'entité ferme les tickets résolus au bout de N jours et que ce jour n'est pas passé |
| Clos | toutes faites | — |

- Une étape faite porte une coche et sa date (ouverture, validation acceptée, prise en
  compte, résolution, clôture). L'année n'apparaît que si ce n'est pas l'année en cours ;
  le jour et le mois suivent la préférence *Format des dates* de l'utilisateur.
- **Confirmer la résolution** : le client répond dans l'encart *Approbation de la solution* de
  GLPI (Refuser / Approuver), placé au bout de la discussion ; la frise n'ajoute pas de bouton.
  GLPI n'affiche cet encart qu'au compte demandeur du ticket (ou membre d'un groupe demandeur)
  dont le profil permet *Résolu → Clos* (*Profils > [profil] > Cycles de vie*). Un profil créé
  en interface simplifiée part sans cette case : la cocher, sinon ni encart ni « À confirmer ».
- L'étape Validation n'apparaît que si une validation a été demandée. Un ticket attribué
  alors que la validation attend encore garde cette étape en orange.
- **Qui la voit** : l'interface simplifiée (self-service), et les comptes clients en
  interface standard (admin d'entité).
- Sous 560 px de large, la frise se resserre (petites pastilles, une ligne « Pris en
  charge · En attente » en dessous). Les lecteurs d'écran lisent une liste « Avancement du
  ticket » et l'étape en cours (`aria-current="step"`).
- Hook `pre_show_item` (`inc/ticketprogress.class.php`) ; style `public/css/progress.css`,
  chargé sur la seule page `front/ticket.form.php`. Rien n'est stocké.

### La formule du client dans l'en-tête

Un compte client voit sa formule dans l'en-tête de chaque page : **« Assistance 24x7 »**
ou **« Assistance 8x5 »**. Le badge se place juste à gauche de la cloche (portail
self-service moderne) ; en interface standard, sans cloche, à gauche du menu utilisateur
(à partir de 992 px de large). Au survol : « Formule GOLD : assistance 24 h/24, 7 j/7 »,
« Formule SILVER : assistance du lundi au vendredi, de 08:00 à 17:00 ». Sur téléphone
(portail), seule la couverture reste (« 24x7 »).

- Source : les contrats en cours de l'entité active → leur type de contrat (la formule,
  plugin **formule**) → le SLA de la formule → la couverture 8x5 ou 24x7 de son onglet
  *Objectifs SLA*, avec ses jours et heures.
- Contrat en cours, même règle que le plugin formule : ni supprimé ni modèle, et
  reconduction tacite, ou sans date de début, ou sans durée, ou pas encore échu.
- Comptent les contrats de l'entité et ceux de ses entités parentes marqués
  « sous-entités », sauf l'entité racine (contrats d'Aptitude).
- Plusieurs contrats de couvertures différentes : « Assistance 24x7 · 8x5 », chaque
  formule dans l'info-bulle.
- Aucun contrat à formule, plugin formule désactivé, compte Aptitude : pas de badge.
- `inc/formulabadge.class.php` passe la couverture à la page dans une balise
  `<meta name="custombranding-formula">` (hook `add_header_tag`) ; `public/js/formula.js`
  place le badge, `public/css/formula.css` le met en forme. Rien n'est calculé pour les
  appels AJAX.

### « Titre » devient « Fonction »

En français, le titre d'un utilisateur s'appelle **Fonction** :

| Où | Avant | Après |
|---|---|---|
| Fiche utilisateur, carte d'un acteur du ticket, correspondance LDAP et SSO, balises de notification, statistiques | Titre | Fonction |
| Liste des valeurs (*Configuration > Intitulés*) | Titres d'utilisateur | Fonctions d'utilisateur |

- Traduction locale `files/_locales/core_custombranding/fr_FR.php`, mécanisme prévu par
  GLPI : écrite à l'installation et à la mise à jour (GLPI 12), retirée à la
  désinstallation (`inc/userlabels.class.php`).
- Seul le « Titre » d'une personne change (contexte `person` de GLPI) ; celui d'un ticket,
  d'un article ou d'un contact reste « Titre ».

### « Numéro » d'un contrat devient « Référence de contrat »

En français, dans la fiche, la liste, la recherche, les exports, les contrats d'un ticket, d'un
fournisseur ou d'un matériel, et les balises de notification. La colonne de la base (`num`) garde
son nom. Même mécanisme que « Fonction » ; la colonne ajoutée à la liste des matériels passe par
`inc/contractlabels.class.php`.

### « Durée initiale du contrat » et « Alertes par mail »

En français, **Durée du contrat** et **Période d'alerte**, dans la fiche et les listes de contrats (depuis la
1.4.1). « Alertes par mail » change aussi dans la recherche des informations financières des matériels, où
GLPI emploie le même texte. Même mécanisme que « Fonction ».

### L'admin client gère les utilisateurs de ses entités

Un admin client (compte client dont le profil a les droits sur les utilisateurs) crée,
lit, modifie, supprime et purge les utilisateurs de ses entités, et seulement eux.

**Réglage du profil** (*Administration > Profils > [profil de l'admin client] >
Administration > Utilisateurs*) : cocher Lecture, Créer, Mettre à jour, Supprimer, Purger.

| Action | Règle |
|---|---|
| Modifier, supprimer, purger un utilisateur | **toutes** ses habilitations sont dans les entités de l'admin, et il n'a pas plus de droits que lui |
| Ajouter, modifier, supprimer une adresse e-mail d'un utilisateur | même règle, quel que soit le chemin (fiche, adresse directe, API) |
| Créer un utilisateur | sa première habilitation va dans une entité de l'admin |
| Ajouter ou déplacer une habilitation | refusé hors des entités de l'admin, quel que soit le chemin (formulaire, API, autre plugin) |

Un utilisateur partagé entre deux clients, ou un technicien Aptitude habilité aussi chez
le client, n'est modifiable que par Aptitude. L'admin se modifie toujours lui-même. Sur une
fiche qu'il ne peut pas modifier, il ne voit ni Enregistrer ni Supprimer ; un envoi forcé
reçoit un refus (403). Message : « Vous ne pouvez rattacher un utilisateur qu'à vos propres
entités. » ou « Vous ne pouvez pas modifier les adresses e-mail de cet utilisateur. » Hooks
`item_can` (User, UserEmail), `pre_item_add` (User, UserEmail, Profile_User), `pre_item_update`
(User, UserEmail, Profile_User) : `inc/userscope.class.php`.

### L'admin client n'attribue que les profils User et Admin, et ceux de son entité

GLPI propose à un admin client tous les profils qui n'ont pas plus de droits que le sien.
Le plugin ne laisse que **User** et **Admin**, reconnus à leur nom (majuscules indifférentes,
constante `PluginCustombrandingProfilechoice::ALLOWED_NAMES`), et les profils créés pour son
entité (partie suivante).

| Où | Ce qui change |
|---|---|
| Création d'un utilisateur | la liste *Profil* ne propose que ces profils ; un profil par défaut d'une autre sorte (Self-Service) est remplacé par User |
| Onglet *Habilitations* d'un utilisateur, onglet *Utilisateurs* d'une entité | la liste *Profil* ne propose que ces profils |
| Enregistrement, quel que soit le chemin (formulaire, action de masse, API) | refus : « Vous ne pouvez attribuer que les profils User et Admin, ou ceux de votre organisation. » |

Une habilitation existante d'un autre profil reste modifiable tant que son profil ne
change pas. Listes : script écrit par `inc/profilechoice.class.php` (hooks `pre_item_form`
et `pre_show_tab`), qui filtre les réponses de la recherche de profils de GLPI.

### L'admin client crée des profils restreints pour son entité

*Administration > Profils*, l'écran de GLPI, est ouvert à l'admin client : un compte client en
interface standard dont le profil permet de créer des utilisateurs. Rien d'autre à cocher :
ne pas lui donner le droit *Profils* de GLPI, qui porte sur les profils de tous les clients.

| Où | Ce qui change |
|---|---|
| Liste | User, Admin et les profils de son entité ; jamais ceux d'un autre client |
| Création | le profil est rattaché à l'entité active et part sans aucun droit ; copier un profil est refusé |
| Fiche | seuls les profils de son entité se modifient ; User et Admin sont en lecture |
| Droits | un droit que l'admin n'a pas ne s'affiche pas et n'est jamais enregistré ; contrats en lecture au plus ; Profils, Entités, Configuration, Règles, Notifications, Inventaire… toujours refusés |
| Onglets | *Configuration*, *Utilisateurs*, *Historique*, *Tous* et ceux des plugins sont retirés, comme la case *Profil par défaut* |
| Nom | refusé s'il est vide ou déjà pris par un profil commun ou de son entité ; deux clients peuvent avoir le même |
| Suppression | refusée tant que le profil est attribué à un utilisateur |

Un profil de l'entité ne s'attribue que dans cette entité et ses sous-entités. Qui le porte ne
gère pas les profils, même s'il peut créer des utilisateurs. Aptitude voit tous les profils, avec
une colonne *Entité*. Supprimer l'entité retire le rattachement, pas le profil. Table
`glpi_plugin_custombranding_profileentities` ; `inc/entityprofiles.class.php`,
`public/js/entityprofiles.js` et `public/css/entityprofiles.css`.

### L'admin client crée des fonctions pour son entité, et ne voit que celles-là

Dans GLPI, la liste *Fonction* (« Titre ») d'un utilisateur est commune à toutes les entités. Pour
un compte client :

- la fonction qu'il ajoute avec le bouton **+** de la fiche utilisateur appartient à son entité
  active. Il faut les droits *Lecture* et *Création* des *Intitulés* dans son profil (Admin les a) ;
- la liste, la recherche et l'API ne donnent que les fonctions de ses entités ; ni celles d'un
  autre client, ni les fonctions communes ;
- un nom déjà pris dans son entité est refusé ; deux clients peuvent avoir la même fonction ;
- donner une autre fonction à un utilisateur ou à un contact est refusé, le reste de la fiche est
  enregistré. Une fonction commune déjà portée reste affichée tant qu'il ne la change pas ;
- après un ajout, la fenêtre **+** revient à un formulaire vide, avec la confirmation.

Aptitude voit toutes les fonctions, avec une colonne *Entité* dans *Configuration > Intitulés* et
l'entité entre parenthèses dans la liste déroulante. Celles qu'elle crée sont communes. C'est elle
qui renomme ou supprime la fonction d'un client. À la première installation, une fonction qui ne
sert que dans une seule entité lui est rattachée. Supprimer l'entité retire le rattachement, pas la
fonction. Table `glpi_plugin_custombranding_titleentities` ; `inc/entitytitles.class.php`.

### Un compte client ne voit que les utilisateurs et les contrats de ses entités

Tout compte client, admin compris, ne voit que les utilisateurs habilités dans une de ses
entités, et lui-même ; GLPI montre sinon toute personne habilitée sur une entité parente
avec les sous-entités (toute l'équipe Aptitude). Liste et recherches, fiche et carte d'un
utilisateur, intervenants d'un ticket, d'un problème, d'un changement : hooks
`add_default_where`, `item_can` (lecture) et `filter_actors`
(`inc/uservisibility.class.php`).

Les listes déroulantes d'utilisateurs (supérieur d'un utilisateur, utilisateur d'un matériel,
approbateur…) suivent la même règle, recherche comprise : avant que GLPI ne calcule la liste, les
personnes habilitées sur une entité parente sont ajoutées à celles qu'il doit exclure. Le supérieur
est aussi contrôlé à l'enregistrement : une personne d'ailleurs est refusée avec un message, le
reste de la fiche est enregistré. Un supérieur déjà en place et non modifié est gardé.

De même, les contrats d'une entité parente marqués « sous-entités » sont retirés de la
liste et des recherches, et leur fiche est refusée (`inc/contractscope.class.php`). Un
compte habilité sur une entité avec ses sous-entités voit les contrats de celles-ci.

### Contrats en lecture seule pour un compte client

Le contrat est fixé par l'ESN. Un compte client, même l'admin d'une entité dont le profil a
tous les droits sur les contrats, les consulte sans pouvoir les créer, les modifier ni les
supprimer (`inc/contractscope.class.php`) :

- sur les pages de contrat (liste, fiche, onglets, actions groupées), ses droits de session
  sont ramenés à la lecture (et à la lecture des notes) : fiche sans bouton, liste sans
  bouton de création ni action groupée de modification. Ailleurs, le droit du profil est
  laissé intact : GLPI s'en sert pour savoir quels profils un admin peut attribuer ;
- les champs de la fiche sont grisés (`public/js/contractreadonly.js`, chargé sur la page
  d'un contrat pour un compte client) ;
- côté serveur, modifier, supprimer ou créer un contrat est refusé partout (hooks `item_can`
  et `pre_item_add`).

Il ne rattache ni ne détache non plus un matériel ou un document d'un contrat : les
matériels d'un contrat décident du contrat d'un ticket (plugin formule), donc de ses SLA
(`inc/contractlinks.class.php`). Les onglets « Contrats » d'un matériel et « Documents »
d'un contrat sont affichés sans formulaire d'ajout ni actions groupées, et l'ajout ou le
retrait du lien est refusé côté serveur. L'onglet « Contenu de l'offre » (plugin formule)
est grisé de la même façon.

### Coûts et fournisseurs d'un contrat : notre équipe seulement

Pour tout compte client, admin ou utilisateur, quels que soient ses droits
(`inc/contractprivacy.class.php`) :

- **liste, recherche, exports** : ni coût, ni budget, ni fournisseur, ni entité, même enregistrés
  dans les préférences ou écrits dans l'adresse ; pas de coût de contrat dans la liste des matériels ;
- **fiche** : onglets *Coûts* et *Fournisseurs* vides et sans titre
  (`public/css/contractprivacy.css`), lignes correspondantes de l'historique retirées, comme celles
  qui nomment les responsables du contrat (plugin formule) ; onglet *Contrats* d'un matériel sans
  fournisseur ni entité ;
- **budget** qui paie un contrat : onglets de dépenses vides ;
- **adresses directes** (`contractcost.form.php`, `contract_supplier.form.php`…) : erreur 403 ;
- **API** : lecture, ajout, modification et suppression refusés, liste vide ; dans l'API v2, ni
  `costs` dans un contrat, ni objet `ContractCost`. L'historique n'est pas fourni par l'API à un
  compte client, quel que soit l'objet ; à l'écran, il reste visible, filtré ligne à ligne.

### Un client d'une seule entité ne voit pas les entités

Pour un compte client qui n'a accès qu'à une entité (`inc/entityprivacy.class.php`), rien ne
montre qu'il existe des entités. Les comptes Aptitude ne sont pas concernés.

- **Affichage** : GLPI se croit en « entité unique » (`$_SESSION['glpi_multientitiesmode']`) :
  plus de colonne, d'étiquette, de sélecteur ni de champ « Entité » ou « Sous-entités ». Le nom
  de l'entité active est vide dans l'en-tête et le menu utilisateur.
- **Recherche, listes, exports** : critères et colonnes d'entité retirés, même enregistrés dans
  les préférences ou écrits dans l'adresse. GLPI n'ayant pas de point d'accroche pour cela, le
  cache d'options de recherche (`SearchOption::$search_options_cache`) est modifié par
  réflexion : **à revérifier à chaque mise à jour de GLPI**.
  Pour les utilisateurs, la colonne « Profils (Entité) » est remplacée par « Profils ».
- **Listes déroulantes** (équipement d'un formulaire de ticket, lieu, groupe, acteurs…) : GLPI
  range les choix sous le nom de leur entité ; ils sont proposés directement, sans ce titre.
- **Fiche utilisateur, préférences, Habilitations** : « Entité », « Entité par défaut » et
  « Récursif » sont cachés (`public/css/entityprivacy.css`) et vidés de leur libellé et de leurs
  noms. Côté serveur, « Récursif » vaut toujours « non » à la création, et la valeur existante
  est gardée à la modification, comme « Entité par défaut ».
- **Création** : un objet sans entité envoyée va dans celle du compte.
- **Courriels** : les balises d'entité sont vides pour un destinataire client, et pour une
  adresse sans compte sur un ticket. L'équipe Aptitude les reçoit toujours.

Un compte client habilité sur **plusieurs** entités (ou sur une entité et ses sous-entités)
garde l'affichage habituel : sans sélecteur, il ne pourrait plus passer de l'une à l'autre.

### L'admin client n'a ni Configuration ni Entités

L'admin d'une entité cliente garde le profil Admin (`inc/clientpages.class.php`), sans :

- **le menu Configuration**, et les intitulés (lieux, catégories, types de contrat…) ;
- **le menu Entités**, et les pages d'administration qui citent des entités ou d'autres
  comptes : Règles, Profils, Inventaire, Journaux.

Ces entrées disparaissent du menu et de « Chercher dans le menu ». Leurs adresses, onglets,
listes et exports sont refusés (erreur 403), avant tout calcul de la page. Les droits du profil
ne changent pas : GLPI les compare à ceux du profil qu'un admin attribue.

Le bouton « + » d'une liste déroulante (créer une fonction, un lieu) reste permis, selon les
droits du profil.

Ces réglages sont communs à tous les clients. Un compte client les lit, mais ne peut ni les modifier
ni les supprimer, par aucun chemin (page, action en masse, API) : GLPI le refuse sur l'objet lui-même.
Il ne peut pas non plus créer de règle.

### Types de matériel visibles, client par client

Onglet **Types** de la fiche d'une entité (*Administration > Entités*), sous *Logo* : les types de
matériel que l'admin de ce client voit dans le menu *Parc* (`inc/clienttypes.class.php`). Le nombre
à côté d'un type est celui des matériels de l'entité et de ses sous-entités.

- **D'origine, les ordinateurs sont masqués** à tous les admins clients.
- L'onglet de l'**entité racine** règle tous les clients qui n'ont pas leur propre réglage. Pour un
  client différent, désactiver *Même réglage que l'entité parente* sur sa fiche et cocher ses types.
  Un sous-site suit son client, sauf s'il a son propre réglage.
- *Software* (les applicatifs) se règle au même endroit que les types de matériel.
- Un type masqué quitte le menu, la recherche, *Hardware* et les tableaux de bord du plugin
  advanceddashboard ; ses pages sont refusées (erreur 403). Rien n'est supprimé.
- L'équipe Aptitude voit toujours tout, et elle seule a cet onglet. L'interface simplifiée, qui n'a
  pas de menu *Parc*, n'est pas concernée.
- Le formulaire de ticket ne change pas : un client peut toujours y choisir un ordinateur. Pour le
  régler par client, voir le plugin `perimetre`.
- Technique : le droit du type est retiré de la session du compte client, sauf sur les requêtes qui
  portent sur des utilisateurs ou des profils, où GLPI compare ce droit à celui du profil attribué.
  Le profil enregistré ne change pas. Baies, PDU et équipements passifs partagent un même droit : ils
  sont seulement retirés du menu et leurs pages refusées.
- Stockage : clé `client_types` de la configuration (types masqués par entité).

#### Ajouter ou supprimer un type

Bas du même onglet (`inc/assettypes.class.php`), avec le droit *Configuration* de GLPI : pour un
matériel qui n'est ni un ordinateur, ni du matériel réseau, ni aucun autre type de la liste.

- **Ajouter** : un nom, un nom au pluriel (celui du menu, facultatif) et une icône. Le type a aussitôt
  son entrée dans *Parc*. Ajouté depuis la fiche d'un client, il n'est visible que de ce client (et de
  ses sous-entités), qui a dès lors son propre réglage ; depuis l'entité racine, il est visible de tous.
- **Supprimer** : seulement un type ajouté qui n'a plus aucun matériel, corbeille et gabarits compris.
  GLPI, lui, supprimerait les matériels avec le type. Les types d'origine de GLPI ne se suppriment
  pas : les décocher les masque.
- **Modifier** : page native de GLPI (*Configuration > Actifs personnalisés*), pour renommer, choisir
  les champs, les capacités ou les droits.
- Un type ajouté est une définition d'actif de GLPI, commune à toutes les entités. Il reprend du
  matériel réseau les droits de chaque profil, les profils qui peuvent le lier à un ticket et les
  statuts proposés ; sa fiche a les onglets contrats, documents, gestion, ports réseau et historique.

### Même formulaire de ticket pour l'admin client

L'admin client ouvre les mêmes formulaires qu'un utilisateur, jamais le grand formulaire de
l'interface standard, qu'il parte du bouton « Nouveau ticket », du « + » de la liste des tickets
ou de l'onglet *Tickets* d'un matériel ou d'un utilisateur :

- un seul formulaire proposé par le bouton : il s'ouvre directement ;
- plusieurs : le catalogue de services, ou le premier formulaire si le catalogue est désactivé
  pour l'entité ou masqué (les autres sont dans la colonne de menu) ;
- aucun formulaire ouvert au compte, ni catalogue : le formulaire de GLPI reste affiché.

Si le **profil User** a ses propres tuiles d'accueil, l'admin client reçoit les mêmes : GLPI ne
permet pas d'en régler sur un profil de l'interface standard, et lui donnerait celles de
l'entité. Le **contrôle d'accès** de chaque formulaire s'applique toujours : un formulaire
réservé au profil User reste fermé au profil Admin, il faut l'y ajouter. En attendant, l'admin
client garde les formulaires de l'entité.

Depuis l'onglet *Tickets* d'un matériel, celui-ci n'est pas repris : il se choisit dans le
formulaire, comme pour un utilisateur.

### Liste « Mes tickets » d'un compte client

- Colonnes : référence, titre, date d'ouverture, demandeur, ingénieur, priorité, dernière
  modification, statut. Ni catégorie ni temps de résolution. Un compte qui a choisi ses propres
  colonnes dans GLPI les garde.
- Pour tous les profils, « Demandeur - Demandeur » devient « Demandeur » et « Attribué à -
  Technicien » devient « Ingénieur » (`inc/ticketlist.class.php`).
- Les boutons *Gabarits* et *Kanban global* disparaissent pour les comptes clients.

### L'admin client a la présentation du portail

Avec le portail self-service moderne, l'admin client garde l'interface standard et ses droits,
avec la présentation de l'utilisateur (`PluginCustombrandingPortal::isClientAdmin()`) :

- même colonne de menu : les entrées de l'utilisateur d'abord, puis les rubriques Parc,
  Gestion, Outils et Administration. Il n'a qu'une rubrique *Assistance* : ce que l'interface
  standard y range selon son profil (planning, statistiques…) suit *Mes tickets* ;
- même barre du haut : recherche de tickets, cloche des tickets en attente, « Nouveau ticket » ;
- même accueil, à la place des onglets « Vue personnelle », « Vue globale »…

La mise en page horizontale de GLPI, que la feuille de style place en colonne, est imposée dans
la session seulement : la préférence enregistrée de l'utilisateur ne change pas.

### Un compte client ne voit pas les identifiants internes

Les identifiants de GLPI renseignent sur notre activité. Un compte client ne les voit plus
(`inc/idprivacy.class.php`), et chaque ticket porte une référence propre à son entité, « T-00042 »
(`inc/ticketref.class.php`) :

- **Numérotation** : une suite par entité, donnée à la création du ticket. Un ticket déplacé vers
  une autre entité reçoit un numéro de celle-ci. Un numéro n'est jamais réutilisé. Les tickets
  existants sont numérotés dans l'ordre de leur création à l'installation ou à la mise à jour.
- **Listes, recherche, exports** : la colonne « ID » des tickets devient « Référence » (affichage,
  tri, recherche) ; celle des autres types est retirée.
- **Titres et fiches** : « Titre - T-00042 » pour un ticket, sans numéro pour le reste ; de même
  dans les tickets liés, les onglets « Tickets » et les listes déroulantes.
- **Historique**, à l'écran et à l'export : sans identifiants, ni lignes qui citent une entité.
- **Courriels de tickets** : « [GLPI T-00042] » en objet et dans la balise `##ticket.id##`.

Notre équipe voit les deux : « Titre (476 · T-00042) » sur la fiche, et la colonne « Référence
client » dans la liste des tickets, ajoutée à la première installation. Deux clients peuvent avoir
la même référence : l'entité les distingue. Balise `##ticket.reference##` pour les modèles de
notifications.

L'identifiant reste visible dans l'adresse des pages (`ticket.form.php?id=476`), donc aussi dans
les liens des courriels, et dans les en-têtes techniques des courriels.

**Réponses par courriel** : GLPI rattache une réponse à son ticket par les en-têtes `In-Reply-To`
et `References`, avant de lire l'objet ; rien ne change pour un client qui répond. Un nouveau
message, écrit sans « Répondre », dont le client recopie seulement l'objet, crée un nouveau ticket.
La référence n'a volontairement pas la forme `#0000042`, que GLPI prendrait pour l'identifiant d'un
autre ticket.

## Architecture

```
custombranding/
├── setup.php                  Métadonnées, compatibilité, hooks, droits
├── hook.php                   Installation / mise à jour / désinstallation, hooks change_entity, change_profile, redefine_menus et display_central
├── inc/
│   ├── assetimport.class.php  Importer un parc : menu, étapes et page
│   ├── assetloader.class.php  Importer un parc : contrôle des lignes, création des équipements
│   ├── assetsheet.class.php   Importer un parc : modèle Excel, lecture du fichier
│   ├── bell.class.php         Cloche de l'en-tête : groupes et tickets affichés
│   ├── bellread.class.php     Cloche : ce que chaque utilisateur a déjà vu
│   ├── clientaccount.class.php  Espace client : compte client (sans habilitation sur la racine)
│   ├── clientassets.class.php  Portail : carte « Vos équipements » de l'accueil
│   ├── clientchoice.class.php  Un client à la fois : page de choix et pages de blocage
│   ├── clientlist.class.php   Un client à la fois : clients d'un ingénieur, nombres de tickets
│   ├── clientpages.class.php  Espace client : menus et pages fermés à l'admin client, son accueil
│   ├── clientspace.class.php  Un client à la fois : client choisi, contrôle de chaque requête
│   ├── clienttypes.class.php  Espace client : types de matériel visibles par l'admin, onglet « Types » des entités
│   ├── config.class.php       Configuration (API Config de GLPI) + formulaire
│   ├── contractitems.class.php  Équipements d'un contrat : liste, fenêtre d'ajout, choix à la création
│   ├── contractlabels.class.php  Colonnes des contrats dans les listes : référence, statut calculé
│   ├── contractlinks.class.php  Espace client : ni matériel ni document rattaché à un contrat
│   ├── contractprivacy.class.php  Espace client : coûts et fournisseurs des contrats réservés à notre équipe
│   ├── contractscope.class.php  Espace client : contrats de ses entités seulement, en lecture seule
│   ├── dropdowns.class.php    Intitulés masqués de la page « Intitulés » (configuration, script)
│   ├── entitylogo.class.php   Logos par entité : onglet « Logo » des entités, choix du logo affiché
│   ├── entityprivacy.class.php  Espace client : entités invisibles pour un client d'une seule entité
│   ├── entityprofiles.class.php  Espace client : profils créés par l'admin pour son entité
│   ├── entitytitles.class.php  Espace client : fonctions créées par l'admin pour son entité
│   ├── entitypath.class.php   Nom de l'entité active sans les entités parentes non habilitées
│   ├── font.class.php         Police de l'interface : famille, graisse de chaque usage, aperçu
│   ├── formulabadge.class.php Espace client : formule du client dans l'en-tête (plugin formule)
│   ├── hometabs.class.php     Onglets de l'accueil masqués (configuration, style, script)
│   ├── idprivacy.class.php    Espace client : identifiants internes masqués (listes, fiches, historique, courriels)
│   ├── image.class.php        Validation des envois, stockage, diffusion des images
│   ├── language.class.php     Langues proposées (configuration, script)
│   ├── login.class.php        Page de connexion en deux colonnes (style, script, illustration)
│   ├── menu.class.php         Entrées et sections du menu principal masquées
│   ├── portal.class.php       Portail self-service moderne (tableau de bord, menu, script)
│   ├── portalmenu.class.php   Entrées masquées du menu de ce portail
│   ├── profilechoice.class.php  Espace client : profils attribuables par l'admin
│   ├── searchoptions.class.php  Espace client : options de recherche modifiées le temps d'une page
│   ├── stylesheet.class.php   Génération de la feuille de style dynamique
│   ├── teamcontracts.class.php Profils de l'équipe : « Ses contrats seulement »
│   ├── teamprofiles.class.php Profils de l'équipe : menus masqués, « Ses tickets seulement »
│   ├── ticketlist.class.php   Liste des tickets : titres des colonnes, colonnes des comptes clients
│   ├── ticketprogress.class.php Espace client : frise d'étapes du ticket
│   ├── ticketref.class.php    Espace client : référence des tickets propre à chaque entité
│   ├── toolbox.class.php      Compatibilité GLPI 10/11, URL, échappement, couleurs, cache HTTP
│   ├── formfields.class.php   Champs masqués d'une fiche : base commune (configuration, style)
│   ├── formtabs.class.php     Onglets retirés d'une fiche : base commune (configuration, style, script, hooks)
│   ├── computerfields.class.php Champs masqués de la fiche ordinateur
│   ├── networkfields.class.php Champs masqués de la fiche matériel réseau
│   ├── softwarefields.class.php Champs masqués de la fiche d'une application (Software)
│   ├── contractfields.class.php Champs masqués de la fiche contrat
│   ├── ticketfields.class.php Champs masqués du ticket
│   ├── contracttabs.class.php Onglets retirés de la fiche contrat
│   ├── assetmenu.class.php    Menu Parc en deux entrées, Hardware et Software : filtres, statuts
│   ├── assettabs.class.php    Onglets retirés des fiches de matériel
│   ├── softwaretabs.class.php Onglets retirés de la fiche d'une application
│   ├── assettypes.class.php   Types de matériel ajoutés par l'équipe : création, suppression (onglet « Types »)
│   ├── contracttypes.class.php Contrat : types masqués du menu absents du choix d'un élément
│   ├── userfields.class.php   Champs masqués de la fiche utilisateur
│   ├── userlabels.class.php   Traduction locale « Titre » → « Fonction », « Numéro » → « Référence de contrat »
│   ├── userscope.class.php    Espace client : l'admin gère les utilisateurs de ses entités
│   ├── usertabs.class.php     Onglets retirés de la fiche utilisateur
│   └── uservisibility.class.php Espace client : utilisateurs de ses entités visibles
├── front/
│   ├── assetimport.php        Importer un parc : page, modèle à télécharger (session requise)
│   ├── bell.php               Contenu de la cloche, en JSON (session requise)
│   ├── clientspace.php        Page de choix du client (session requise)
│   ├── clienttypes.form.php   Onglet « Types » d'une entité : enregistrement, ajout, suppression (session requise)
│   ├── config.form.php        Page d'administration (clé à molette)
│   ├── assettabs.js.php       Script des onglets retirés des fiches de matériel (session requise)
│   ├── softwaretabs.js.php    Script des onglets retirés de la fiche d'une application (session requise)
│   ├── contractitems.php      Équipements d'un contrat : équipements à proposer, ajout, retrait (session requise)
│   ├── contracttabs.js.php    Script des onglets retirés de la fiche contrat (session requise)
│   ├── entitylogo.form.php    Enregistrement de l'onglet « Logo » d'une entité (session requise)
│   ├── asset.php              Diffusion sécurisée des images (public ; logos d'entité : session requise)
│   ├── branding.css.php       Feuille de style dynamique (public)
│   ├── dropdowns.js.php       Script des intitulés masqués (session requise)
│   ├── hometabs.js.php        Script des onglets de l'accueil masqués (session requise)
│   ├── languages.js.php       Script des langues proposées (session requise)
│   ├── login.js.php           Script de la page de connexion en deux colonnes (public)
│   ├── portal.js.php          Script du portail self-service moderne (session requise)
│   └── usertabs.js.php        Script des onglets retirés de la fiche utilisateur (session requise)
├── resources/
│   ├── dropdowns.js           Retrait des intitulés masqués de la page « Intitulés »
│   ├── hometabs.js            Retrait des onglets masqués de la page d'accueil
│   ├── languages.js           Retrait des langues non retenues des listes de langues
│   ├── login-split.css        Style de la page de connexion en deux colonnes
│   ├── login-split.js         Œil du mot de passe, alerte majuscules, lien déplacé
│   ├── portal.css             Style du portail self-service moderne
│   ├── portal.js              Barre du haut, menu actif, filtres / tri / pagination de l'accueil
│   └── formtabs.js            Liste des petits écrans et onglet ouvert, fiches utilisateur, contrat et matériel
├── public/fonts/              Polices proposées, un dossier par police avec sa licence
├── public/images/login-illustration.jpg   Illustration par défaut
├── public/css/header.css      En-tête : recherche unique, « Find menu » masqué, style de la cloche
├── public/js/assetimport.js   Importer un parc : contrats du client choisi
├── public/css/assetimport.css Importer un parc : style de la page
├── public/js/assetmenu.js     Listes Hardware et Software : type précis du matériel réseau, statuts en couleur
├── public/js/bell.js          Cloche de l'en-tête
├── public/js/clientspace.js   Un client à la fois : nom du client, blocage d'un onglet
├── public/js/clientchoice.js  Page de choix : champ « Trouver un client »
├── public/css/clientspace.css Un client à la fois : menu, ticket, blocages
├── public/css/clientchoice.css  Page de choix du client
├── public/js/contractitems.js   Équipements d'un contrat : fenêtre d'ajout, retrait, nouveau contrat
├── public/css/contractitems.css Équipements d'un contrat : style de la liste et de la fenêtre
├── public/js/contracttabsorder.js  Ordre des onglets de la fiche contrat
├── public/css/progress.css    Espace client : style de la frise d'étapes
├── public/css/formula.css     Espace client : style du badge de la formule
├── public/css/contractprivacy.css  Espace client : titres des onglets Coûts et Fournisseurs d'un contrat
├── public/js/formula.js       Espace client : place le badge de la formule dans l'en-tête
├── public/js/contractreadonly.js  Espace client : grise les champs de la fiche contrat
├── public/js/branding.js      Remplacement du favicon
├── public/js/entitypath.js    Sélecteur d'entités : nom de l'entité sans son chemin
├── public/js/autocapitalize.js  Formulaires : majuscule à la première lettre d'une réponse texte
└── locales/                   custombranding.pot, fr_FR.po, fr_FR.mo
```

### Choix techniques

| Sujet | Choix | Raison |
|---|---|---|
| Configuration | `Config::setConfigurationValues('plugin:custombranding', …)` | Pas de table dédiée ; nettoyage par `Config::deleteConfigurationValues()` |
| Stockage des images | `GLPI_PLUGIN_DOC_DIR/custombranding` (par défaut `files/_plugins/custombranding`) | Hors du dossier du plugin : survit aux mises à jour, jamais servi directement |
| Noms de fichiers | Imposés : `<emplacement>.<ext>` (ex. `logo_main.png`) | Le nom envoyé n'est jamais utilisé : pas de path traversal possible |
| Logos par entité | Fichiers sous `entities/<id>/`, pas de table | Le disque dit quelles entités ont un logo : sans logo d'entité, aucune requête en base ; la désinstallation efface le dossier |
| Feuille de style | `Cache-Control: private, no-cache` | Son contenu dépend de la session (entité active, portail) : revalidée à chaque page, jamais gardée par un cache partagé |
| CSS dynamique | `front/branding.css.php` (et non `css/`) | GLPI 11/12 n'exécutent les PHP de plugins que dans `front/`, `ajax/`, `report/` |
| Script favicon | `public/js/branding.js` | GLPI 11/12 ne servent les fichiers statiques des plugins que depuis `public/` |
| Adresse des scripts `public/js/` (GLPI 11/12) | Date du fichier ajoutée (`?h=…`) | GLPI les fait garder un mois et ne suffixe que la version du plugin : sans ce repère, un script modifié resterait l'ancien jusqu'à un changement de version. Pas sous GLPI 10, qui refuse un nom de fichier suivi d'un paramètre |
| Script de la page de connexion | `front/login.js.php` (PHP) | Porte les textes traduits ; revalidé à chaque chargement comme la feuille de style |
| Accès anonyme (GLPI 11/12) | `Firewall::addPluginStrategyForLegacyScripts()` | `asset.php`, `branding.css.php` et `login.js.php` doivent fonctionner sur la page de connexion |
| Couleurs GLPI 11/12 | Variables CSS (`--tblr-primary`, `--glpi-mainmenu-bg`…) | Toute l'interface s'appuie dessus |
| Couleurs GLPI 10 | Variables + surcharges explicites (boutons, badges, liens, menu) | Bootstrap 5.1 compile ses couleurs |

### Sécurité

- **CSRF** : formulaires en POST fermés par `Html::closeForm()` ; vérification automatique
  par GLPI : jeton `_glpi_csrf_token` en v10 (hook `csrf_compliant`) et v11, en-têtes
  `Sec-Fetch-Site` / `Origin` en v12.
- **Droits** : page de configuration et clé à molette réservées à `config` / `UPDATE`
  (contrôlé dans le script ET, sous GLPI 11/12, par le pare-feu). Onglet « Logo » d'une
  entité : `entity` / `UPDATE` et accès à l'entité.
- **Envois** : liste blanche d'extensions par emplacement, taille maximale, type réel
  détecté par `finfo` (jamais le type déclaré par le navigateur), `getimagesize()` pour
  les images matricielles (type cohérent, dimensions ≤ 6000 px), analyse XML des SVG
  (racine `<svg>`, refus des scripts, gestionnaires `on*`, entités, ressources externes).
- **Import d'un parc** : `.xlsx` seulement (archive ZIP contrôlée, taille décompressée limitée),
  lu par PhpSpreadsheet sans calculer les formules ; lignes gardées dans le dossier temporaire de
  GLPI sous un nom aléatoire connu de la seule session ; client, contrat et droits revérifiés à la
  création.
- **Diffusion** : `slot` comparé à une liste blanche, chemin résolu par `realpath()` et
  contrôlé dans le dossier de stockage, type réel revérifié, `Content-Type` imposé,
  `X-Content-Type-Options: nosniff`, `Content-Security-Policy: … sandbox` (un SVG ouvert
  directement ne peut rien exécuter).
- **Sorties** : tout le HTML du formulaire est échappé (`htmlspecialchars`), les couleurs
  sont validées (`#rrggbb`) avant d'être écrites dans le CSS.
- **Aucune référence cassée** : une image n'apparaît dans le CSS ou le `<head>` que si son
  fichier existe ; sans personnalisation, la feuille de style est vide.

## Installation

1. Copier le dossier `custombranding` dans `plugins/` (ou `marketplace/`) de GLPI.
   Le nom du dossier doit être exactement `custombranding`.
2. Permissions (exemple Debian/Ubuntu, serveur web `www-data` ; `apache` sous RHEL) :

   ```bash
   cd /var/www/glpi                         # racine de GLPI
   # Code du plugin : lisible, non modifiable par le serveur web
   sudo chown -R root:root plugins/custombranding
   sudo find plugins/custombranding -type d -exec chmod 755 {} \;
   sudo find plugins/custombranding -type f -exec chmod 644 {} \;

   # Données : créé automatiquement à l'installation si GLPI_PLUGIN_DOC_DIR est inscriptible.
   # Sinon, le créer à la main (adapter le chemin si GLPI_VAR_DIR est déplacé, ex. /var/lib/glpi) :
   sudo install -d -o www-data -g www-data -m 750 files/_plugins/custombranding
   # SELinux (RHEL) : le dossier files/ doit déjà porter le contexte httpd_sys_rw_content_t
   ```

3. PHP : vérifier `upload_max_filesize` ≥ 5M et `post_max_size` ≥ 20M (six images
   peuvent être envoyées en une fois ; l'arrière-plan et l'illustration peuvent atteindre
   5 Mio chacun).
4. Installer et activer : *Configuration > Plugins* > **Installer** puis **Activer**,
   ou en ligne de commande (GLPI 10, 11 et 12) :

   ```bash
   sudo -u www-data php bin/console plugin:install --username=glpi custombranding
   sudo -u www-data php bin/console plugin:activate custombranding
   ```

5. Configurer : *Configuration > Plugins* > clé à molette de **Custom Branding**.

### Mise à jour

Remplacer le dossier du plugin, puis cliquer sur **Mettre à jour** dans *Configuration >
Plugins*. Les images (`files/_plugins/custombranding`) et les réglages sont conservés.
La mise à jour (GLPI 12) réécrit aussi les traductions locales (« Fonction »,
« Référence de contrat », « Durée du contrat », « Période d'alerte »). GLPI garde les traductions en cache : lancer `cache:clear`.

### Désinstallation

*Configuration > Plugins* > **Désinstaller** : supprime les clés `plugin:custombranding`
de `glpi_configs`, les images (logos des entités compris) et leur dossier, et la
traduction locale « Fonction » (`files/_locales/core_custombranding`) et les références des
tickets (« T-00042 » : une réinstallation renumérote). Une simple désactivation ne supprime rien.

## Procédure de test

Utiliser une fenêtre de navigation privée pour les tests de la page de connexion, et
l'onglet *Réseau* des outils de développement (aucune erreur 404 attendue).

1. **Droits** : la clé à molette apparaît pour un super-administrateur, pas pour un
   profil sans droit de mise à jour de la configuration.
2. **Sans personnalisation** : apparence native de GLPI ; `front/branding.css.php` répond
   200 avec une feuille vide (commentaire uniquement).
3. **Logos** : déposer logo principal et logo réduit, replier/déplier le menu (écran
   ≥ 992 px), passer en menu horizontal (préférences utilisateur).
4. **Page de connexion** : déposer logo et arrière-plan, se déconnecter, vérifier le rendu.
   Activer ensuite *Mise en page en deux colonnes* : carte avec l'illustration à gauche,
   logo centré sans titre, œil du mot de passe, « Mot de passe oublié ? » à droite de
   « Se souvenir de moi » ; sous 768 px de large, illustration en haut de la carte et carte
   centrée dans l'écran ; page « Mot de passe oublié » inchangée ; `front/login.js.php`
   répond 200 sans session.
5. **Favicon** : déposer une icône, recharger : l'onglet affiche la nouvelle icône
   (vider le cache si besoin : les navigateurs mémorisent fortement les favicons).
6. **Couleurs** : activer la couleur primaire et le fond du menu ; vérifier boutons, liens,
   menu ; tester avec une palette sombre dans les préférences utilisateur. Taper `#abc` dans
   le champ du code : la pastille passe à `#aabbcc` et l'interrupteur s'active ; taper `zz`
   : le champ passe en rouge puis reprend la couleur en cours à la sortie du champ.
7. **Envois refusés** (message d'erreur attendu, aucune image remplacée) :
   - fichier `.php` renommé en `.png` (contenu ≠ extension) ;
   - SVG contenant `<script>` ou `onload=` ;
   - image > 2 Mio pour un logo ; extension non listée (`.bmp`, `.html`).
8. **Suppression** : cocher « Supprimer l'image actuelle » : retour au visuel GLPI, sans 404.
9. **Mise à jour** : remplacer le dossier du plugin : les images restent en place.
10. **Sécurité de `asset.php`** (adapter l'URL ; `/marketplace/` au lieu de `/plugins/`
    si le plugin y est installé sous GLPI 10) :

    ```bash
    BASE=https://glpi.example.com
    # Emplacement inconnu / tentative de path traversal : 404 attendu
    curl -s -o /dev/null -w '%{http_code}\n' "$BASE/plugins/custombranding/front/asset.php?slot=../../config/config_db"
    curl -s -o /dev/null -w '%{http_code}\n' "$BASE/plugins/custombranding/front/asset.php?slot=logo_main%2F..%2F..%2Fconfig"
    # Image existante, sans session : 200 + en-têtes de sécurité
    curl -sI "$BASE/plugins/custombranding/front/asset.php?slot=logo_main" \
      | grep -i -E 'content-type|x-content-type-options|content-security-policy|etag'
    # Feuille de style accessible sans session
    curl -s "$BASE/plugins/custombranding/front/branding.css.php" | head -20
    # Formulaire de configuration sans session : redirection vers la connexion (302) ou refus
    curl -s -o /dev/null -w '%{http_code}\n' "$BASE/plugins/custombranding/front/config.form.php"
    ```

11. **Nom de l'application** : saisir « Aptitude », enregistrer : l'onglet affiche
    « Custom Branding - Aptitude », la page de connexion « Authentification - Aptitude ».
    Vider le champ : retour à « GLPI ».
12. **Formulaire client** : en libre-service, ouvrir « Signaler un incident », taper
    « bonjour » dans le Titre puis dans la Description : « Bonjour » les deux fois.
    Le suivi d'un ticket n'est pas modifié.
13. **Menu** : masquer *Parc > PDU* et le *Tableau de bord* de l'Assistance : ils
    disparaissent du menu et de « Chercher dans le menu » ; l'adresse
    `front/pdu.php` s'ouvre toujours, avec le bouton « Ajouter ». Masquer toutes les
    entrées de *Gestion* : le secteur disparaît. Décocher : tout revient à la page suivante,
    sans reconnexion. Activer *Masquer toute la section* sur *Gestion* : ses cases se
    replient, la section disparaît du menu et de « Chercher dans le menu ». La désactiver :
    la section revient, avec les entrées masquées une par une.
14. **Portail self-service** : activer *Présentation moderne*, se connecter avec un profil
    Self-Service : menu à gauche, barre du haut, indicateurs et tableau. Tester onglets,
    filtres, tri, pagination, recherche de la barre du haut (depuis l'accueil et depuis un
    ticket), cloche, « Nouveau ticket » ; ouvrir un ticket (*Assistance* dépliée, *Mes tickets*
    surligné) ; réduire
    la fenêtre sous 992 px (menu natif, tableau défilant horizontalement). Cocher
    *Réservations* et *Foire aux questions* dans *Entrées masquées du menu* : elles
    disparaissent du menu à la page suivante, `front/helpdesk.faq.php` s'ouvre toujours.
    **Vos équipements** : en admin client, chaque nombre est celui de la liste qu'il ouvre ;
    décocher un type dans l'onglet *Types* de l'entité le retire de la carte, aussi pour un
    Self-Service.
    Désactiver l'option : retour à l'accueil de GLPI.
15. **Langues** : choisir *Français* et *English*, enregistrer : le menu utilisateur et
    *Mon compte > Préférences* (onglet chargé après la page) ne proposent plus que ces deux
    langues. Un utilisateur réglé sur une autre langue la voit encore dans sa liste. Vider la
    liste : toutes les langues reviennent.
16. **Intitulés** : masquer *Blacklists* (groupe *Général*) et tout le groupe *Caméra* :
    sur *Configuration > Intitulés*, *Blacklists* et le groupe *Caméra* disparaissent, y
    compris en tapant « Black » dans « Rechercher » ; ils disparaissent aussi de « Chercher
    dans le menu ». `front/blacklist.php` s'ouvre toujours. Décocher : tout revient.
17. **Désinstallation** : le dossier `files/_plugins/custombranding` disparaît et la requête
    `SELECT * FROM glpi_configs WHERE context = 'plugin:custombranding';` ne renvoie rien.
18. **Logos par entité** : avec une entité A et deux sous-entités A1 et A2, déposer un logo
    principal sur A (onglet *Logo*). En entité active A1 : logo de A dans le menu, replié
    compris ; l'onglet *Logo* de A1 indique « Hérité de A ». Déposer logo principal et logo
    réduit sur A2 : en entité active A2, ses logos ; en A1, toujours celui de A ; à la
    racine, le logo général. Sans session, `asset.php?slot=logo_main&entity=<A1>` répond 404 ;
    connecté sur A1, la même adresse avec l'identifiant d'une autre branche répond 404.
    Un profil sans droit de modifier les entités voit l'onglet sans champ d'envoi.
    Cocher « Supprimer l'image actuelle » sur A2 : A2 reprend le logo de A.
19. **Champs de la fiche utilisateur** (GLPI 11/12) : sans réglage enregistré, la carte coche
    les 9 champs d'origine et la fiche d'un utilisateur ne montre ni *Mobile* ni *Fuseau
    horaire*. Décocher *Mobile*, cocher *Titre*, enregistrer : *Mobile* revient, *Titre*
    disparaît (création, fiche, *Mon compte*). *Revenir aux réglages d'origine* puis
    enregistrer : retour à la sélection d'origine.
20. **Onglets de la fiche utilisateur** (GLPI 11/12) : sans réglage enregistré,
    *Réservations*, *Liens* et *Certificats* n'apparaissent ni dans la barre, ni dans la
    liste des petits écrans (fenêtre étroite), ni dans *Tous* ; l'adresse
    `front/user.form.php?id=<id>&forcetab=ManualLink$1` ouvre l'onglet principal. Décocher
    *Liens*, cocher *Consommables*, enregistrer : *Liens* revient, *Consommables* disparaît.
20 bis. **Fiche contrat** (GLPI 11/12) : sans réglage enregistré, un contrat ne montre ni
    *Statut*, ni *Lieu*, ni *Numéro comptable*, ni *Heures d'intervention*, ni les onglets *Coûts*, *Fournisseurs*,
    *Liens*, *Notes* et *Base de connaissances* ; l'adresse directe d'un de ces onglets
    renvoie un contenu vide. Décocher *Notes*, enregistrer : l'onglet revient.
20 ter. **Fiche ordinateur** (GLPI 11/12) : sans réglage enregistré, *Parc > Ordinateurs >
    Ajouter* montre *Type*, mais ni *Groupe*, ni *Technicien responsable*, ni *Groupe
    responsable*, ni *Réseau*, ni *UUID*, ni *Source de mise à jour*. Modifier le nom d'un
    ordinateur qui a un groupe et un UUID, enregistrer : ils sont conservés. Décocher *Groupe*,
    enregistrer : il revient. Sans réglage enregistré, un matériel réseau garde tous ses champs.
    Cocher *UUID*, *Sysdescr* et *Groupe* dans *Champs de la fiche matériel réseau*, enregistrer :
    ils disparaissent de *Parc > Matériels réseau > Ajouter*, et la fiche ordinateur ne change pas.
20 ter bis. **Ticket** (GLPI 11/12) : sans réglage enregistré, *Assistance > Créer un ticket* ne
    montre ni *Catégorie*, ni *ID externe*, ni *Éléments*, ni *Niveaux de services*, ni *Liaisons* ; ces trois
    rubriques sont là sur un ticket existant. Enregistrer un ticket qui a une catégorie : elle est
    conservée. Rendre *Catégorie* obligatoire dans le gabarit de ticket : elle réapparaît. Un
    problème et un changement gardent leur catégorie.
20 quater. **Types d'un contrat** : masquer *Baies* et *Composants* dans la carte *Menu*, puis
    choisir *Actions > Ajouter un élément* dans la liste des contrats : *Baie* et les composants ne
    sont plus proposés. Une baie déjà rattachée reste dans l'onglet *Éléments affectés*. Réafficher
    *Baies* : le type revient.
20 quater bis. **Équipements d'un contrat** (GLPI 12) : dans l'onglet *Éléments affectés*, *Ajouter des
    équipements* ne propose que ceux du client, sans ceux déjà dans la liste. En choisir de deux
    types, valider : ils sont en vert, et le nombre de l'onglet suit. Croix, *Non*, puis croix, *Oui* :
    un seul est retiré. Mettre *Nombre max d'éléments* à 2 : au-delà, le bouton est grisé et la raison
    affichée. Créer un contrat avec trois équipements sans choisir de formule : refusé, les trois sont
    toujours là ; choisir la formule, enregistrer : ils sont rattachés. Rattacher à ce contrat un
    équipement du premier : la fenêtre le signale. En admin client : la liste, sans bouton ni croix.
    Recommencer sur téléphone et dans l'onglet *Tous*.
20 quinquies. **Profils de l'équipe** (GLPI 12) : avec un profil « Ingénieur » qui a *Voir tous les
    tickets*, simuler un de ses utilisateurs : ni *Administration* ni *Configuration* dans le menu ;
    la liste des tickets montre les siens, pas ceux d'un collègue ni un nouveau ticket assigné à
    personne, dont l'adresse directe est refusée. La cloche et l'onglet *Tickets* d'un contrat
    suivent. *Gestion > Contrats* ne montre que les contrats dont il est responsable, sans bouton
    d'ajout ; l'adresse directe d'un autre contrat est refusée, et l'onglet *Contrats* d'un matériel ne
    nomme que les siens. En Super-Admin, tout est visible.
21. **Espace client** (GLPI 12) : avec un contrat GOLD en cours sur l'entité d'un client,
    en simulant un utilisateur de cette entité : « Assistance 24x7 » à gauche de la cloche ;
    en simulant son admin (interface standard) : à gauche du menu utilisateur ; compte
    Aptitude : pas de badge. Ouvrir un ticket du client : la frise d'étapes est en haut.
    Toujours en admin client : *Administration > Utilisateurs* ne liste que les utilisateurs
    de son entité ; la liste *Profil* (création, onglet *Habilitations*) ne propose que User
    et Admin ; la liste *Fonction* est vide puis ne montre que celles ajoutées avec **+** ;
    *Gestion > Contrats* ne montre que les contrats de son entité, sans bouton
    d'ajout ; la fiche d'un contrat est grisée, sans bouton, et son onglet *Contenu de
    l'offre* aussi ; l'onglet *Contrats* d'un de ses ordinateurs n'a pas de formulaire
    d'ajout. En français, la fiche utilisateur affiche « Fonction », et le numéro d'un contrat
    « Référence de contrat ».
    Dans un formulaire de ticket, la liste *Équipement* donne directement les équipements, sans
    « Entité racine > Client » au-dessus ; un compte Aptitude garde ce titre.
    **Même formulaire de ticket** : en admin client puis en utilisateur, « Nouveau ticket » ouvre
    la même page ; en admin client, le « + » de la liste des tickets et l'onglet *Tickets* d'un
    ordinateur y mènent aussi. Recommencer avec le catalogue désactivé pour l'entité, puis avec
    une tuile de formulaire ajoutée au profil User.
    **Importer un parc** : *Parc > Importer un parc*, télécharger le modèle, y mettre un poste, un
    serveur sans type, deux lignes de même numéro de série et une ligne sans nom, puis l'importer
    chez un client qui a un contrat : l'aperçu annonce deux créations et deux erreurs, les deux
    équipements sont rattachés au contrat, et un second import du même fichier ne crée rien. Un
    admin client n'a pas l'entrée de menu, et l'adresse de la page répond 403.
    **Types par client** : sans réglage, un admin client n'a pas *Ordinateurs* dans *Parc*, et
    `front/computer.php` répond 403. Sur l'onglet *Types* de son entité, cocher *Ordinateurs* et
    décocher *Imprimantes* : l'inverse à sa page suivante, sans se reconnecter ; un autre client ne
    change pas. L'admin client peut toujours créer un utilisateur de profil Admin.
    **Hardware et Software** : *Parc* n'a plus que ces deux entrées (et *Importer un parc*). Dans
    *Hardware*, chaque filtre donne autant de lignes que son nombre, un switch a le type *Switch* dans la
    colonne *Type d'élément*, même après un tri, et la liste ne contient ni licence
    ni applicatif, même après un tri ou un export. Dans *Software*, créer deux applications de statuts
    différents : deux filtres, et l'entrée reste surlignée sur la fiche. Avec *Ordinateurs* masqué
    dans l'onglet *Types* d'un client, son admin n'en voit aucun dans *Hardware*. Contrôler les lignes, pas
    seulement le nombre : uniquement des matériels de ses entités, hors corbeille et gabarits, à l'écran
    comme dans un export.
    **Types ajoutés** : ajouter « Borne Wi-Fi » depuis la fiche d'un client : l'admin de ce client a
    l'entrée dans *Parc*, celui d'un autre client non. Avec un matériel de ce type, le bouton
    *Supprimer* n'est plus proposé ; sans matériel, la suppression retire l'entrée du menu.

## Limites connues

- GLPI < 10.0.18 : non pris en charge (pas de hook pour la page de connexion).
- Logos par entité : la page de connexion garde le logo général (l'entité n'est connue
  qu'après la connexion) ; favicon, couleurs et logo de la page de connexion restent
  communs à toutes les entités.
- Nom de l'application : GLPI 11/12 uniquement. Il ne change pas le logo ni les mentions
  « GLPI » des textes de GLPI eux-mêmes (pages d'aide, à propos…).
- Espace client, contrats : « Ajouter / Retirer un document » reste dans les actions groupées
  de la liste des contrats, et un contrat reste proposé dans l'onglet *Éléments* d'un
  document ; GLPI n'offre pas de point d'accroche pour les retirer, l'enregistrement est refusé.
- Équipements d'un contrat : la fenêtre affiche 200 lignes au plus, la recherche porte sur tous. Un
  équipement se retire un par un dans l'onglet. Pour un contrat créé d'après un gabarit et refusé par
  GLPI, le choix des équipements est à refaire.
- Types par client : un tableau de bord de GLPI (*Parc > Tableau de bord*) compte tous les types ; il
  n'apparaît que si le profil a le droit de lire les tableaux de bord.
- Hardware et Software : une fiche garde le nom de GLPI (« Ordinateur », « Applicatif »), dans son titre
  et dans l'onglet du navigateur. « Chercher dans le menu » (raccourci clavier) garde les entrées de
  GLPI. Baies, châssis et PDU ne sont pas dans la liste *Global* de GLPI : ils gardent leur entrée.
  Un export de *Tous* garde « Matériel réseau » dans la colonne *Type d'élément* : le type précis y est
  écrit par script, à l'écran seulement.
- Types ajoutés : l'import d'un parc et les tableaux de bord du plugin advanceddashboard ne
  connaissent que les types d'origine. Le formulaire de ticket (plugin `perimetre`) les propose.
  GLPI écrit le nom technique de tous les types dans le code de ses pages : ne pas y mettre le nom
  d'un client.
- Profils de l'équipe : une page masquée du menu reste accessible par son adresse si le profil en a
  le droit. « Ses tickets seulement » limite les tickets, pas les contrats ni les équipements.
- Import d'un parc : crée, ne met jamais à jour un équipement existant. Pas d'adresse IP, de garantie
  ni de logiciel installé. Tout se fait en une requête : environ 30 s pour 1000 équipements.
- En-tête : la recherche unique repose sur `:has()` ; un navigateur plus ancien garde les deux.
- GLPI 13 et au-delà : refusé par la borne `12.0.99` tant que la compatibilité n'a pas été vérifiée.
- GLPI 10 : les couleurs compilées par Bootstrap 5.1 sont surchargées pour les composants
  principaux ; quelques éléments secondaires peuvent garder la couleur de la palette.
- Les couleurs activées s'appliquent à toutes les palettes, y compris les palettes sombres.
- Page de connexion en deux colonnes : elle repose sur le sélecteur CSS `:has()`
  (navigateurs depuis fin 2023) ; un navigateur plus ancien affiche la présentation de GLPI.
  Ses couleurs (fond crème, orange) sont fixes et ne suivent pas la palette.
- Menu : sur une page masquée ouverte par son adresse, le fil d'Ariane s'arrête au secteur
  (le modèle de GLPI n'affiche ce niveau que pour une entrée qui a un lien dans le menu).
- Portail self-service moderne : GLPI 11/12 uniquement ; il repose aussi sur `:has()`
  (un navigateur plus ancien garde l'accueil de GLPI, avec le menu en colonne). Les tuiles
  vers une page externe n'apparaissent pas dans le menu. Les couleurs des statuts et
  priorités sont fixes.
- Le favicon est remplacé par un petit script : sans JavaScript, le navigateur peut
  conserver l'icône native de GLPI.
- Intitulés masqués : filtre d'affichage par script sur la page *Intitulés* ; sans
  JavaScript, toute la liste reste affichée.
- Fiches utilisateur, contrat (champs et onglets), ordinateur et matériel réseau (champs) : GLPI 11/12 uniquement (cartes grisées en GLPI 10).
  Les champs masqués et les titres d'onglets reposent sur `:has()` ; un navigateur plus
  ancien les affiche, mais le contenu d'un onglet retiré n'est jamais envoyé.
- Champs masqués : ils restent dans la page et sont renvoyés tels quels (enregistrer une
  fiche ne vide pas un mobile déjà saisi). Quelqu'un qui modifie la page dans son
  navigateur peut encore les envoyer ; ces champs n'ouvrent aucun droit.
- Fuseau horaire masqué : quand les fuseaux ne sont pas activés en base, GLPI affiche à sa
  place, aux administrateurs de la configuration, un message sans nom de champ, qui reste
  affiché.
- Si une mise à jour de GLPI renomme un champ ou un onglet, ou change le bloc d'un champ
  (`.form-field`), il réapparaît : à revérifier après chaque mise à jour.
- Espace client : GLPI 12 uniquement. Les profils User et Admin sont reconnus à leur nom :
  renommer l'un d'eux le retire des profils attribuables. Retirer un droit à l'admin ne le retire
  pas des profils déjà créés pour son entité : à corriger dans ces profils. Les listes
  déroulantes de contrats ne sont pas filtrées. Un
  utilisateur partagé avec un autre client reste visible par l'admin client, sans être
  modifiable. Le badge de la formule suit les contrats à la page suivante, pour l'entité
  active seulement. « Fonction » n'existe qu'en français ; la colonne de recherche « Titre »
  de la liste des utilisateurs garde son nom.
- Langues proposées : filtre d'affichage par script. Sans JavaScript, ou par l'API, les
  autres langues restent possibles ; une langue déjà choisie n'est pas changée.

## Traductions

Les chaînes sources sont en anglais (convention GLPI) ; `locales/fr_FR.po` fournit le
français. Après modification d'un `.po`, recompiler le `.mo` :

```bash
msgfmt locales/fr_FR.po -o locales/fr_FR.mo
```

## Licence

GPLv3+

Les polices de `public/fonts/` sont distribuées sous licence SIL Open Font License 1.1
(fichier `OFL.txt` de chaque dossier). Inter, Poppins, Roboto, Open Sans, DM Sans, Plus
Jakarta Sans, Manrope et Work Sans viennent des paquets npm `@fontsource`. Elles s'activent
dans la carte **Police** du formulaire de configuration.
