<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formules de contrat Aptitude (STARTER, BRONZE, SILVER, GOLD, PLATINUM…) :
 *  - la formule = un type de contrat GLPI enrichi (SLM, critères, forfait) ;
 *  - le contrat hérite des critères de sa formule, plus des suppléments,
 *    moins des exclusions ;
 *  - référence automatique APT<n>-<JJMM>/COM/<AAAA>, figée après création ;
 *  - critère de règle « Formule du contrat » pour affecter les SLA aux tickets ;
 *  - onglet « Objectifs SLA » sur le SLA (SLM) : couverture 8x5/24x7 et grille P1–P4,
 *    qui tiennent à jour calendrier, SLA GLPI et règles métier ;
 *  - tickets hors couverture et ouverture limitée à P3/P4 ;
 *  - forfait de tickets du contrat : une fois épuisé, le client ne peut plus en créer ;
 *  - onglet « SLA » du contrat et ingénieurs responsables, assignés d'office à ses tickets.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Formule\ContractAlert;
use GlpiPlugin\Formule\ContractAlertSetting;
use GlpiPlugin\Formule\ContractInfo;
use GlpiPlugin\Formule\ContractOffer;
use GlpiPlugin\Formule\ContractSla;
use GlpiPlugin\Formule\Coverage;
use GlpiPlugin\Formule\Formula;
use GlpiPlugin\Formule\LicenseAlert;
use GlpiPlugin\Formule\SlaObjective;
use GlpiPlugin\Formule\SlmCoverage;

define('PLUGIN_FORMULE_VERSION', '0.10.1');
define('PLUGIN_FORMULE_MIN_GLPI', '11.0.0');
define('PLUGIN_FORMULE_MAX_GLPI', '12.0.99');

/**
 * Déclaration des hooks (appelée à chaque requête).
 */
function plugin_init_formule(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['formule'] = true;

    if (!Plugin::isPluginActive('formule')) {
        return;
    }

    // Onglet « Formule » sur le type de contrat, « Contenu de l'offre » sur le contrat.
    Plugin::registerClass(Formula::class, ['addtabon' => ['ContractType']]);

    // « Types de contrats » (les formules) dans le menu Gestion, juste après « Contrats »
    // (menu_toadd l'ajoute en fin de section, redefine_menus le remonte).
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['formule']     = ['management' => ['ContractType']];
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['formule'] = 'plugin_formule_redefine_menus';
    Plugin::registerClass(ContractOffer::class, ['addtabon' => ['Contract']]);
    Plugin::registerClass(ContractSla::class, ['addtabon' => ['Contract']]);
    Plugin::registerClass(ContractInfo::class);
    // Alertes de fin de contrat : ses modèles se règlent dans Configuration > Notifications.
    Plugin::registerClass(ContractAlert::class, ['notificationtemplates_types' => true]);
    // Onglet « Échéances des contrats » de l'entité, pour le super-administrateur.
    Plugin::registerClass(ContractAlertSetting::class, ['addtabon' => ['Entity']]);
    Plugin::registerClass(LicenseAlert::class);

    // Onglet « Objectifs SLA » sur le SLA GLPI (SLM), colonne « Couverture » de la liste.
    Plugin::registerClass(SlaObjective::class, ['addtabon' => ['SLM']]);
    Plugin::registerClass(SlmCoverage::class);
    plugin_formule_slm_page($PLUGIN_HOOKS);
    plugin_formule_form_page($PLUGIN_HOOKS);

    // Client : urgence Moyenne (P3) ou Basse (P4) seulement.
    Coverage::restrictClientUrgency();

    // Contrat : type obligatoire, référence automatique et figée, offre initialisée.
    // Ticket : contrat déduit de l'équipement, blocage hors couverture ou forfait épuisé,
    // ouverture en P3/P4, escalade justifiée.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['formule'] = [
        'Contract'     => 'plugin_formule_contract_pre_add',
        'ContractType' => 'plugin_formule_contracttype_pre_add',
        'Ticket'       => 'plugin_formule_ticket_pre_add',
    ];
    // Formules communes à tous les clients : en lecture seule pour un compte client.
    $PLUGIN_HOOKS[Hooks::ITEM_CAN]['formule'] = ['ContractType' => 'plugin_formule_contracttype_can'];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['formule'] = [
        'Contract' => 'plugin_formule_contract_pre_update',
        'Ticket'   => 'plugin_formule_ticket_pre_update',
    ];
    // Équipement ajouté à un ticket sans contrat : contrat de l'équipement.
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['formule'] = [
        'Contract'        => 'plugin_formule_contract_add',
        'Ticket'          => 'plugin_formule_ticket_add',
        'Item_Ticket'     => 'plugin_formule_item_ticket_add',
        // Contrat ajouté à un ticket : ses ingénieurs responsables sont assignés.
        'Ticket_Contract' => 'plugin_formule_ticket_contract_add',
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['formule'] = [
        'Contract'     => 'plugin_formule_contract_update',
        'Ticket'       => 'plugin_formule_ticket_update',
        'ContractType' => 'plugin_formule_contracttype_update',
    ];
    // SLA ou formule supprimés : réglages et règles générées retirés.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['formule'] = [
        'Contract'     => 'plugin_formule_contract_purge',
        'Entity'       => 'plugin_formule_entity_purge',
        'SLM'          => 'plugin_formule_slm_purge',
        'ContractType' => 'plugin_formule_contracttype_purge',
        'User'         => 'plugin_formule_user_purge',
        // Contrat retiré d'un ticket : ses ingénieurs aussi, si le ticket en garde un autre.
        'Ticket_Contract' => 'plugin_formule_ticket_contract_purge',
    ];

    // Bandeau « hors couverture » et champ de justification d'escalade dans le ticket.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_FORM]['formule']  = [Coverage::class, 'showBanner'];
    // Fiche contrat : suivi (statut, responsables, alertes de fin).
    $PLUGIN_HOOKS[Hooks::POST_ITEM_FORM]['formule'] = 'plugin_formule_post_item_form';

    // Critère « Formule du contrat » dans les règles métier des tickets
    // (fonctions plugin_formule_getRuleCriteria / ruleCollectionPrepareInputDataForProcess).
    $PLUGIN_HOOKS[Hooks::USE_RULES]['formule'] = ['RuleTicket'];
}

/**
 * Pages des SLA, chargées sur elles seulement :
 *  - fiche (front/slm.form.php) : onglets horizontaux, « Objectifs SLA » et « Historique » ;
 *  - liste (front/slm.php) : colonne intitulée « Couverture ».
 */
function plugin_formule_slm_page(array &$hooks): void
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (!str_ends_with($path, '/front/slm.form.php') && !str_ends_with($path, '/front/slm.php')) {
        return;
    }

    $hooks[Hooks::ADD_CSS]['formule']        = [plugin_formule_public_file('css/slm.css')];
    $hooks[Hooks::ADD_JAVASCRIPT]['formule'] = [plugin_formule_public_file('js/slm.js')];

    // Fiche d'un SLA existant : « Objectifs SLA » par défaut à la place des onglets masqués.
    $active = Session::getActiveTab('SLM');
    if (
        str_ends_with($path, '/front/slm.form.php')
        && (int) ($_GET['id'] ?? 0) > 0
        && !isset($_GET['forcetab'])
        && ($active === '' || $active === 'SLM$main' || $active === -1 || $active === '-1'
            || str_starts_with($active, 'SLA$') || str_starts_with($active, 'OLA$'))
    ) {
        Session::setActiveTab('SLM', SlaObjective::class . '$1');
    }
}

/**
 * Formulaire du portail (/Form/Render/…) : refus et messages de la création du ticket affichés
 * dans la page.
 */
function plugin_formule_form_page(array &$hooks): void
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (preg_match('#/Form/Render/\d+$#', $path) === 1) {
        $hooks[Hooks::ADD_JAVASCRIPT]['formule'] = [plugin_formule_public_file('js/ticketquota.js')];
    }
}

/**
 * Fichier de public/ : GLPI garde l'adresse des fichiers d'un plugin un mois, la date du fichier
 * force le rechargement.
 */
function plugin_formule_public_file(string $relative): string
{
    $mtime = @filemtime(__DIR__ . '/public/' . $relative);
    return $relative . ($mtime !== false ? '?h=' . $mtime : '');
}

/**
 * Métadonnées du plugin (Configuration > Plugins).
 */
function plugin_version_formule(): array
{
    return [
        'name'         => 'Formules de contrat',
        'version'      => PLUGIN_FORMULE_VERSION,
        'author'       => 'Aptitude Services',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_FORMULE_MIN_GLPI,
                'max' => PLUGIN_FORMULE_MAX_GLPI,
            ],
            'php'  => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_formule_check_prerequisites(): bool
{
    return true;
}

function plugin_formule_check_config($verbose = false): bool
{
    return true;
}
