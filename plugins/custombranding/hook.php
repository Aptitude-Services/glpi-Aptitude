<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation, mise à jour et désinstallation du plugin.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/**
 * Charge explicitement les classes du plugin.
 *
 * Pendant l'installation, le plugin n'est pas encore « chargé » par GLPI :
 * son autoloader peut donc ne pas répondre.
 *
 * @return void
 */
function plugin_custombranding_load_classes()
{
    foreach (['toolbox', 'image', 'config', 'hometabs', 'formfields', 'formtabs', 'userfields', 'usertabs', 'contractfields', 'contracttabs', 'assettabs', 'computerfields', 'networkfields', 'softwarefields', 'softwaretabs', 'ticketfields', 'userlabels', 'idprivacy', 'ticketref', 'entityprofiles', 'entitytitles', 'teamprofiles', 'clienttypes', 'assettypes', 'assetmenu', 'teamcontracts', 'clientlist', 'bellread'] as $name) {
        $class = 'PluginCustombranding' . ucfirst($name);
        if (!class_exists($class)) {
            require_once __DIR__ . '/inc/' . $name . '.class.php';
        }
    }
}

/**
 * Installation ET mise à jour du plugin (GLPI appelle cette même fonction).
 *
 * - crée le dossier de stockage des images hors du dossier du plugin
 *   (GLPI_PLUGIN_DOC_DIR/custombranding) : les fichiers survivent aux mises à jour ;
 * - crée uniquement les clés de configuration manquantes : une mise à jour
 *   conserve donc les réglages existants ;
 * - GLPI 12 : écrit la traduction locale « Titre » → « Fonction » (PluginCustombrandingUserlabels) ;
 * - GLPI 12 : crée les tables des références de tickets et numérote les tickets qui n'en ont pas
 *   (PluginCustombrandingTicketref), celles des profils et des fonctions d'entité
 *   (PluginCustombrandingEntityprofiles, PluginCustombrandingEntitytitles), et celle des
 *   notifications déjà vues (PluginCustombrandingBellread) ;
 * - GLPI 12 : crée les statuts des applications et règle les colonnes de leur liste, une seule fois
 *   (PluginCustombrandingAssetmenu).
 *
 * @return boolean
 */
function plugin_custombranding_install()
{
    plugin_custombranding_load_classes();

    if (!PluginCustombrandingImage::ensureStorageDir()) {
        Session::addMessageAfterRedirect(
            sprintf(
                __('Unable to create or write to the directory "%s". Check the permissions of the web server user.', 'custombranding'),
                PluginCustombrandingImage::getStorageDir()
            ),
            false,
            ERROR
        );
        return false;
    }

    $current = Config::getConfigurationValues(PluginCustombrandingConfig::CONTEXT);
    $missing = array_diff_key(PluginCustombrandingConfig::getDefaults(), is_array($current) ? $current : []);
    if (count($missing) > 0) {
        Config::setConfigurationValues(PluginCustombrandingConfig::CONTEXT, $missing);
    }

    // Couleurs par client, abandonnées : l'application garde partout les siennes.
    Config::deleteConfigurationValues(PluginCustombrandingConfig::CONTEXT, ['client_tones']);

    PluginCustombrandingContractfields::hideSupportHoursOnce();

    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        PluginCustombrandingUserlabels::install();
        PluginCustombrandingTicketref::install();
        PluginCustombrandingEntityprofiles::install();
        PluginCustombrandingEntitytitles::install();
        PluginCustombrandingBellread::install();
        PluginCustombrandingAssetmenu::install();
    }

    return true;
}

/**
 * Désinstallation : nettoyage complet.
 *
 * - suppression de toutes les clés du contexte « plugin:custombranding » dans glpi_configs ;
 * - suppression des images déposées et de leur dossier ;
 * - suppression de la traduction locale « Fonction », des références de tickets et des
 *   notifications déjà vues.
 *
 * Une simple désactivation (ou une mise à jour) ne supprime rien.
 *
 * @return boolean
 */
function plugin_custombranding_uninstall()
{
    plugin_custombranding_load_classes();

    // Clés connues + éventuelles clés héritées d'anciennes versions du plugin.
    $stored = Config::getConfigurationValues(PluginCustombrandingConfig::CONTEXT);
    $keys   = array_unique(array_merge(
        array_keys(is_array($stored) ? $stored : []),
        array_keys(PluginCustombrandingConfig::getDefaults())
    ));
    Config::deleteConfigurationValues(PluginCustombrandingConfig::CONTEXT, $keys);

    PluginCustombrandingImage::deleteStorageDir();
    PluginCustombrandingUserlabels::uninstall();
    PluginCustombrandingTicketref::uninstall();
    PluginCustombrandingEntityprofiles::uninstall();
    PluginCustombrandingEntitytitles::uninstall();
    PluginCustombrandingBellread::uninstall();

    return true;
}

/**
 * Hook « redefine_menus » : appelé par GLPI juste avant d'afficher le menu.
 * Retire les entrées masquées dans la configuration du plugin.
 *
 * @param mixed $menu Menu fourni par GLPI
 *
 * @return mixed Menu à afficher
 */
function plugin_custombranding_redefine_menus($menu)
{
    try {
        $menu = PluginCustombrandingMenu::apply($menu);
    } catch (\Throwable $e) {
        // Le menu doit toujours s'afficher : en cas d'erreur, il reste complet.
        trigger_error(
            sprintf('Custom Branding : entrées du menu non masquées : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }

    // Espace client (GLPI 12) : contrats en lecture seule, sans bouton « Ajouter ».
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        $menu = PluginCustombrandingContractscope::adaptMenu($menu);
        $menu = PluginCustombrandingEntityprofiles::adaptMenu($menu);
        $menu = PluginCustombrandingClientpages::adaptMenu($menu);
    }

    // Portail self-service moderne : formulaires des tuiles dans le menu, libellés adaptés.
    try {
        $menu = PluginCustombrandingPortal::adaptMenu($menu);
    } catch (\Throwable $e) {
        trigger_error(
            sprintf('Custom Branding : menu du portail self-service non adapté : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }

    // Menu Parc en deux entrées, « Hardware » et « Software » : en dernier, il échange deux secteurs.
    try {
        $menu = PluginCustombrandingAssetmenu::adaptMenu($menu);
    } catch (\Throwable $e) {
        trigger_error(
            sprintf('Custom Branding : menu « Parc » non regroupé : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }

    return $menu;
}

/**
 * Hook « display_central » : GLPI l'appelle sur la page d'accueil (interface standard et,
 * en GLPI 11 et 12, accueil du self-service). Avec le portail self-service moderne, affiche
 * le tableau de bord des tickets sur l'accueil du self-service ; ne fait rien sinon.
 *
 * @return void
 */
function plugin_custombranding_display_central()
{
    try {
        PluginCustombrandingPortal::showHome();
    } catch (\Throwable $e) {
        // L'accueil natif reste affiché (les règles de masquage exigent le tableau de bord).
        trigger_error(
            sprintf('Custom Branding : tableau de bord du self-service non affiché : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }
}

/**
 * Hook « change_entity » : appelé par GLPI à la connexion et à chaque changement
 * d'entité, juste après le calcul du nom de l'entité active.
 *
 * Le nom affiché commence à la première entité habilitée de l'utilisateur, sans les
 * entités parentes.
 *
 * @param mixed $params Paramètres transmis par GLPI (inutilisés)
 *
 * @return void
 */
/**
 * Hook « change_profile » (espace client, GLPI 12) : GLPI vient de recharger les droits du
 * profil ; un compte client garde ses contrats en lecture seule.
 *
 * @return void
 */
function plugin_custombranding_change_profile()
{
    PluginCustombrandingEntityprofiles::forget();
    PluginCustombrandingContractscope::restrictSessionRights(true);
    PluginCustombrandingEntityprivacy::applyToSession();
    PluginCustombrandingIdprivacy::applyToSession();
    PluginCustombrandingPortal::applyLayoutToSession();
    PluginCustombrandingTeamprofiles::applyToSession();
    PluginCustombrandingClienttypes::applyToSession();
    PluginCustombrandingClientspace::forget();
}

function plugin_custombranding_change_entity($params = null)
{
    try {
        PluginCustombrandingEntitypath::applyToSession();
        if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
            PluginCustombrandingEntityprivacy::applyToSession();
            PluginCustombrandingClientspace::nameEntity();
            PluginCustombrandingClienttypes::applyToSession();
        }
    } catch (\Throwable $e) {
        // Un libellé ne doit jamais empêcher la connexion : GLPI garde son nom d'origine.
        trigger_error(
            sprintf('Custom Branding : nom de l\'entité active non adapté : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }
}

/**
 * Hook « item_purge » sur Entity : une entité supprimée définitivement emporte ses logos.
 *
 * @param CommonDBTM $item Entité supprimée
 *
 * @return void
 */
function plugin_custombranding_item_purge_entity($item)
{
    try {
        if ($item instanceof Entity && (int) $item->getID() >= 0) {
            PluginCustombrandingImage::deleteEntityDir((int) $item->getID());
            if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
                PluginCustombrandingEntityprofiles::onPurge($item);
                PluginCustombrandingEntitytitles::onPurge($item);
                PluginCustombrandingClienttypes::forget((int) $item->getID());
            }
        }
    } catch (\Throwable $e) {
        // La suppression de l'entité ne doit jamais échouer à cause d'un logo.
        trigger_error(
            sprintf('Custom Branding : logos de l\'entité supprimée non effacés : %s', $e->getMessage()),
            E_USER_WARNING
        );
    }
}

/**
 * Hook « post_init » (espace client, GLPI 12) : tous les plugins sont prêts, la page n'est pas
 * encore calculée.
 *
 * @return void
 */
function plugin_custombranding_post_init()
{
    PluginCustombrandingClientpages::register();
    PluginCustombrandingEntityprivacy::postInit();
    PluginCustombrandingIdprivacy::postInit();
    PluginCustombrandingUservisibility::postInit();
    PluginCustombrandingContractlabels::postInit();
    PluginCustombrandingContractprivacy::postInit();
    PluginCustombrandingContracttypes::postInit();
    PluginCustombrandingEntityprofiles::postInit();
    PluginCustombrandingEntitytitles::postInit();
    PluginCustombrandingTicketlist::postInit();
    PluginCustombrandingAssetmenu::postInit();
    PluginCustombrandingTeamprofiles::postInit();
    PluginCustombrandingClienttypes::postInit();
    PluginCustombrandingTeamcontracts::postInit();
    PluginCustombrandingClientspace::postInit();
}

/**
 * Hook « pre_item_list » (espace client, GLPI 12) : avant une page de liste.
 *
 * @param mixed $params ['itemtype' => type listé]
 *
 * @return void
 */
function plugin_custombranding_pre_item_list($params)
{
    PluginCustombrandingEntityprivacy::preItemList($params);
    PluginCustombrandingIdprivacy::preItemList($params);
    PluginCustombrandingContractlabels::preItemList($params);
    PluginCustombrandingContractprivacy::preItemList($params);
    PluginCustombrandingTicketlist::preItemList($params);
    PluginCustombrandingAssetmenu::preItemList($params);
}

/**
 * Hook « item_get_datas » (espace client, GLPI 12) : balises d'une notification, calculées pour
 * un destinataire.
 *
 * @param mixed $target
 *
 * @return void
 */
function plugin_custombranding_item_get_datas($target)
{
    PluginCustombrandingEntityprivacy::cleanNotification($target);
    PluginCustombrandingIdprivacy::cleanNotification($target);
}

/**
 * Hook « pre_show_item » (espace client, GLPI 12) : avant l'onglet principal d'une fiche.
 *
 * @param mixed $params ['item' => objet affiché, 'options' => options de la fiche]
 *
 * @return void
 */
function plugin_custombranding_pre_show_item($params)
{
    PluginCustombrandingEntityprivacy::preShowTab($params);
    PluginCustombrandingTicketprogress::preShowItem($params);
}

/**
 * Hook « post_show_item » (espace client, GLPI 12) : après l'onglet principal d'une fiche.
 *
 * @param mixed $params voir plugin_custombranding_pre_show_item()
 *
 * @return void
 */
function plugin_custombranding_post_show_item($params)
{
    PluginCustombrandingEntityprofiles::postShowForm($params);
    PluginCustombrandingEntityprivacy::postShowTab($params);
}

/**
 * Hook « pre_show_tab » : avant le contenu d'un onglet. Fiches utilisateur, contrat et matériel : le
 * contenu d'un onglet retiré est mis de côté (voir PluginCustombrandingFormtabs). Contrat : types masqués
 * du menu retirés de l'onglet « Éléments affectés » (voir PluginCustombrandingContracttypes). Espace
 * client : profils proposés dans l'onglet Habilitations (voir PluginCustombrandingProfilechoice).
 *
 * @param mixed $params ['item' => objet affiché, 'options' => options de l'onglet]
 *
 * @return void
 */
function plugin_custombranding_pre_show_tab($params)
{
    // Espace client (GLPI 12) : onglet Habilitations d'un admin client, profils User et Admin.
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        PluginCustombrandingProfilechoice::preShowTab($params);
        PluginCustombrandingEntityprivacy::preShowTab($params);
        PluginCustombrandingEntityprofiles::preShowTab($params);
    }
    PluginCustombrandingUsertabs::preShowTab($params);
    PluginCustombrandingContracttabs::preShowTab($params);
    PluginCustombrandingAssettabs::preShowTab($params);
    PluginCustombrandingSoftwaretabs::preShowTab($params);
    PluginCustombrandingContracttypes::preShowTab($params);
    // Espace client : onglets « Contrats » d'un matériel et « Documents » d'un contrat en lecture
    // seule. Capture ouverte en dernier, refermée en premier (post_show_tab) : un onglet retiré
    // ci-dessus reste retiré.
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        PluginCustombrandingContractprivacy::preShowTab($params);
        PluginCustombrandingContractlinks::preShowTab($params);
        // Profil limité à ses tickets : onglet « Tickets » d'un contrat sans ceux des autres.
        PluginCustombrandingTeamprofiles::preShowTab($params);
        // Équipements d'un contrat : liste et fenêtre d'ajout à la place de l'onglet de GLPI.
        PluginCustombrandingContractitems::preShowTab($params);
    }
}

/**
 * Hook « post_show_tab » : après le contenu d'un onglet. Fiches utilisateur, contrat et matériel : le
 * contenu d'un onglet retiré est jeté.
 *
 * @param mixed $params voir plugin_custombranding_pre_show_tab()
 *
 * @return void
 */
function plugin_custombranding_post_show_tab($params)
{
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        PluginCustombrandingContractitems::postShowTab($params);
        PluginCustombrandingTeamprofiles::postShowTab($params);
        PluginCustombrandingContractlinks::postShowTab($params);
        PluginCustombrandingContractprivacy::postShowTab($params);
    }
    PluginCustombrandingContracttypes::postShowTab($params);
    PluginCustombrandingUsertabs::postShowTab($params);
    PluginCustombrandingContracttabs::postShowTab($params);
    PluginCustombrandingAssettabs::postShowTab($params);
    PluginCustombrandingSoftwaretabs::postShowTab($params);
    if (PluginCustombrandingToolbox::isGlpi12OrLater()) {
        PluginCustombrandingEntityprofiles::postShowTab($params);
        PluginCustombrandingEntityprivacy::postShowTab($params);
    }
}

/**
 * Hook « add_default_where » (espace client, GLPI 12) : GLPI n'accepte qu'une fonction par
 * plugin ; elle restreint pour un compte client la recherche des utilisateurs, des contrats,
 * des profils et des fonctions aux entités du compte, et pour un profil de l'équipe limité à
 * ses contrats, celle des contrats.
 *
 * @param mixed $params [itemtype, critères]
 *
 * @return mixed [itemtype, critères]
 */
function plugin_custombranding_add_default_where($params)
{
    if (!is_array($params) || count($params) < 2) {
        return $params;
    }
    $params = PluginCustombrandingAssetmenu::addDefaultWhere($params);

    return PluginCustombrandingEntitytitles::addDefaultWhere(
        PluginCustombrandingEntityprofiles::addDefaultWhere(
            PluginCustombrandingContractprivacy::addDefaultWhere(
                PluginCustombrandingTeamcontracts::addDefaultWhere(
                    PluginCustombrandingContractscope::addDefaultWhere(
                        PluginCustombrandingUservisibility::addDefaultWhere($params)
                    )
                )
            )
        )
    );
}

/**
 * Hook « redefine_api_schemas » (API v2, espace client, GLPI 12) : une seule fonction par plugin.
 *
 * @param mixed $data ['controller' => …, 'schemas' => …]
 *
 * @return mixed
 */
function plugin_custombranding_redefine_api_schemas($data)
{
    return is_array($data)
        ? PluginCustombrandingTeamcontracts::redefineApiSchemas(
            PluginCustombrandingEntitytitles::redefineApiSchemas(PluginCustombrandingContractprivacy::redefineApiSchemas($data))
        )
        : $data;
}

/**
 * Appelée par GLPI quand il construit les critères de recherche d'un type. Pour un compte
 * client : critères d'entité et d'identifiant exclus (PluginCustombrandingEntityprivacy,
 * PluginCustombrandingIdprivacy), et « Profils (Entité) » des utilisateurs remplacé par
 * « Profils ». Pour notre équipe : « Référence client » des tickets, « Entité » des profils et
 * des fonctions.
 *
 * @param string $itemtype
 *
 * @return array
 */
function plugin_custombranding_getAddSearchOptionsNew($itemtype)
{
    if (!PluginCustombrandingToolbox::isGlpi12OrLater()) {
        return [];
    }
    PluginCustombrandingEntityprivacy::excludeOptions($itemtype);
    PluginCustombrandingIdprivacy::excludeOptions($itemtype);
    PluginCustombrandingContractprivacy::excludeOptions($itemtype);
    return array_merge(
        PluginCustombrandingEntityprivacy::addedOptions($itemtype),
        PluginCustombrandingIdprivacy::addedOptions($itemtype),
        PluginCustombrandingEntityprofiles::addedOptions($itemtype),
        PluginCustombrandingEntitytitles::addedOptions($itemtype)
    );
}
