<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Rapports d'intervention :
 *  - curatif     : 1 rapport = 1 ticket traité ;
 *  - préventif   : 1 rapport = 1 visite de maintenance (contrat + client final) ;
 *  - trimestriel : 1 rapport = 1 trimestre, calculé à partir des curatifs et
 *                  préventifs validés de la période ;
 *  - COMEX       : synthèse de direction calculée à la demande à partir des
 *                  trimestriels validés, réservée à l'entité racine.
 *
 * Circuit commun : Brouillon → Soumis → Validé par le supérieur (figé, empreinte SHA-256)
 * et envoyé aussitôt au client ; « À corriger » renvoie au rédacteur. Le ticket résolu d'un
 * curatif est clos à la validation, sans attendre le client.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Http\Firewall;
use GlpiPlugin\Rapport\EntityConfig;
use GlpiPlugin\Rapport\Menu;
use GlpiPlugin\Rapport\ProfileTab;
use GlpiPlugin\Rapport\Report;

define('PLUGIN_RAPPORT_VERSION', '2.4.0');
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

    // Onglets : « Rapport curatif » sur le ticket, « Rapports » sur le contrat et
    // sur l'entité (paramètres), droits sur les profils. Notifications du circuit.
    Plugin::registerClass(Report::class, [
        'addtabon'                    => ['Ticket', 'Contract'],
        'notificationtemplates_types' => true,
    ]);
    Plugin::registerClass(EntityConfig::class, ['addtabon' => ['Entity']]);
    Plugin::registerClass(ProfileTab::class, ['addtabon' => ['Profile']]);

    // Ticket résolu après la validation de son rapport curatif : clos sans attendre le client.
    $PLUGIN_HOOKS['pre_item_update']['rapport'] = ['Ticket' => [Report::class, 'closeOnSolve']];

    // Interface standard : rubrique « Rapports » (Curatif, Préventif, Trimestriel, COMEX),
    // chaque entrée n'étant visible qu'avec ses droits (voir Menu::getMenuContent()).
    if (Menu::canView()) {
        $PLUGIN_HOOKS['menu_toadd']['rapport'] = [Menu::SECTOR => [Menu::class]];
    }
    Menu::refreshSessionCache();

    // Interface simplifiée (clients) : GLPI ne garde dans la session d'un profil client
    // que les droits listés dans Profile::$helpdesk_rights ; sans cette ligne, le droit
    // « Rapports » (Lire, Confirmer la réception) d'un profil Self-Service serait ignoré.
    if (!in_array(Report::$rightname, Profile::$helpdesk_rights, true)) {
        Profile::$helpdesk_rights[] = Report::$rightname;
    }

    // Interface simplifiée (clients) : rubrique « Rapports » > Curatif, Trimestriel
    // (rapports envoyés seulement).
    if (Session::getCurrentInterface() === 'helpdesk' && Session::haveRight(Report::$rightname, READ)) {
        $PLUGIN_HOOKS['redefine_menus']['rapport'] = [Menu::class, 'redefineHelpdeskMenu'];
    }

    // Lien personnel envoyé au client (lecture, accusé de réception) : accessible sans session.
    // Le script vérifie lui-même un jeton aléatoire.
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
                'min'  => '8.2',
                'exts' => ['zip' => ['required' => true]],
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
