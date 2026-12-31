<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Personnalisation de l'identité visuelle de GLPI (logos, favicon, page de
 * connexion, couleurs) sans modifier le cœur de l'application.
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU General Public License publiée par la
 * Free Software Foundation, version 3 de la licence ou (à votre choix) toute
 * version ultérieure.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/** Version du plugin (à incrémenter à chaque publication : sert aussi au cache navigateur). */
define('PLUGIN_CUSTOMBRANDING_VERSION', '1.8.1');

/**
 * Version minimale de GLPI.
 * 10.0.18 est la première version qui expose les hooks « *_anonymous_page »
 * indispensables pour habiller la page de connexion.
 */
define('PLUGIN_CUSTOMBRANDING_MIN_GLPI', '10.0.18');

/**
 * Version maximale de GLPI (borne exclue) : toutes les versions 11.0.x et 12.0.x
 * sont acceptées. À relever après vérification sur chaque nouvelle version majeure.
 */
define('PLUGIN_CUSTOMBRANDING_MAX_GLPI', '12.0.99');

/**
 * Initialisation du plugin : déclaration des hooks.
 *
 * Appelée par GLPI à chaque requête (web, CLI, cron) pour chaque plugin chargé.
 * Toute exception levée ici entraîne la désactivation automatique du plugin
 * par GLPI : la lecture de la configuration est donc protégée.
 *
 * @return void
 */
function plugin_init_custombranding()
{
    /**
     * @var array $PLUGIN_HOOKS
     * @var array $CFG_GLPI
     */
    global $PLUGIN_HOOKS, $CFG_GLPI;

    // GLPI 10 : le plugin accepte la vérification CSRF automatique des formulaires
    // (jeton « _glpi_csrf_token » ajouté par Html::closeForm()).
    // GLPI 11 et 12 ignorent ce hook : la protection CSRF y est systématique
    // (jeton en 11, en-têtes Sec-Fetch-Site / Origin en 12).
    $PLUGIN_HOOKS['csrf_compliant']['custombranding'] = true;

    if (!Plugin::isPluginActive('custombranding')) {
        return;
    }

    // GLPI 11 et 12 : les scripts « front/ » des plugins exigent par défaut une session
    // authentifiée. Les images, la feuille de style et le script de la page de connexion
    // doivent aussi être servis au visiteur anonyme. Le formulaire de configuration
    // est réservé aux administrateurs (contrôle doublé dans le script lui-même).
    // GLPI 10 (>= 10.0.10) laisse ces scripts accessibles par défaut : rien à déclarer.
    if (method_exists('Glpi\Http\Firewall', 'addPluginStrategyForLegacyScripts')) {
        \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
            'custombranding',
            '#^/front/(asset|branding\.css|login\.js)\.php$#',
            \Glpi\Http\Firewall::STRATEGY_NO_CHECK
        );
        \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
            'custombranding',
            '#^/front/config\.form\.php$#',
            \Glpi\Http\Firewall::STRATEGY_ADMIN_ACCESS
        );
    }

    // Nom affiché à la place de « GLPI » (GLPI 11 et 12) : titre des onglets (« Accueil - Aptitude »),
    // pied des notifications et libellé de la double authentification lisent $CFG_GLPI['app_name'].
    // La configuration de GLPI est chargée avant l'initialisation des plugins : la valeur tient
    // pour toute la requête. GLPI 10 écrit « GLPI » en dur dans le titre : rien à faire.
    try {
        $app_name = PluginCustombrandingToolbox::isGlpi11OrLater() ? PluginCustombrandingConfig::getAppName() : '';
    } catch (\Throwable $e) {
        $app_name = '';
    }
    if ($app_name !== '') {
        $CFG_GLPI['app_name'] = $app_name;
    }

    // Feuille de style dynamique : pages authentifiées ET pages anonymes (connexion, mot de passe oublié…).
    // Elle ne référence que les images réellement présentes sur le disque.
    $PLUGIN_HOOKS['add_css']['custombranding']                = ['front/branding.css.php'];
    $PLUGIN_HOOKS['add_css_anonymous_page']['custombranding'] = ['front/branding.css.php'];

    // GLPI 11 et 12 servent le dossier « public/ » du plugin à la racine de son URL ;
    // GLPI 10 attend un chemin relatif à la racine du plugin.
    $is_glpi11 = PluginCustombrandingToolbox::isGlpi11OrLater();
    $js_dir    = $is_glpi11 ? 'js/' : 'public/js/';
    // GLPI 11/12 suffixent l'adresse des scripts de la seule version du plugin et les font
    // garder un mois par le navigateur : un script modifié sans changement de version
    // resterait l'ancien. La date du fichier, ajoutée à l'adresse, change à chaque
    // déploiement et force le rechargement. Pas sous GLPI 10 : il vérifie que le fichier
    // existe sous ce nom exact (paramètre compris) et refuserait le script.
    $js = static function (string $file) use ($js_dir, $is_glpi11): string {
        $path  = __DIR__ . '/public/js/' . $file;
        $mtime = $is_glpi11 && is_file($path) ? filemtime($path) : false;
        return $js_dir . $file . ($mtime !== false ? '?h=' . $mtime : '');
    };

    // Sélecteur d'entités : chaque entité habilitée est nommée sans ses entités
    // parentes. Pages authentifiées seulement.
    // Formulaires du catalogue de services : première lettre d'une réponse texte (Titre, Description…) en majuscule.
    $PLUGIN_HOOKS['add_javascript']['custombranding'] = [$js('entitypath.js'), $js('autocapitalize.js')];

    // Favicon : balise <link rel="icon"> + petit script qui retire l'icône native de GLPI
    // (GLPI insère les balises des plugins AVANT son propre favicon).
    // Rien n'est ajouté tant qu'aucun favicon n'a été déposé.
    try {
        $favicon_tags = PluginCustombrandingConfig::getFaviconHeaderTags();
    } catch (\Throwable $e) {
        // Ne jamais bloquer l'affichage de GLPI à cause du branding.
        $favicon_tags = [];
    }
    $anonymous_js = [];
    if (count($favicon_tags) > 0) {
        $PLUGIN_HOOKS['add_header_tag']['custombranding']                = $favicon_tags;
        $PLUGIN_HOOKS['add_header_tag_anonymous_page']['custombranding'] = $favicon_tags;

        $PLUGIN_HOOKS['add_javascript']['custombranding'][] = $js('branding.js');
        $anonymous_js[]                                     = $js('branding.js');
    }

    // Page de connexion en deux colonnes : script servi par PHP (textes traduits),
    // identique en GLPI 10, 11 et 12. Sa feuille de style passe par branding.css.php.
    try {
        $login_split = PluginCustombrandingLogin::isEnabled();
    } catch (\Throwable $e) {
        $login_split = false;
    }
    if ($login_split) {
        $anonymous_js[] = 'front/login.js.php';
    }

    // Langues proposées : script servi par PHP (codes des langues retenues) qui retire les
    // autres des listes de langues. Pages authentifiées seulement : la page de connexion de
    // GLPI n'affiche pas de liste de langues. Rien n'est ajouté tant qu'aucune langue n'est choisie.
    try {
        $languages = PluginCustombrandingLanguage::isEnabled();
    } catch (\Throwable $e) {
        $languages = false;
    }
    if ($languages) {
        $PLUGIN_HOOKS['add_javascript']['custombranding'][] = 'front/languages.js.php';
    }

    // Intitulés masqués : script servi par PHP (adresses des intitulés masqués) qui les retire
    // de la page « Configuration > Intitulés ». Seulement sur cette page, et seulement si des
    // intitulés sont masqués. « Chercher dans le menu » est filtré par le hook « redefine_menus ».
    try {
        $dropdowns = PluginCustombrandingDropdowns::isListPage() && PluginCustombrandingDropdowns::isEnabled();
    } catch (\Throwable $e) {
        $dropdowns = false;
    }
    if ($dropdowns) {
        $PLUGIN_HOOKS['add_javascript']['custombranding'][] = 'front/dropdowns.js.php';
    }

    // Onglets de l'accueil masqués : script servi par PHP (clés des onglets masqués) qui les
    // retire de la page d'accueil. Seulement sur cette page, et seulement si des onglets sont
    // masqués. La feuille de style les cache dès le premier affichage.
    try {
        $home_tabs = PluginCustombrandingHometabs::isHomePage() && PluginCustombrandingHometabs::isEnabled();
    } catch (\Throwable $e) {
        $home_tabs = false;
    }
    if ($home_tabs) {
        $PLUGIN_HOOKS['add_javascript']['custombranding'][] = 'front/hometabs.js.php';
    }

    // Fiches utilisateur, contrat, matériel et application, onglets retirés : contenu jeté côté serveur (toujours
    // déclaré : le hook vérifie l'option), et script servi par PHP qui les cache dans la liste
    // des petits écrans, sur la seule page de la fiche. Leurs titres et les champs masqués
    // passent par branding.css.php.
    $PLUGIN_HOOKS['pre_show_tab']['custombranding']  = 'plugin_custombranding_pre_show_tab';
    $PLUGIN_HOOKS['post_show_tab']['custombranding'] = 'plugin_custombranding_post_show_tab';
    foreach (
        [
            PluginCustombrandingUsertabs::class     => 'front/usertabs.js.php',
            PluginCustombrandingContracttabs::class => 'front/contracttabs.js.php',
            PluginCustombrandingAssettabs::class    => 'front/assettabs.js.php',
            PluginCustombrandingSoftwaretabs::class => 'front/softwaretabs.js.php',
        ] as $tabs_class => $tabs_script
    ) {
        try {
            $form_tabs = $tabs_class::isFormPage() && $tabs_class::isEnabled();
        } catch (\Throwable $e) {
            $form_tabs = false;
        }
        if ($form_tabs) {
            $PLUGIN_HOOKS['add_javascript']['custombranding'][] = $tabs_script;
        }
    }

    // Espace client (GLPI 12) : règles et écrans propres aux comptes clients, ceux dont le profil
    // n'a aucune habilitation sur l'entité racine (voir PluginCustombrandingClientaccount).
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        plugin_custombranding_init_client_space($PLUGIN_HOOKS, $js);
    }

    if (count($anonymous_js) > 0) {
        $PLUGIN_HOOKS['add_javascript_anonymous_page']['custombranding'] = $anonymous_js;
    }

    // Portail self-service moderne (GLPI 11 et 12) : script servi par PHP (textes traduits,
    // liens « Nouveau ticket », tickets en attente) ; il ne fait rien hors de l'interface
    // simplifiée. Sa feuille de style passe par branding.css.php ; le tableau de bord de
    // l'accueil par le hook « display_central » (toujours déclaré : il vérifie l'option).
    try {
        $portal = PluginCustombrandingPortal::isEnabled();
    } catch (\Throwable $e) {
        $portal = false;
    }
    if ($portal) {
        $PLUGIN_HOOKS['add_javascript']['custombranding'][] = 'front/portal.js.php';
    }
    $PLUGIN_HOOKS['display_central']['custombranding'] = 'plugin_custombranding_display_central';

    // En-tête et menu utilisateur : même règle pour le nom de l'entité active,
    // recalculé par GLPI à la connexion et à chaque changement d'entité.
    $PLUGIN_HOOKS['change_entity']['custombranding'] = 'plugin_custombranding_change_entity';

    // Entrées du menu masquées dans la configuration, appliquées juste avant chaque affichage
    // du menu. Toujours déclaré : il rétablit aussi les entrées qu'on réaffiche.
    $PLUGIN_HOOKS['redefine_menus']['custombranding'] = 'plugin_custombranding_redefine_menus';

    // Logos par entité : onglet « Logo » sur la fiche des entités ; les logos d'une entité
    // supprimée définitivement sont effacés avec elle.
    Plugin::registerClass('PluginCustombrandingEntitylogo', ['addtabon' => ['Entity']]);
    // Types de matériel visibles par client : onglet « Types », sous « Logo ».
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        Plugin::registerClass('PluginCustombrandingClienttypes', ['addtabon' => ['Entity']]);
    }
    $PLUGIN_HOOKS['item_purge']['custombranding']['Entity'] = 'plugin_custombranding_item_purge_entity';

    // Clé à molette dans « Configuration > Plugins » : uniquement pour les administrateurs.
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['config_page']['custombranding'] = 'front/config.form.php';
    }
}

/**
 * Espace client (GLPI 12) : hooks des comptes clients.
 *
 *  - frise d'étapes en haut d'un ticket (reçu, pris en charge, résolu, clos) ;
 *  - l'admin client ne gère que les utilisateurs de ses entités, et n'attribue que les
 *    profils User et Admin, ou ceux qu'il crée pour son entité ;
 *  - les fonctions (« Titre » d'un utilisateur) qu'il crée sont à son entité, il ne voit que
 *    celles-là (PluginCustombrandingEntitytitles) ;
 *  - un compte client ne voit que les utilisateurs et les contrats de ses entités ;
 *  - l'admin client n'a ni « Configuration » ni « Entités » (menu et adresses), et retrouve
 *    l'accueil, le formulaire de ticket et la cloche du portail (PluginCustombrandingClientpages) ;
 *  - sa formule (« Assistance 24x7 » ou « 8x5 », plugin formule) dans l'en-tête.
 *
 * Et, pour tous les profils : cloche et recherche unique de l'en-tête, titres de la liste des
 * tickets, ordre des onglets et équipements d'un contrat (PluginCustombrandingContractitems),
 * profils de l'équipe limités à leurs tickets et à leurs contrats, un client à la fois
 * (PluginCustombrandingClientspace), import d'un parc depuis un fichier Excel
 * (PluginCustombrandingAssetimport).
 *
 * Le « Titre » d'un utilisateur renommé « Fonction » est une traduction locale écrite à
 * l'installation (PluginCustombrandingUserlabels). Les onglets Habilitations passent par le
 * hook « pre_show_tab » déjà déclaré (plugin_custombranding_pre_show_tab).
 *
 * @param array    $hooks $PLUGIN_HOOKS
 * @param callable $js    adresse d'un script de public/js
 *
 * @return void
 */
function plugin_custombranding_init_client_space(array &$hooks, callable $js)
{
    // Frise d'étapes, au-dessus du ticket (onglet principal).
    $hooks['pre_show_item']['custombranding']  = 'plugin_custombranding_pre_show_item';
    $hooks['post_show_item']['custombranding'] = 'plugin_custombranding_post_show_item';

    // Création d'un utilisateur par un admin client : profils User et Admin seulement.
    $hooks['pre_item_form']['custombranding'] = ['PluginCustombrandingProfilechoice', 'preItemForm'];

    // Admin client : les utilisateurs de ses entités, et seulement eux, avec les profils
    // User et Admin ; les contrats de ses entités, en lecture seule, sans y rattacher ni en
    // détacher un matériel ou un document (PluginCustombrandingContractlinks).
    // Pour tous les types : pas d'historique par l'API ; réglages communs à tous les clients
    // (règles, intitulés…) en lecture seule.
    $hooks['item_can']['custombranding'] = new PluginCustombrandingClientitemhooks(static function ($item): void {
        PluginCustombrandingContractprivacy::closeApiHistory($item);
        PluginCustombrandingClientpages::itemCan($item);
    }, [
        'User'          => ['PluginCustombrandingUserscope', 'itemCan'],
        'UserEmail'     => ['PluginCustombrandingUserscope', 'itemCanEmail'],
        'Profile'       => ['PluginCustombrandingEntityprofiles', 'itemCan'],
        'UserTitle'     => ['PluginCustombrandingEntitytitles', 'itemCan'],
        // Compte client : contrats de ses entités ; profil de l'équipe limité à ses contrats.
        'Contract'      => static function ($contract): void {
            PluginCustombrandingContractscope::itemCan($contract);
            PluginCustombrandingTeamcontracts::itemCan($contract);
        },
        'Contract_Item' => ['PluginCustombrandingContractlinks', 'itemCan'],
        'Document_Item' => ['PluginCustombrandingContractlinks', 'itemCan'],
        // Coûts et fournisseurs d'un contrat : réservés à notre équipe.
        'ContractCost'      => ['PluginCustombrandingContractprivacy', 'itemCan'],
        'Contract_Supplier' => ['PluginCustombrandingContractprivacy', 'itemCan'],
    ]);
    $hooks['redefine_api_schemas']['custombranding'] = 'plugin_custombranding_redefine_api_schemas';
    $hooks['pre_item_add']['custombranding'] = new PluginCustombrandingClientitemhooks(static function ($item): void {
        PluginCustombrandingClientpages::preAdd($item);
        PluginCustombrandingEntityprivacy::preAdd($item);
    }, [
        'User'          => ['PluginCustombrandingUserscope', 'preAddUser'],
        'UserEmail'     => ['PluginCustombrandingUserscope', 'checkEmail'],
        'Profile_User'  => ['PluginCustombrandingUserscope', 'preAddAuthorization'],
        'Profile'       => ['PluginCustombrandingEntityprofiles', 'preAdd'],
        'UserTitle'     => ['PluginCustombrandingEntitytitles', 'checkName'],
        'Contact'       => ['PluginCustombrandingEntitytitles', 'checkAssigned'],
        'Contract'      => static function ($contract): void {
            PluginCustombrandingContractscope::preAddContract($contract);
            PluginCustombrandingTeamcontracts::preAdd($contract);
        },
        'Contract_Item' => ['PluginCustombrandingContractlinks', 'preAddLink'],
        'Document_Item' => ['PluginCustombrandingContractlinks', 'preAddLink'],
        'ContractCost'      => ['PluginCustombrandingContractprivacy', 'preAdd'],
        'Contract_Supplier' => ['PluginCustombrandingContractprivacy', 'preAdd'],
        // Courriel d'un ticket à un client : référence dans l'objet, à la place de l'identifiant.
        'QueuedNotification' => ['PluginCustombrandingIdprivacy', 'cleanSubject'],
    ]);

    // Compte client : contrats en lecture seule (fixés par l'ESN), quels que soient les droits
    // de son profil. Sur les pages de contrat, droits de la session ramenés à la lecture (rétablis
    // ailleurs) ; création, modification et suppression refusées partout par les hooks ci-dessus.
    PluginCustombrandingContractscope::restrictSessionRights();
    $hooks['change_profile']['custombranding'] = 'plugin_custombranding_change_profile';
    $hooks['pre_item_update']['custombranding'] = new PluginCustombrandingClientitemhooks(['PluginCustombrandingEntityprivacy', 'preUpdate'], [
        'Profile_User' => ['PluginCustombrandingUserscope', 'preUpdateAuthorization'],
        'User'         => ['PluginCustombrandingUserscope', 'preUpdateUser'],
        'UserEmail'    => ['PluginCustombrandingUserscope', 'checkEmail'],
        'Profile'      => ['PluginCustombrandingEntityprofiles', 'preUpdate'],
        'UserTitle'    => ['PluginCustombrandingEntitytitles', 'checkName'],
        'Contact'      => ['PluginCustombrandingEntitytitles', 'checkAssigned'],
    ]);

    // Profils créés par l'admin d'une entité : rattachés à cette entité. Droit « Profils » rendu
    // si une requête de l'écran s'est arrêtée avant de le faire.
    PluginCustombrandingEntityprofiles::restore();
    $hooks['item_add']['custombranding']['Profile']       = ['PluginCustombrandingEntityprofiles', 'onAdd'];
    $hooks['pre_item_purge']['custombranding']['Profile'] = ['PluginCustombrandingEntityprofiles', 'prePurge'];
    $hooks['item_purge']['custombranding']['Profile']     = ['PluginCustombrandingEntityprofiles', 'onPurge'];

    // Équipements d'un contrat : choisis dès sa création, sans nombre maximum d'origine.
    // Nouvelle application (Software) : associable à un ticket d'origine.
    $hooks['item_empty']['custombranding']     = [
        'Contract'  => ['PluginCustombrandingContractitems', 'onEmpty'],
        'Appliance' => ['PluginCustombrandingAssetmenu', 'onEmptySoftware'],
    ];
    $hooks['post_item_form']['custombranding'] = ['PluginCustombrandingContractitems', 'showInForm'];
    $hooks['item_add']['custombranding']['Contract'] = ['PluginCustombrandingContractitems', 'onAddContract'];

    // Fonctions créées par l'admin d'une entité : rattachées à cette entité.
    $hooks['item_add']['custombranding']['UserTitle']   = ['PluginCustombrandingEntitytitles', 'onAdd'];
    $hooks['item_purge']['custombranding']['UserTitle'] = ['PluginCustombrandingEntitytitles', 'onPurge'];

    // Compte client : il ne voit que les utilisateurs et les contrats de ses entités
    // (fiches : item_can ci-dessus).
    $hooks['add_default_where']['custombranding'] = 'plugin_custombranding_add_default_where';
    $hooks['filter_actors']['custombranding']     = ['PluginCustombrandingUservisibility', 'filterActors'];

    // GLPI garde l'adresse des fichiers d'un plugin un mois : la date du fichier force le rechargement.
    $css = static function (string $file): string {
        $mtime = @filemtime(__DIR__ . '/public/css/' . $file);
        return 'css/' . $file . ($mtime !== false ? '?h=' . $mtime : '');
    };

    // Marque blanche : un compte client d'une seule entité ne voit nulle part les entités.
    PluginCustombrandingEntityprivacy::applyToSession();
    $hooks['pre_item_list']['custombranding']  = 'plugin_custombranding_pre_item_list';
    $hooks['post_init']['custombranding']      = 'plugin_custombranding_post_init';
    $hooks['item_get_datas']['custombranding'] = PluginCustombrandingEntityprivacy::notificationHooks();
    if (PluginCustombrandingEntityprivacy::isActive()) {
        $hooks['add_css']['custombranding'][] = $css('entityprivacy.css');
    }

    // Marque blanche : un compte client ne voit pas les identifiants internes ; ses tickets ont
    // une référence propre à son entité (PluginCustombrandingTicketref).
    $hooks['item_add']['custombranding']['Ticket']    = ['PluginCustombrandingTicketref', 'onAdd'];
    $hooks['item_update']['custombranding']['Ticket'] = ['PluginCustombrandingTicketref', 'onUpdate'];
    $hooks['item_purge']['custombranding']['Ticket']  = ['PluginCustombrandingTicketref', 'onPurge'];
    PluginCustombrandingIdprivacy::applyToSession();
    if (PluginCustombrandingIdprivacy::isActive()) {
        $hooks['add_css']['custombranding'][] = $css('idprivacy.css');
    }

    // Admin client : présentation du portail dans l'interface standard.
    PluginCustombrandingPortal::applyLayoutToSession();

    // Profils de l'équipe limités à leurs tickets (carte « Profils de l'équipe » de la configuration).
    PluginCustombrandingTeamprofiles::applyToSession();

    // Admin client : sans les types de matériel masqués pour son entité (onglet « Types »).
    PluginCustombrandingClienttypes::applyToSession();

    // En-tête, pour tous les profils : sans « Chercher dans le menu », une seule recherche par page,
    // et la cloche (le portail a la sienne).
    $hooks['add_css']['custombranding'][] = $css('header.css');
    try {
        $bell_tags = PluginCustombrandingBell::headerTags();
    } catch (\Throwable $e) {
        $bell_tags = []; // jamais de page cassée pour une cloche
    }
    if (count($bell_tags) > 0) {
        $hooks['add_header_tag']['custombranding']   = array_merge($hooks['add_header_tag']['custombranding'] ?? [], $bell_tags);
        $hooks['add_javascript']['custombranding'][] = $js('bell.js');
    }

    // Profils de l'équipe, un client à la fois : couleur et nom du client choisi sur chaque page.
    $path = PluginCustombrandingToolbox::getRequestPath();
    if (PluginCustombrandingClientspace::isActive()) {
        try {
            $client_tags = PluginCustombrandingClientspace::headerTags();
        } catch (\Throwable $e) {
            $client_tags = []; // le client reste choisi, et l'entité active limitée à lui
        }
        $hooks['add_css']['custombranding'][] = $css('clientspace.css');
        if (count($client_tags) > 0) {
            $hooks['add_header_tag']['custombranding']   = array_merge($hooks['add_header_tag']['custombranding'] ?? [], $client_tags);
            $hooks['add_javascript']['custombranding'][] = $js('clientspace.js');
        }
        $hooks['add_css']['custombranding'][] = $css('clientchoice.css'); // aussi pour les pages de blocage
        if ($path === PluginCustombrandingClientspace::getChoiceUrl()) {
            $hooks['add_javascript']['custombranding'][] = $js('clientchoice.js');
        }
    }

    // « Importer un parc », dans le menu Parc : équipements d'un client créés depuis un fichier Excel.
    $hooks['menu_toadd']['custombranding'] = ['assets' => 'PluginCustombrandingAssetimport'];
    if (preg_match('#/plugins/custombranding/front/assetimport\.php$#', $path) === 1) {
        $hooks['add_css']['custombranding'][]        = $css('assetimport.css');
        $hooks['add_javascript']['custombranding'][] = $js('assetimport.js');
    }

    // Listes du menu Parc : pastilles des statuts (Software), type précis du matériel réseau (Hardware).
    if (preg_match('#/front/(appliance|allassets)\.php$#', $path) === 1) {
        $hooks['add_javascript']['custombranding'][] = $js('assetmenu.js');
    }

    // Style de la frise, sur la seule page d'un ticket.
    if (preg_match('#/front/ticket\.form\.php$#', $path) === 1) {
        $hooks['add_css']['custombranding'][] = $css('progress.css');
    }

    // Fiche contrat : ordre des onglets, équipements.
    if (preg_match('#/front/contract\.form\.php$#', $path) === 1) {
        $hooks['add_javascript']['custombranding'][] = $js('contracttabsorder.js');
        $hooks['add_javascript']['custombranding'][] = $js('contractitems.js');
        $hooks['add_css']['custombranding'][]        = $css('contractitems.css');
    }

    // Compte client : champs de la fiche contrat grisés (contrat en lecture seule, voir plus haut).
    if (preg_match('#/front/contract\.form\.php$#', $path) === 1 && PluginCustombrandingClientaccount::isClient()) {
        $hooks['add_javascript']['custombranding'][] = $js('contractreadonly.js');
        $hooks['add_css']['custombranding'][]        = $css('contractprivacy.css');
    }

    // Admin d'une entité : fiche d'un profil sans les onglets ni les droits qui ne le concernent pas.
    if (preg_match('#/front/profile\.form\.php$#', $path) === 1 && PluginCustombrandingClientaccount::isClient()) {
        $hooks['add_javascript']['custombranding'][] = $js('entityprofiles.js');
        $hooks['add_css']['custombranding'][]        = $css('entityprofiles.css');
    }

    // Compte client : sa formule dans l'en-tête, à gauche de la cloche (ou du menu utilisateur).
    try {
        $formula_tags = PluginCustombrandingFormulabadge::headerTags();
    } catch (\Throwable $e) {
        $formula_tags = []; // jamais de page cassée pour un badge
    }
    if (count($formula_tags) > 0) {
        $hooks['add_header_tag']['custombranding'] = array_merge($hooks['add_header_tag']['custombranding'] ?? [], $formula_tags);
        $hooks['add_css']['custombranding'][]        = $css('formula.css');
        $hooks['add_javascript']['custombranding'][] = $js('formula.js');
    }
}

/**
 * Métadonnées du plugin, affichées dans « Configuration > Plugins ».
 * Les bornes de version GLPI/PHP sont contrôlées automatiquement par GLPI.
 *
 * @return array
 */
function plugin_version_custombranding()
{
    return [
        'name'         => 'Custom Branding',
        'version'      => PLUGIN_CUSTOMBRANDING_VERSION,
        'author'       => 'Aptitude Services',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_CUSTOMBRANDING_MIN_GLPI,
                'max' => PLUGIN_CUSTOMBRANDING_MAX_GLPI,
            ],
            'php'  => [
                // GLPI 10 fonctionne dès PHP 7.4 : le code du plugin reste compatible.
                'min' => '7.4',
            ],
        ],
    ];
}

/**
 * Prérequis vérifiés avant l'installation (en plus de la clé « requirements »).
 *
 * @return boolean
 */
function plugin_custombranding_check_prerequisites()
{
    // Détection du type réel des fichiers envoyés : extension « fileinfo » obligatoire.
    if (!class_exists('finfo')) {
        echo __('The PHP "fileinfo" extension is required.', 'custombranding');
        return false;
    }
    return true;
}

/**
 * Vérification de la configuration, appelée par GLPI avant l'activation.
 *
 * @param boolean $verbose Afficher les messages d'erreur
 *
 * @return boolean
 */
function plugin_custombranding_check_config($verbose = false)
{
    return true;
}
