<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Enrichit le moteur de tableaux de bord natif de GLPI (aucun moteur parallèle) :
 *  - cartes d'indicateurs de pilotage (SLA, délais, ancienneté du backlog,
 *    réouverture, résolution directe, charge par technicien, par client),
 *    chacune comparée à la période précédente ;
 *  - types de widgets : indicateur avec tendance, jauge, carte de chaleur, classement ;
 *  - filtres : contrat, priorité, fournisseur (ils s'appliquent aussi aux cartes natives) ;
 *  - tableau de bord « Pilotage – Direction » créé à l'installation ;
 *  - tableaux par profil créés à l'installation : « Vue générale » (administrateurs),
 *    « Ma journée » (ingénieurs), « Mes demandes et mon parc » (clients) ;
 *  - barre du haut propre à la « Vue générale » : nouveau ticket, période ;
 *  - cartes issues du plugin Rapport s'il est actif.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Advanceddashboard\Cards;
use GlpiPlugin\Advanceddashboard\DefaultDashboard;
use GlpiPlugin\Advanceddashboard\Filters\ContractFilter;
use GlpiPlugin\Advanceddashboard\Filters\PriorityFilter;
use GlpiPlugin\Advanceddashboard\Filters\SupplierFilter;

define('PLUGIN_ADVANCEDDASHBOARD_VERSION', '1.2.0');
define('PLUGIN_ADVANCEDDASHBOARD_MIN_GLPI', '12.0.0');
define('PLUGIN_ADVANCEDDASHBOARD_MAX_GLPI', '12.0.99');

/**
 * Déclaration des hooks (appelée à chaque requête).
 */
function plugin_init_advanceddashboard(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['advanceddashboard'] = true;

    if (!Plugin::isPluginActive('advanceddashboard')) {
        return;
    }

    // Tout passe par les points d'accroche du moteur natif : les cartes apparaissent
    // dans « Ajouter un widget » de n'importe quel tableau de bord.
    $PLUGIN_HOOKS[Hooks::DASHBOARD_CARDS]['advanceddashboard']    = [Cards::class, 'registerCards'];
    $PLUGIN_HOOKS[Hooks::DASHBOARD_TYPES]['advanceddashboard']    = [Cards::class, 'registerTypes'];
    $PLUGIN_HOOKS[Hooks::DASHBOARD_DEFAULTS]['advanceddashboard'] = [DefaultDashboard::class, 'registerDefaults'];
    $PLUGIN_HOOKS[Hooks::DASHBOARD_FILTERS]['advanceddashboard']  = [
        ContractFilter::class,
        PriorityFilter::class,
        SupplierFilter::class,
    ];

    // Bordure des cartes ; « Vue générale » : styles, barre du haut et courbes (public/css, public/js).
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['advanceddashboard']        = 'css/overview.css';
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['advanceddashboard'] = 'js/overview.js';
    if (Session::getLoginUserID() !== false && Ticket::canCreate()) {
        // Adresse du bouton « Nouveau ticket », lue par overview.js.
        $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['advanceddashboard'] = [
            ['tag' => 'meta', 'properties' => ['name' => 'advdash-new-ticket', 'content' => Ticket::getFormURL()]],
        ];
    }

    // Objectifs (seuils vert / orange / rouge) : réservés aux administrateurs.
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['config_page']['advanceddashboard'] = 'front/config.form.php';
    }
}

/**
 * Métadonnées du plugin (Configuration > Plugins).
 */
function plugin_version_advanceddashboard(): array
{
    return [
        'name'         => 'Tableau de bord avancé',
        'version'      => PLUGIN_ADVANCEDDASHBOARD_VERSION,
        'author'       => 'Aptitude Services',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ADVANCEDDASHBOARD_MIN_GLPI,
                'max' => PLUGIN_ADVANCEDDASHBOARD_MAX_GLPI,
            ],
            'php'  => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_advanceddashboard_check_prerequisites(): bool
{
    return true;
}

function plugin_advanceddashboard_check_config($verbose = false): bool
{
    return true;
}
