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
 *  - tickets hors couverture et ouverture limitée à P3/P4.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Formule\ContractOffer;
use GlpiPlugin\Formule\Coverage;
use GlpiPlugin\Formule\Formula;
use GlpiPlugin\Formule\LicenseAlert;

define('PLUGIN_FORMULE_VERSION', '0.4.0');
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
    Plugin::registerClass(ContractOffer::class, ['addtabon' => ['Contract']]);
    Plugin::registerClass(LicenseAlert::class);

    // Client : urgence Moyenne (P3) ou Basse (P4) seulement.
    Coverage::restrictClientUrgency();

    // Contrat : type obligatoire, référence automatique et figée, offre initialisée.
    // Ticket : contrat déduit de l'équipement, blocage hors couverture,
    // ouverture en P3/P4, escalade justifiée.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['formule'] = [
        'Contract' => 'plugin_formule_contract_pre_add',
        'Ticket'   => 'plugin_formule_ticket_pre_add',
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['formule'] = [
        'Contract' => 'plugin_formule_contract_pre_update',
        'Ticket'   => 'plugin_formule_ticket_pre_update',
    ];
    // Équipement ajouté à un ticket sans contrat : contrat de l'équipement.
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['formule'] = [
        'Contract'    => 'plugin_formule_contract_add',
        'Ticket'      => 'plugin_formule_ticket_add',
        'Item_Ticket' => 'plugin_formule_item_ticket_add',
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['formule'] = [
        'Contract' => 'plugin_formule_contract_update',
        'Ticket'   => 'plugin_formule_ticket_update',
    ];

    // Bandeau « hors couverture » et champ de justification d'escalade dans le ticket.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_FORM]['formule']  = [Coverage::class, 'showBanner'];
    $PLUGIN_HOOKS[Hooks::POST_ITEM_FORM]['formule'] = [Coverage::class, 'showEscalationField'];

    // Critère « Formule du contrat » dans les règles métier des tickets
    // (fonctions plugin_formule_getRuleCriteria / ruleCollectionPrepareInputDataForProcess).
    $PLUGIN_HOOKS[Hooks::USE_RULES]['formule'] = ['RuleTicket'];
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
