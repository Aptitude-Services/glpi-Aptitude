<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Rapports d'intervention Aptitude Support :
 *  - curatif     : un rapport par incident, créé depuis un ticket ;
 *  - préventif   : un rapport par visite de maintenance, créé depuis un contrat ;
 *  - trimestriel : bilan calculé à partir des curatifs et préventifs VALIDÉS.
 *
 * Circuit commun : brouillon → soumis → validé (contenu figé, jamais par le
 * rédacteur) → envoyé au client → réception confirmée par le client.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Http\Firewall;
use GlpiPlugin\Rapport\ProfileTab;
use GlpiPlugin\Rapport\Report;

define('PLUGIN_RAPPORT_VERSION', '1.0.0');
define('PLUGIN_RAPPORT_MIN_GLPI', '11.0.0');
define('PLUGIN_RAPPORT_MAX_GLPI', '12.0.99');

/**
 * Déclaration des hooks (appelée à chaque requête).
 */
function plugin_init_rapport(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['rapport'] = true;

    if (!Plugin::isPluginActive('rapport')) {
        return;
    }

    // Onglets « Rapport curatif » sur le ticket, « Rapports » sur le contrat,
    // « Rapports » dans les droits des profils.
    Plugin::registerClass(Report::class, ['addtabon' => ['Ticket', 'Contract']]);
    Plugin::registerClass(ProfileTab::class, ['addtabon' => ['Profile']]);

    // Menu « Assistance > Rapports ».
    if (Session::haveRight(Report::$rightname, READ)) {
        $PLUGIN_HOOKS['menu_toadd']['rapport'] = ['helpdesk' => Report::class];
    }

    // Lien de confirmation de réception envoyé au client : accessible sans session.
    // Le script vérifie lui-même un jeton aléatoire à usage unique.
    Firewall::addPluginStrategyForLegacyScripts(
        'rapport',
        '#^/front/ack\.php$#',
        Firewall::STRATEGY_NO_CHECK
    );
}

/**
 * Métadonnées du plugin (Configuration > Plugins).
 */
function plugin_version_rapport(): array
{
    return [
        'name'         => 'Rapport',
        'version'      => PLUGIN_RAPPORT_VERSION,
        'author'       => 'Aptitude Services',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_RAPPORT_MIN_GLPI,
                'max' => PLUGIN_RAPPORT_MAX_GLPI,
            ],
            'php'  => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_rapport_check_prerequisites(): bool
{
    return true;
}

function plugin_rapport_check_config($verbose = false): bool
{
    return true;
}
