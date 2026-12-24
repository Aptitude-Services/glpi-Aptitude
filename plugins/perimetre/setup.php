<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formulaire de ticket adapté à chaque client :
 *  - onglet « Formulaire de ticket » de l'entité : familles d'équipements
 *    proposées (postes de travail, serveurs, matériel réseau, imprimantes,
 *    téléphones), héritées de l'entité parente par défaut ;
 *  - question de formulaire « Équipement du client » : famille, puis équipement
 *    du parc du client, limités à ce réglage ;
 *  - champ de destination qui rattache l'équipement choisi au ticket.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Form\Destination\FormDestinationChange;
use Glpi\Form\Destination\FormDestinationManager;
use Glpi\Form\Destination\FormDestinationProblem;
use Glpi\Form\Destination\FormDestinationTicket;
use Glpi\Form\QuestionType\QuestionTypesManager;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Perimetre\ClientEquipmentField;
use GlpiPlugin\Perimetre\EntityScope;
use GlpiPlugin\Perimetre\QuestionTypeClientEquipment;

define('PLUGIN_PERIMETRE_VERSION', '1.0.0');
define('PLUGIN_PERIMETRE_MIN_GLPI', '11.0.0');
define('PLUGIN_PERIMETRE_MAX_GLPI', '12.0.99');

/**
 * Déclaration des hooks (appelée à chaque requête).
 */
function plugin_init_perimetre(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['perimetre'] = true;

    if (!Plugin::isPluginActive('perimetre')) {
        return;
    }

    // Onglet « Formulaire de ticket » des entités (clients).
    Plugin::registerClass(EntityScope::class, ['addtabon' => ['Entity']]);

    // Configuration > Plugins > Périmètre client : types d'ordinateur « serveurs ».
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['perimetre'] = 'front/config.form.php';

    // Réglage d'une entité supprimée définitivement.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['perimetre'] = ['Entity' => 'plugin_perimetre_entity_purge'];

    // Question « Équipement du client » et son rattachement au ticket.
    QuestionTypesManager::getInstance()->registerPluginQuestionType(new QuestionTypeClientEquipment());
    $destinations = FormDestinationManager::getInstance();
    foreach ([FormDestinationTicket::class, FormDestinationChange::class, FormDestinationProblem::class] as $destination) {
        $destinations->registerPluginCommonITILConfigField($destination, new ClientEquipmentField());
    }
}

/**
 * Métadonnées du plugin (Configuration > Plugins).
 */
function plugin_version_perimetre(): array
{
    return [
        'name'         => 'Périmètre client',
        'version'      => PLUGIN_PERIMETRE_VERSION,
        'author'       => 'Aptitude Services',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_PERIMETRE_MIN_GLPI,
                'max' => PLUGIN_PERIMETRE_MAX_GLPI,
            ],
            'php'  => [
                'min' => '8.2',
            ],
        ],
    ];
}

function plugin_perimetre_check_prerequisites(): bool
{
    return true;
}

function plugin_perimetre_check_config($verbose = false): bool
{
    return true;
}
