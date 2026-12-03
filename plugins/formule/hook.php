<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation, désinstallation, listes administrables, critère de règle
 * et fonctions appelées par les hooks déclarés dans setup.php.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Formule\ContractOffer;
use GlpiPlugin\Formule\Coverage;
use GlpiPlugin\Formule\Criterion;
use GlpiPlugin\Formule\CriterionCategory;
use GlpiPlugin\Formule\LicenseAlert;

/**
 * Tables du plugin (ordre de création ; suppression dans l'ordre inverse).
 *
 * @return array<string, string> nom de table => définition des colonnes
 */
function plugin_formule_tables(): array
{
    return [
        // Catégories du catalogue (Support & Niveaux, Supervision…).
        'glpi_plugin_formule_criterioncategories' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `ranking` int NOT NULL DEFAULT '0',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `ranking` (`ranking`)",

        // Catalogue des critères de service (géré uniquement dans son menu).
        'glpi_plugin_formule_criterions' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `code` varchar(100) NOT NULL DEFAULT '',
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `plugin_formule_criterioncategories_id` int {SIGN} NOT NULL DEFAULT '0',
            `ranking` int NOT NULL DEFAULT '0',
            `is_active` tinyint NOT NULL DEFAULT '1',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `code` (`code`),
            KEY `name` (`name`),
            KEY `plugin_formule_criterioncategories_id` (`plugin_formule_criterioncategories_id`),
            KEY `ranking` (`ranking`),
            KEY `is_active` (`is_active`)",

        // Formule = extension 1-1 d'un type de contrat GLPI.
        // ticket_quota NULL = illimité.
        'glpi_plugin_formule_formulas' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracttypes_id` int {SIGN} NOT NULL DEFAULT '0',
            `slms_id` int {SIGN} NOT NULL DEFAULT '0',
            `ticket_quota` int DEFAULT NULL,
            `is_active` tinyint NOT NULL DEFAULT '1',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `contracttypes_id` (`contracttypes_id`),
            KEY `slms_id` (`slms_id`),
            KEY `is_active` (`is_active`)",

        // Critères inclus dans une formule.
        'glpi_plugin_formule_formulas_criterions' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `plugin_formule_formulas_id` int {SIGN} NOT NULL DEFAULT '0',
            `plugin_formule_criterions_id` int {SIGN} NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_formule_formulas_id`, `plugin_formule_criterions_id`),
            KEY `plugin_formule_criterions_id` (`plugin_formule_criterions_id`)",

        // Offre d'un contrat : forfait recopié de la formule (modifiable).
        'glpi_plugin_formule_contractoffers' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `ticket_quota` int DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `contracts_id` (`contracts_id`)",

        // Suppléments (mode = 'extra') et exclusions (mode = 'excluded') d'un contrat.
        'glpi_plugin_formule_contractoffers_criterions' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `plugin_formule_criterions_id` int {SIGN} NOT NULL DEFAULT '0',
            `mode` varchar(10) NOT NULL DEFAULT 'extra',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`contracts_id`, `plugin_formule_criterions_id`),
            KEY `plugin_formule_criterions_id` (`plugin_formule_criterions_id`),
            KEY `mode` (`mode`)",

        // Compteur journalier des références APT<n>-<JJMM>/COM/<AAAA>.
        'glpi_plugin_formule_referencecounters' => "
            `day` date NOT NULL,
            `value` int NOT NULL DEFAULT '0',
            PRIMARY KEY (`day`)",

        // Tickets ouverts hors couverture (par un technicien).
        'glpi_plugin_formule_tickets' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `tickets_id` int {SIGN} NOT NULL DEFAULT '0',
            `is_out_of_coverage` tinyint NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `tickets_id` (`tickets_id`),
            KEY `is_out_of_coverage` (`is_out_of_coverage`)",

        // Alertes de fin de licence déjà envoyées : une par licence, échéance et seuil
        // (une licence renouvelée a une nouvelle échéance : ses alertes repartent).
        'glpi_plugin_formule_licensealerts' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `softwarelicenses_id` int {SIGN} NOT NULL DEFAULT '0',
            `expire` date NOT NULL,
            `months` int NOT NULL DEFAULT '0',
            `date_sent` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`softwarelicenses_id`, `expire`, `months`)",
    ];
}

/**
 * Installation et mise à jour (même fonction).
 */
function plugin_formule_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    foreach (plugin_formule_tables() as $table => $columns) {
        if ($DB->tableExists($table)) {
            continue;
        }
        $columns = str_replace('{SIGN}', $sign, $columns);
        $DB->doQuery(
            "CREATE TABLE `$table` ($columns)
             ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC"
        );
    }

    plugin_formule_seed();

    // Paramètres (Configuration > Plugins > Formules de contrat : à venir).
    Config::setConfigurationValues('plugin:formule', [
        // Seuils d'alerte de fin de licence, en mois avant l'échéance.
        'license_alert_months' => Config::getConfigurationValue('plugin:formule', 'license_alert_months') ?? '5,3,1',
    ]);

    CronTask::register(LicenseAlert::class, 'licensealert', DAY_TIMESTAMP, [
        'comment' => 'Alertes de fin de licence des solutions couvertes',
        'mode'    => CronTask::MODE_EXTERNAL,
    ]);

    return true;
}

/**
 * Catégories initiales du catalogue, insérées seulement si la liste est vide.
 */
function plugin_formule_seed(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    if (countElementsInTable('glpi_plugin_formule_criterioncategories') > 0) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $categories = [
        'Support & Niveaux',
        'Supervision & Monitoring',
        'Sécurité, SOC & Incidents',
        'Gestion des changements',
        'Gouvernance & Conformité',
        'Infrastructure & Matériel',
    ];
    foreach ($categories as $rank => $name) {
        $DB->insert('glpi_plugin_formule_criterioncategories', [
            'name'          => $name,
            'ranking'       => $rank + 1,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
    }
}

/**
 * Désinstallation : tables, configuration, tâche planifiée, journaux.
 */
function plugin_formule_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (array_reverse(array_keys(plugin_formule_tables())) as $table) {
        $DB->dropTable($table, true);
    }

    Config::deleteConfigurationValues('plugin:formule', ['license_alert_months']);
    CronTask::unregister('formule');

    $DB->delete('glpi_logs', ['itemtype' => ['LIKE', 'GlpiPlugin\\\\Formule\\\\%']]);
    $DB->delete('glpi_displaypreferences', ['itemtype' => ['LIKE', 'GlpiPlugin\\\\Formule\\\\%']]);

    return true;
}

/**
 * Catalogue des critères (Configuration > Intitulés > Formules de contrat).
 * C'est le seul endroit où l'on crée ou modifie un critère.
 *
 * @return array<class-string, string>
 */
function plugin_formule_getDropdown(): array
{
    if (!Plugin::isPluginActive('formule')) {
        return [];
    }
    return [
        CriterionCategory::class => CriterionCategory::getTypeName(2),
        Criterion::class         => Criterion::getTypeName(2),
    ];
}

// -------------------------------------------------------------------------
// Règles métier des tickets : critère « Formule du contrat »
// -------------------------------------------------------------------------

/**
 * Ajoute le critère aux règles métier des tickets.
 * Exemple : « Formule du contrat = GOLD » ET « Priorité = Très haute »
 *           → SLA TTO « GOLD P1 », SLA TTR « GOLD P1 ».
 */
function plugin_formule_getRuleCriteria(array $params): array
{
    if (($params['rule_itemtype'] ?? '') !== 'RuleTicket') {
        return [];
    }
    return [
        Coverage::RULE_CRITERION => [
            'name'      => __('Formule du contrat', 'formule'),
            'table'     => 'glpi_contracttypes',
            'field'     => 'name',
            'linkfield' => Coverage::RULE_CRITERION,
            'type'      => 'dropdown',
        ],
    ];
}

/**
 * Valeur du critère pour le ticket en cours d'évaluation.
 */
function plugin_formule_ruleCollectionPrepareInputDataForProcess(array $params): array
{
    if (($params['rule_itemtype'] ?? '') !== 'RuleTicket') {
        return [];
    }
    $input = $params['values']['input'] ?? [];
    return [Coverage::RULE_CRITERION => Coverage::contractTypeForTicketInput($input)];
}

// -------------------------------------------------------------------------
// Hooks d'objets (déclarés dans setup.php)
// -------------------------------------------------------------------------

function plugin_formule_contract_pre_add(Contract $contract): void
{
    ContractOffer::preAddContract($contract);
}

function plugin_formule_contract_pre_update(Contract $contract): void
{
    ContractOffer::preUpdateContract($contract);
}

function plugin_formule_contract_add(Contract $contract): void
{
    ContractOffer::initForContract($contract);
}

function plugin_formule_contract_update(Contract $contract): void
{
    ContractOffer::afterUpdateContract($contract);
}

function plugin_formule_ticket_pre_add(Ticket $ticket): void
{
    Coverage::preAddTicket($ticket);
}

function plugin_formule_ticket_pre_update(Ticket $ticket): void
{
    Coverage::preUpdateTicket($ticket);
}

function plugin_formule_ticket_add(Ticket $ticket): void
{
    Coverage::afterAddTicket($ticket);
}

function plugin_formule_ticket_update(Ticket $ticket): void
{
    Coverage::afterUpdateTicket($ticket);
}
