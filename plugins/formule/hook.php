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

use Glpi\Cache\CacheManager;
use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Formule\ClientAccount;
use GlpiPlugin\Formule\ContractAlert;
use GlpiPlugin\Formule\ContractAlertSetting;
use GlpiPlugin\Formule\ContractEngineer;
use GlpiPlugin\Formule\ContractInfo;
use GlpiPlugin\Formule\ContractOffer;
use GlpiPlugin\Formule\Coverage;
use GlpiPlugin\Formule\Criterion;
use GlpiPlugin\Formule\CriterionCategory;
use GlpiPlugin\Formule\ItemContract;
use GlpiPlugin\Formule\Formula;
use GlpiPlugin\Formule\LicenseAlert;
use GlpiPlugin\Formule\NotificationTargetContractAlert;
use GlpiPlugin\Formule\SlaObjective;
use GlpiPlugin\Formule\SlmCoverage;
use GlpiPlugin\Formule\TicketQuota;
use GlpiPlugin\Formule\TicketSla;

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

        // Offre d'un contrat. ticket_quota NULL = forfait de la formule.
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

        // Suivi d'un contrat, réservé à notre équipe. L'activité (Support N2 ou N3) et ses champs, de
        // `manufacturers_id` à `groups_id`, ne servent plus depuis la 0.10.1 : valeurs gardées, pas lues.
        'glpi_plugin_formule_contractinfos' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `activity` varchar(10) NOT NULL DEFAULT 'none',
            `notify_client` tinyint NOT NULL DEFAULT '0',
            `manufacturers_id` int {SIGN} NOT NULL DEFAULT '0',
            `publisher_reference` varchar(255) DEFAULT NULL,
            `escalation_contact` varchar(255) DEFAULT NULL,
            `publisher_end_date` date DEFAULT NULL,
            `product` varchar(255) DEFAULT NULL,
            `product_version` varchar(255) DEFAULT NULL,
            `groups_id` int {SIGN} NOT NULL DEFAULT '0',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `contracts_id` (`contracts_id`),
            KEY `activity` (`activity`),
            KEY `manufacturers_id` (`manufacturers_id`),
            KEY `groups_id` (`groups_id`)",

        // Alertes de fin de contrat : une ligne par contrat, dernier jour et échéance.
        'glpi_plugin_formule_contractalerts' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `end_date` date NOT NULL,
            `months` tinyint NOT NULL DEFAULT '0',
            `date_due` date NOT NULL,
            `state` varchar(10) NOT NULL DEFAULT 'pending',
            `date_sent` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`contracts_id`, `end_date`, `months`),
            KEY `state_due` (`state`, `date_due`)",

        // Échéances des alertes de fin de contrat propres à une entité : mois avant la fin, séparés
        // par des virgules (0 = dernier jour, vide = aucune alerte).
        'glpi_plugin_formule_contractalertsettings' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `entities_id` int {SIGN} NOT NULL DEFAULT '0',
            `months` varchar(100) NOT NULL DEFAULT '',
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`)",

        // Ingénieurs responsables d'un contrat, assignés d'office à ses tickets.
        'glpi_plugin_formule_contractengineers' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`contracts_id`, `users_id`),
            KEY `users_id` (`users_id`)",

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

        // Onglet « Objectifs SLA » : couverture d'un SLA GLPI (SLM).
        // 8x5 : horaires, pause (facultative) et jours ouvrés (0 = dimanche), calendrier tenu par le plugin.
        'glpi_plugin_formule_slmcoverages' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `slms_id` int {SIGN} NOT NULL DEFAULT '0',
            `coverage` varchar(10) NOT NULL DEFAULT '24x7',
            `begin` time NOT NULL DEFAULT '08:00:00',
            `end` time NOT NULL DEFAULT '17:00:00',
            `break_begin` time DEFAULT NULL,
            `break_end` time DEFAULT NULL,
            `days` varchar(20) NOT NULL DEFAULT '1,2,3,4,5',
            `calendars_id` int {SIGN} NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `slms_id` (`slms_id`),
            KEY `coverage` (`coverage`),
            KEY `calendars_id` (`calendars_id`)",

        // Grille P1–P4 : délai de réponse, d'intervention et de résolution.
        // slas_id : SLA GLPI tenu par le plugin (réponse = TTO, résolution = TTR, intervention : aucun).
        'glpi_plugin_formule_slatargets' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `slms_id` int {SIGN} NOT NULL DEFAULT '0',
            `priority` tinyint NOT NULL DEFAULT '0',
            `kind` varchar(20) NOT NULL DEFAULT '',
            `number_time` int DEFAULT NULL,
            `definition_time` varchar(10) NOT NULL DEFAULT 'hour',
            `slas_id` int {SIGN} NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`slms_id`, `priority`, `kind`),
            KEY `slas_id` (`slas_id`)",

        // Règles métier générées : une par formule et par priorité GLPI (1 à 6).
        'glpi_plugin_formule_slarules' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `contracttypes_id` int {SIGN} NOT NULL DEFAULT '0',
            `priority` tinyint NOT NULL DEFAULT '0',
            `rules_id` int {SIGN} NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`contracttypes_id`, `priority`),
            KEY `rules_id` (`rules_id`)",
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

    // 0.9.0 : pause des couvertures 8x5. Une couverture déjà enregistrée n'en a pas au départ.
    foreach (['break_begin' => 'end', 'break_end' => 'break_begin'] as $field => $after) {
        if (!$DB->fieldExists('glpi_plugin_formule_slmcoverages', $field, false)) {
            $DB->doQuery("ALTER TABLE `glpi_plugin_formule_slmcoverages` ADD `$field` time DEFAULT NULL AFTER `$after`");
        }
    }

    plugin_formule_seed();
    plugin_formule_rename_supervision_category();
    plugin_formule_seed_criteria();
    plugin_formule_apply_excel();
    plugin_formule_apply_sla_objectives();
    plugin_formule_install_labels();
    plugin_formule_install_display_preferences();
    plugin_formule_replace_contract_status_column();
    plugin_formule_install_contract_column(ContractInfo::SEARCH_STATUS);
    plugin_formule_install_contract_column(ContractEngineer::SEARCH_ENGINEERS);
    plugin_formule_remove_contract_cost_column();
    plugin_formule_remove_contract_activity_columns();
    plugin_formule_inherit_ticket_quotas();

    // Paramètres (Configuration > Plugins > Formules de contrat : à venir).
    Config::setConfigurationValues('plugin:formule', [
        // Seuils d'alerte de fin de licence, en mois avant l'échéance.
        'license_alert_months' => Config::getConfigurationValue('plugin:formule', 'license_alert_months') ?? '5,3,1',
    ]);

    CronTask::register(LicenseAlert::class, 'licensealert', DAY_TIMESTAMP, [
        'comment' => 'Alertes de fin de licence des solutions couvertes',
        'mode'    => CronTask::MODE_EXTERNAL,
    ]);

    CronTask::register(ContractAlert::class, 'contractalert', DAY_TIMESTAMP, [
        'comment' => 'Alertes avant la fin des contrats',
        'mode'    => CronTask::MODE_EXTERNAL,
    ]);
    plugin_formule_install_notifications(ContractAlert::DEFAULT_MONTHS);
    ContractAlert::scheduleAll();

    return true;
}

/**
 * Alertes de fin de contrat : une notification par échéance, actives, avec un modèle commun. Une
 * notification déjà présente n'est pas modifiée. Une nouvelle reprend les modèles et destinataires
 * d'une notification d'échéance existante, donc ce qui a été réglé dans Configuration > Notifications.
 *
 * @param list<int> $months_list mois avant la fin, 0 = dernier jour
 */
function plugin_formule_install_notifications(array $months_list): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $itemtype = ContractAlert::class;
    $now      = date('Y-m-d H:i:s');
    $template = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => $itemtype], 'LIMIT' => 1])->current();
    $templates_id = (int) ($template['id'] ?? 0);
    if ($templates_id === 0) {
        $html = '<p>Bonjour,</p><p>##contratalerte.message##</p>'
            . '<p>##lang.contratalerte.reference## : ##contratalerte.reference##<br>'
            . '##IFcontratalerte.client####lang.contratalerte.client## : ##contratalerte.client##<br>##ENDIFcontratalerte.client##'
            . '##IFcontratalerte.type####lang.contratalerte.type## : ##contratalerte.type##<br>##ENDIFcontratalerte.type##'
            . '##lang.contratalerte.enddate## : ##contratalerte.enddate##</p>'
            . '<p><a href="##contratalerte.url##">Ouvrir le contrat</a></p>';
        $DB->insert('glpi_notificationtemplates', [
            'name'          => 'Contrat – alerte de fin',
            'itemtype'      => $itemtype,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $templates_id = (int) $DB->insertId();
        $DB->insert('glpi_notificationtemplatetranslations', [
            'notificationtemplates_id' => $templates_id,
            'language'                 => '',
            'subject'                  => '##contratalerte.action## – ##contratalerte.name##',
            'content_text'             => trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>'], ["\n\n", "\n"], $html)))),
            'content_html'             => $html,
        ]);
    }

    foreach ($months_list as $months) {
        $event = ContractAlert::eventName($months);
        if (countElementsInTable('glpi_notifications', ['itemtype' => $itemtype, 'event' => $event]) > 0) {
            continue;
        }
        $model = $DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_notifications',
            'WHERE'  => ['itemtype' => $itemtype],
            'ORDER'  => ['is_active DESC', 'id ASC'],
            'LIMIT'  => 1,
        ])->current();
        $DB->insert('glpi_notifications', [
            'name'          => $months === 0 ? 'Contrat – dernier jour' : "Contrat – $months mois avant la fin",
            'entities_id'   => 0,
            'itemtype'      => $itemtype,
            'event'         => $event,
            'is_recursive'  => 1,
            'is_active'     => 1,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $notifications_id = (int) $DB->insertId();
        if ($model !== null) {
            foreach (['glpi_notifications_notificationtemplates', 'glpi_notificationtargets'] as $table) {
                foreach ($DB->request(['FROM' => $table, 'WHERE' => ['notifications_id' => $model['id']]]) as $row) {
                    unset($row['id']);
                    $DB->insert($table, ['notifications_id' => $notifications_id] + $row);
                }
            }
            continue;
        }
        foreach (['mailing', 'ajax'] as $mode) {
            $DB->insert('glpi_notifications_notificationtemplates', [
                'notifications_id'         => $notifications_id,
                'mode'                     => $mode,
                'notificationtemplates_id' => $templates_id,
            ]);
        }
        foreach ([Notification::GLOBAL_ADMINISTRATOR, NotificationTargetContractAlert::CLIENT_ADMINS] as $target) {
            $DB->insert('glpi_notificationtargets', [
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => $target,
            ]);
        }
    }
}

function plugin_formule_uninstall_notifications(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $where = ['itemtype' => ContractAlert::class];
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notifications', 'WHERE' => $where]) as $row) {
        $DB->delete('glpi_notificationtargets', ['notifications_id' => $row['id']]);
        $DB->delete('glpi_notifications_notificationtemplates', ['notifications_id' => $row['id']]);
    }
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notificationtemplates', 'WHERE' => $where]) as $row) {
        $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $row['id']]);
    }
    foreach (['glpi_notifications', 'glpi_notificationtemplates', 'glpi_queuednotifications'] as $table) {
        $DB->delete($table, $where);
    }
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
        'Supervision',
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
 * « Supervision & Monitoring » disait deux fois la même chose, en français et en anglais : la catégorie
 * s'appelle « Supervision ». Ses critères et les formules qui les incluent ne changent pas. Une
 * catégorie déjà renommée à la main garde son nom.
 */
function plugin_formule_rename_supervision_category(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $DB->update(
        'glpi_plugin_formule_criterioncategories',
        ['name' => 'Supervision', 'date_mod' => date('Y-m-d H:i:s')],
        ['name' => 'Supervision & Monitoring']
    );
}

/**
 * Catalogue initial des critères (celui de l'application de ticketing), créé une seule fois.
 *
 * Un critère n'est pas recréé s'il existe déjà (même code ou même nom). Le marqueur
 * « criteria_seeded » empêche aussi de recréer, à la mise à jour suivante, un critère
 * supprimé volontairement depuis le catalogue.
 */
function plugin_formule_seed_criteria(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    if ((string) Config::getConfigurationValue('plugin:formule', 'criteria_seeded') === '1') {
        return;
    }

    $catalog = [
        'Support & Niveaux' => [
            'support_n1_n2'     => 'Support N1 / N2',
            'support_n3_expert' => 'Support N3 expert',
        ],
        'Supervision' => [
            'supervision_disponibilite' => 'Supervision disponibilité',
            'supervision_performance'   => 'Supervision performance',
        ],
        'Sécurité, SOC & Incidents' => [
            'analyse_logs'                   => 'Analyse logs sécurité',
            'analyse_logs_soc'               => 'Analyse logs sécurité (corrélée SOC)',
            'detection_incidents_basique'    => 'Détection Incidents sécurité (Basique)',
            'detection_incidents_avancee'    => 'Détection Incidents sécurité (Avancée SOC)',
            'reponse_incidents_guidee'       => 'Réponse aux incidents (Guidée)',
            'reponse_incidents_active'       => 'Réponse aux incidents (Active)',
            'revue_firewall_periodique'      => 'Revue règles firewall (Périodique)',
            'revue_firewall_trimestrielle'   => 'Revue règles firewall (Trimestrielle)',
            'durcissement_recommande'        => 'Durcissement sécurité (Recommandé)',
            'durcissement_proactif'          => 'Durcissement sécurité (Proactif)',
            'gestion_vulnerabilites'         => 'Gestion des vulnérabilités',
        ],
        'Gestion des changements' => [
            'changements_mineurs'   => 'Changements inclus : Mineurs',
            'changements_standards' => 'Changements inclus : Standards',
            'changements_illimites' => 'Changements inclus : Illimités (hors projet)',
        ],
        'Gouvernance & Conformité' => [
            'reporting_trimestriel'    => 'Reporting trimestriel',
            'reporting_mensuel_comite' => 'Reporting mensuel + Comité trimestriel',
            'comite_pilotage'          => 'Comité de pilotage',
            'conformite_partiel'       => 'Accompagnement conformité (Partiel)',
            'conformite_iso_pci_audit' => 'Accompagnement conformité (ISO / PCI / Audit)',
        ],
        'Infrastructure & Matériel' => [
            'gestion_spares' => 'Gestion des spares',
        ],
    ];

    $now = date('Y-m-d H:i:s');
    foreach ($catalog as $category_name => $criteria) {
        $categories_id = plugin_formule_seed_category($category_name);
        $ranking       = 0;
        foreach ($criteria as $code => $name) {
            $ranking++;
            if (countElementsInTable('glpi_plugin_formule_criterions', ['OR' => ['code' => $code, 'name' => $name]]) > 0) {
                continue;
            }
            $DB->insert('glpi_plugin_formule_criterions', [
                'code'                                  => $code,
                'name'                                  => $name,
                'plugin_formule_criterioncategories_id' => $categories_id,
                'ranking'                               => $ranking,
                'is_active'                             => 1,
                'date_creation'                         => $now,
                'date_mod'                              => $now,
            ]);
        }
    }

    Config::setConfigurationValues('plugin:formule', ['criteria_seeded' => '1']);
}

/**
 * Identifiant d'une catégorie du catalogue, créée à la fin de la liste si elle n'existe pas.
 */
function plugin_formule_seed_category(string $name): int
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_formule_criterioncategories', 'WHERE' => ['name' => $name], 'LIMIT' => 1]) as $row) {
        return (int) $row['id'];
    }

    $DB->insert('glpi_plugin_formule_criterioncategories', [
        'name'          => $name,
        'ranking'       => countElementsInTable('glpi_plugin_formule_criterioncategories') + 1,
        'date_creation' => date('Y-m-d H:i:s'),
        'date_mod'      => date('Y-m-d H:i:s'),
    ]);
    return (int) $DB->insertId();
}

/**
 * Les 5 formules de l'Excel commercial, qui fait foi sur l'ancienne application de ticketing.
 *
 *  - comment  : description du type de contrat (positionnement, clients, périmètre,
 *               horaires, délai de prise en charge), sur le modèle de BRONZE dans l'application ;
 *  - criteria : codes des critères inclus (catalogue de plugin_formule_seed_criteria()) ;
 *  - aliases  : anciens noms du même type, renommés (FREE dans l'application = STARTER) ;
 *  - coverage : couverture de départ de son SLA (8x5 ou 24x7).
 *
 * @return array<string, array{comment: string, criteria: list<string>, coverage: string, aliases?: list<string>}>
 */
function plugin_formule_excel_formulas(): array
{
    return [
        'STARTER' => [
            'aliases'  => ['FREE'],
            'coverage' => '8x5',
            'comment'  => 'Formule Starter — Garantie SAV pour tout client avec support incidents en 8x5 et SLA 4h.',
            'criteria' => ['support_n1_n2', 'support_n3_expert'],
        ],
        'BRONZE' => [
            'coverage' => '8x5',
            'comment'  => 'Formule Bronze — Assistance essentielle pour PME non critique avec support incidents en 8x5 et SLA J+1.',
            'criteria' => ['support_n1_n2', 'reporting_trimestriel', 'gestion_vulnerabilites', 'gestion_spares'],
        ],
        'SILVER' => [
            'coverage' => '8x5',
            'comment'  => 'Formule Silver — Assistance opérationnelle pour PME structurées avec support et supervision en 8x5 et SLA 4h.',
            'criteria' => [
                'support_n1_n2', 'support_n3_expert', 'supervision_disponibilite', 'changements_mineurs',
                'reporting_trimestriel', 'gestion_vulnerabilites', 'gestion_spares',
            ],
        ],
        'GOLD' => [
            'coverage' => '24x7',
            'comment'  => 'Formule Gold — Assistance avancée sécurité pour SI critiques avec support et sécurité en 24x7 et SLA 2h.',
            'criteria' => [
                'support_n1_n2', 'support_n3_expert', 'supervision_disponibilite', 'supervision_performance',
                'analyse_logs', 'detection_incidents_basique', 'reponse_incidents_guidee', 'changements_standards',
                'revue_firewall_periodique', 'durcissement_recommande', 'reporting_mensuel_comite',
                'conformite_partiel', 'gestion_vulnerabilites', 'gestion_spares',
            ],
        ],
        'PLATINUM' => [
            'coverage' => '24x7',
            'comment'  => 'Formule Platinum — MSSP / Critique pour banques, telcos et infrastructures critiques avec Managed Security Services en 24x7 et SLA 1h.',
            'criteria' => [
                'support_n1_n2', 'support_n3_expert', 'supervision_disponibilite', 'supervision_performance',
                'analyse_logs_soc', 'detection_incidents_avancee', 'reponse_incidents_active', 'changements_illimites',
                'revue_firewall_trimestrielle', 'durcissement_proactif', 'reporting_mensuel_comite',
                'comite_pilotage', 'conformite_iso_pci_audit', 'gestion_vulnerabilites',
            ],
        ],
    ];
}

/**
 * Aligne le catalogue et les formules sur l'Excel, une seule fois (marqueur « excel_formulas_applied ») :
 * une formule modifiée ensuite dans GLPI n'est pas réécrite à la mise à jour suivante.
 */
function plugin_formule_apply_excel(): void
{
    if ((string) Config::getConfigurationValue('plugin:formule', 'excel_formulas_applied') === '1') {
        return;
    }

    // GOLD : analyse simple ; PLATINUM garde la version corrélée SOC.
    plugin_formule_insert_criterion_before('analyse_logs', 'Analyse logs sécurité', 'analyse_logs_soc', 'Sécurité, SOC & Incidents');

    foreach (plugin_formule_excel_formulas() as $name => $definition) {
        plugin_formule_apply_excel_formula($name, $definition);
    }

    Config::setConfigurationValues('plugin:formule', ['excel_formulas_applied' => '1']);
}

/**
 * Ajoute un critère juste avant un autre de la même catégorie (en tête de la catégorie
 * si l'autre n'existe plus). Rien n'est fait si le critère existe déjà (même code ou même nom).
 */
function plugin_formule_insert_criterion_before(string $code, string $name, string $before_code, string $category_name): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $table = 'glpi_plugin_formule_criterions';
    if (countElementsInTable($table, ['OR' => ['code' => $code, 'name' => $name]]) > 0) {
        return;
    }

    $categories_id = 0;
    $ranking       = 1;
    foreach ($DB->request(['FROM' => $table, 'WHERE' => ['code' => $before_code], 'LIMIT' => 1]) as $row) {
        $categories_id = (int) $row['plugin_formule_criterioncategories_id'];
        $ranking       = (int) $row['ranking'];
    }
    if ($categories_id <= 0) {
        $categories_id = plugin_formule_seed_category($category_name);
        $ranking       = 1;
    }

    // Décale d'un rang les critères placés après.
    foreach (
        $DB->request([
            'SELECT' => ['id', 'ranking'],
            'FROM'   => $table,
            'WHERE'  => [
                'plugin_formule_criterioncategories_id' => $categories_id,
                'ranking'                               => ['>=', $ranking],
            ],
        ]) as $row
    ) {
        $DB->update($table, ['ranking' => (int) $row['ranking'] + 1], ['id' => (int) $row['id']]);
    }

    $now = date('Y-m-d H:i:s');
    $DB->insert($table, [
        'code'                                  => $code,
        'name'                                  => $name,
        'plugin_formule_criterioncategories_id' => $categories_id,
        'ranking'                               => $ranking,
        'is_active'                             => 1,
        'date_creation'                         => $now,
        'date_mod'                              => $now,
    ]);
}

/**
 * Crée ou réaligne une formule de l'Excel.
 *
 *  - Type de contrat : retrouvé sous son nom ou un ancien nom (puis renommé), sinon créé ;
 *    sa description est remplacée par celle de l'Excel.
 *  - Formule : créée sans SLM (à choisir dans l'onglet Formule), forfait illimité, active.
 *    Une formule existante garde son SLM, son forfait et son état actif.
 *  - Critères inclus : remplacés par ceux de l'Excel (critères actifs du catalogue ;
 *    un code absent du catalogue est ignoré).
 *  - Contrats de ce type : suppléments et exclusions remis en cohérence (héritage en direct).
 *
 * @param array{comment: string, criteria: list<string>, aliases?: list<string>} $definition
 */
function plugin_formule_apply_excel_formula(string $name, array $definition): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $types_id = 0;
    foreach (array_merge([$name], $definition['aliases'] ?? []) as $candidate) {
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => ContractType::getTable(), 'WHERE' => ['name' => $candidate], 'ORDER' => 'id', 'LIMIT' => 1]) as $row) {
            $types_id = (int) $row['id'];
            break 2;
        }
    }

    $type = new ContractType();
    if ($types_id > 0) {
        $type->update(['id' => $types_id, 'name' => $name, 'comment' => $definition['comment']]);
    } else {
        $types_id = (int) $type->add(['name' => $name, 'comment' => $definition['comment']]);
        if ($types_id <= 0) {
            return;
        }
    }

    $criteria = [];
    foreach (
        $DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_plugin_formule_criterions',
            'WHERE'  => ['code' => $definition['criteria'], 'is_active' => 1],
        ]) as $row
    ) {
        $criteria[] = (int) $row['id'];
    }

    $formulas_id = 0;
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_formule_formulas', 'WHERE' => ['contracttypes_id' => $types_id], 'LIMIT' => 1]) as $row) {
        $formulas_id = (int) $row['id'];
    }
    if ($formulas_id <= 0) {
        $now = date('Y-m-d H:i:s');
        $DB->insert('glpi_plugin_formule_formulas', [
            'contracttypes_id' => $types_id,
            'slms_id'          => 0,
            'ticket_quota'     => null,
            'is_active'        => 1,
            'date_creation'    => $now,
            'date_mod'         => $now,
        ]);
        $formulas_id = (int) $DB->insertId();
    }

    $DB->delete('glpi_plugin_formule_formulas_criterions', ['plugin_formule_formulas_id' => $formulas_id]);
    foreach ($criteria as $criterions_id) {
        $DB->insert('glpi_plugin_formule_formulas_criterions', [
            'plugin_formule_formulas_id'   => $formulas_id,
            'plugin_formule_criterions_id' => $criterions_id,
        ]);
    }

    ContractOffer::normalizeForContractType($types_id);
}

/**
 * Un SLA GLPI (SLM) par formule de l'Excel encore sans SLA, nommé comme elle :
 * couverture de l'Excel (8x5 du lundi au vendredi, 08:00–17:00, ou 24x7) et grille P1–P4
 * de l'application ; SLA « Temps de prise en charge » / « Temps de résolution » et règles
 * métier créés. Une formule déjà reliée à un SLA le garde tel quel : son onglet
 * « Objectifs SLA » crée SLA et règles au premier enregistrement.
 */
function plugin_formule_apply_sla_objectives(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (plugin_formule_excel_formulas() as $name => $definition) {
        $type = $DB->request([
            'SELECT' => 'id',
            'FROM'   => ContractType::getTable(),
            'WHERE'  => ['name' => $name],
            'ORDER'  => 'id',
            'LIMIT'  => 1,
        ])->current();
        $formula = $type ? Formula::getForContractType((int) $type['id']) : null;
        if ($formula === null || (int) $formula['slms_id'] > 0) {
            continue;
        }

        // SLA du même nom déjà créé à la main : repris.
        $existing = $DB->request([
            'SELECT' => 'id',
            'FROM'   => SLM::getTable(),
            'WHERE'  => ['name' => $name],
            'ORDER'  => 'id',
            'LIMIT'  => 1,
        ])->current();
        $slm = new SLM();
        $slms_id = $existing
            ? (int) $existing['id']
            : (int) $slm->add([
                'name'         => $name,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'calendars_id' => 0,
                'comment'      => sprintf('SLA de la formule %s : délais réglés dans l\'onglet « Objectifs SLA ».', $name),
            ]);
        if ($slms_id <= 0 || !$slm->getFromDB($slms_id)) {
            continue;
        }

        (new Formula())->update(['id' => (int) $formula['id'], 'slms_id' => $slms_id]);

        // Un SLA repris qui a déjà ses propres délais n'est pas réécrit.
        if (countElementsInTable(SLA::getTable(), ['slms_id' => $slms_id]) === 0) {
            SlaObjective::initialize($slm, $definition['coverage']);
        }
    }

    // Règles générées remises d'aplomb à chaque mise à jour du plugin (noms, SLA, formules supprimées).
    foreach ($DB->request(['SELECT' => 'contracttypes_id', 'FROM' => 'glpi_plugin_formule_formulas']) as $row) {
        SlaObjective::syncRulesForFormula((int) $row['contracttypes_id']);
    }
    foreach ($DB->request(['SELECT' => 'contracttypes_id', 'FROM' => 'glpi_plugin_formule_slarules', 'DISTINCT' => true]) as $row) {
        SlaObjective::syncRulesForFormula((int) $row['contracttypes_id']);
    }
}

/**
 * « Niveau(x) de service(s) » devient « SLA » dans GLPI, sans toucher au cœur :
 * traduction locale (dossier _locales/core_formule), retirée à la désinstallation.
 */
function plugin_formule_install_labels(): void
{
    $dir = GLPI_LOCAL_I18N_DIR . '/core_formule';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        trigger_error(sprintf('Formules : dossier %s impossible à créer, « Niveaux de services » garde son nom.', $dir), E_USER_WARNING);
        return;
    }

    $labels = [
        // Pluriel : trois formes en français dans GLPI.
        'Service level'  => ['SLA', 'SLA', 'SLA'],
        'Service levels' => 'SLA',
    ];
    $content = "<?php\n\n// Créé par le plugin Formules (supprimé à sa désinstallation).\nreturn " . var_export($labels, true) . ";\n";
    if (@file_put_contents($dir . '/fr_FR.php', $content) === false) {
        trigger_error(sprintf('Formules : écriture impossible dans %s.', $dir), E_USER_WARNING);
        return;
    }
    (new CacheManager())->getTranslationsCacheInstance()->clear();
}

function plugin_formule_uninstall_labels(): void
{
    $dir = GLPI_LOCAL_I18N_DIR . '/core_formule';
    if (is_file($dir . '/fr_FR.php')) {
        @unlink($dir . '/fr_FR.php');
    }
    if (is_dir($dir)) {
        @rmdir($dir);
    }
    (new CacheManager())->getTranslationsCacheInstance()->clear();
}

/**
 * Liste des SLA : colonnes Nom et Couverture (affichage par défaut, si aucun n'est encore réglé).
 */
function plugin_formule_install_display_preferences(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    if (countElementsInTable('glpi_displaypreferences', ['itemtype' => 'SLM', 'users_id' => 0]) > 0) {
        return;
    }
    $DB->insert('glpi_displaypreferences', [
        'itemtype'  => 'SLM',
        'num'       => SlmCoverage::SEARCH_OPTION,
        'rank'      => 1,
        'users_id'  => 0,
        'interface' => 'central',
    ]);
}

/**
 * Colonne ajoutée à la vue par défaut de la liste des contrats, une seule fois : la retirer
 * ensuite dans GLPI est respecté à la mise à jour suivante. Les vues personnelles ne changent pas.
 */
function plugin_formule_install_contract_column(int $option): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $marker = 'contract_column_' . $option;
    if ((string) Config::getConfigurationValue('plugin:formule', $marker) === '1') {
        return;
    }
    $view = ['itemtype' => 'Contract', 'users_id' => 0, 'interface' => 'central'];
    if (countElementsInTable('glpi_displaypreferences', $view + ['num' => $option]) === 0) {
        $last = $DB->request(['SELECT' => ['MAX' => 'rank AS last'], 'FROM' => 'glpi_displaypreferences', 'WHERE' => $view])->current();
        $DB->insert('glpi_displaypreferences', $view + ['num' => $option, 'rank' => (int) ($last['last'] ?? 0) + 1]);
    }
    Config::setConfigurationValues('plugin:formule', [$marker => '1']);
}

/**
 * Vues de la liste des contrats, personnelles comprises : l'ancienne colonne « Statut », choisie à
 * la main (option 31 de GLPI), laisse sa place au statut calculé.
 */
function plugin_formule_replace_contract_status_column(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => ['itemtype' => 'Contract', 'num' => 31]]) as $row) {
        $view = ['itemtype' => 'Contract', 'users_id' => $row['users_id'], 'interface' => $row['interface'], 'num' => ContractInfo::SEARCH_STATUS];
        if (countElementsInTable('glpi_displaypreferences', $view) > 0) {
            $DB->delete('glpi_displaypreferences', ['id' => $row['id']]);
        } else {
            $DB->update('glpi_displaypreferences', ['num' => ContractInfo::SEARCH_STATUS], ['id' => $row['id']]);
        }
    }
}

/**
 * Vues de la liste des contrats, personnelles comprises : colonne « Coût - Coût total » (option 11,
 * affichée par défaut par GLPI) retirée, une seule fois : la remettre dans GLPI est respecté à la
 * mise à jour suivante. Les coûts enregistrés et le critère de recherche ne changent pas.
 */
function plugin_formule_remove_contract_cost_column(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $marker = 'contract_column_11_removed';
    if ((string) Config::getConfigurationValue('plugin:formule', $marker) === '1') {
        return;
    }
    $DB->delete('glpi_displaypreferences', ['itemtype' => 'Contract', 'num' => 11]);
    Config::setConfigurationValues('plugin:formule', [$marker => '1']);
}

/**
 * 0.10.1 : l'activité (Support N2 ou N3) et ses champs (options 31512 à 31519) n'existent plus. Leurs
 * colonnes quittent les vues de la liste des contrats, personnelles comprises.
 */
function plugin_formule_remove_contract_activity_columns(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $DB->delete('glpi_displaypreferences', ['itemtype' => 'Contract', 'num' => range(31512, 31519)]);
}

/**
 * 0.10.0 : un contrat suit le forfait de tickets de sa formule. Il en avait reçu une copie à sa
 * création : elle est retirée, une seule fois, si elle vaut encore celui de la formule. Un autre
 * nombre est un forfait propre au contrat : il reste.
 */
function plugin_formule_inherit_ticket_quotas(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $marker = 'ticket_quota_inherited';
    if ((string) Config::getConfigurationValue('plugin:formule', $marker) === '1') {
        return;
    }
    foreach ($DB->request(['FROM' => 'glpi_plugin_formule_formulas', 'WHERE' => ['NOT' => ['ticket_quota' => null]]]) as $formula) {
        $DB->update('glpi_plugin_formule_contractoffers', ['ticket_quota' => null], [
            'ticket_quota' => (int) $formula['ticket_quota'],
            'contracts_id' => new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => 'glpi_contracts',
                'WHERE'  => ['contracttypes_id' => (int) $formula['contracttypes_id']],
            ]),
        ]);
    }
    Config::setConfigurationValues('plugin:formule', [$marker => '1']);
}

/**
 * Désinstallation : tables, configuration, tâche planifiée, journaux.
 */
function plugin_formule_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    // Règles métier générées : leur critère « Formule du contrat » disparaît avec le plugin.
    if ($DB->tableExists('glpi_plugin_formule_slarules')) {
        foreach ($DB->request(['SELECT' => 'rules_id', 'FROM' => 'glpi_plugin_formule_slarules']) as $row) {
            (new RuleTicket())->delete(['id' => (int) $row['rules_id']], true);
        }
    }

    foreach (array_reverse(array_keys(plugin_formule_tables())) as $table) {
        $DB->dropTable($table, true);
    }

    // SLA, SLA GLPI (TTO/TTR) et calendriers restent : ce sont des objets GLPI natifs.
    plugin_formule_uninstall_labels();
    plugin_formule_uninstall_notifications();
    $DB->delete('glpi_displaypreferences', ['itemtype' => 'SLM', 'num' => SlmCoverage::SEARCH_OPTION]);
    $DB->delete('glpi_displaypreferences', ['itemtype' => 'Contract', ['num' => ['>', 31500]], ['num' => ['<', 31600]]]);
    $DB->delete('glpi_configs', ['context' => 'plugin:formule', 'name' => ['LIKE', 'contract\\_column\\_%']]);

    // Les types de contrat créés depuis l'Excel restent : ce sont des objets GLPI natifs.
    Config::deleteConfigurationValues('plugin:formule', ['license_alert_months', 'criteria_seeded', 'excel_formulas_applied']);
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

/**
 * Hook « redefine_menus » : « Types de contrats », que menu_toadd ajoute en fin de
 * section Gestion, est remonté juste après « Contrats ». Sans l'une des deux entrées
 * (droit manquant, entrée masquée), le menu est rendu tel quel.
 *
 * @param mixed $menu
 *
 * @return mixed
 */
function plugin_formule_redefine_menus($menu)
{
    $content = is_array($menu) ? ($menu['management']['content'] ?? null) : null;
    if (!is_array($content) || !isset($content['contract'], $content['contracttype'])) {
        return $menu;
    }

    $ordered = [];
    foreach ($content as $key => $entry) {
        if ($key === 'contracttype') {
            continue;
        }
        $ordered[$key] = $entry;
        if ($key === 'contract') {
            $ordered['contracttype'] = $content['contracttype'];
        }
    }
    $menu['management']['content'] = $ordered;

    return $menu;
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
    return [Coverage::RULE_CRITERION => TicketSla::contractTypeForRules($input)];
}

// -------------------------------------------------------------------------
// Hooks d'objets (déclarés dans setup.php)
// -------------------------------------------------------------------------

function plugin_formule_contract_pre_add(Contract $contract): void
{
    ContractInfo::preAddContract($contract);
    ContractOffer::preAddContract($contract);
}

function plugin_formule_contract_pre_update(Contract $contract): void
{
    ContractOffer::preUpdateContract($contract);
    ContractInfo::preUpdateContract($contract);
}

function plugin_formule_contract_add(Contract $contract): void
{
    ContractOffer::initForContract($contract);
    ContractInfo::afterAddContract($contract);
    ContractAlert::schedule($contract->fields);
}

function plugin_formule_contract_update(Contract $contract): void
{
    ContractOffer::afterUpdateContract($contract);
    ContractAlert::schedule($contract->fields);
    ContractEngineer::syncTickets($contract->getID());
}

function plugin_formule_contract_purge(Contract $contract): void
{
    ContractInfo::purgeContract($contract);
    ContractAlert::purgeContract($contract);
    ContractEngineer::purgeContract($contract);
}

function plugin_formule_user_purge(User $user): void
{
    ContractEngineer::purgeUser($user);
}

function plugin_formule_entity_purge(Entity $entity): void
{
    ContractAlertSetting::purgeEntity($entity);
}

/**
 * Hook « post_item_form » (une seule fonction par plugin) : justification d'escalade d'un ticket,
 * ingénieur d'un nouveau ticket, suivi d'un contrat.
 *
 * @param mixed $params ['item' => objet affiché, 'options' => options de la fiche]
 */
function plugin_formule_post_item_form($params): void
{
    if (is_array($params)) {
        Coverage::showEscalationField($params);
        ContractEngineer::showInTicketForm($params);
        ContractInfo::showInContractForm($params);
    }
}

function plugin_formule_ticket_pre_add(Ticket $ticket): void
{
    Coverage::preAddTicket($ticket);
    TicketQuota::preAddTicket($ticket);
    ContractEngineer::beforeAddTicket($ticket);
}

function plugin_formule_ticket_pre_update(Ticket $ticket): void
{
    Coverage::preUpdateTicket($ticket);
}

function plugin_formule_ticket_add(Ticket $ticket): void
{
    Coverage::afterAddTicket($ticket);
    ContractEngineer::afterAddTicket($ticket);
    TicketQuota::afterAddTicket($ticket);
}

function plugin_formule_ticket_update(Ticket $ticket): void
{
    Coverage::afterUpdateTicket($ticket);
}

function plugin_formule_item_ticket_add(Item_Ticket $link): void
{
    ItemContract::afterItemLinked($link);
}

function plugin_formule_ticket_contract_add(Ticket_Contract $link): void
{
    // Les délais d'abord : l'ingénieur prévenu ensuite reçoit les bonnes échéances.
    TicketSla::afterContractLinked($link);
    ContractEngineer::afterContractLinked($link);
}

function plugin_formule_ticket_contract_purge(Ticket_Contract $link): void
{
    TicketSla::afterContractUnlinked($link);
    ContractEngineer::afterContractUnlinked($link);
}

// -------------------------------------------------------------------------
// SLA (SLM) : onglet « Objectifs SLA », colonne « Couverture »
// -------------------------------------------------------------------------

/**
 * Colonnes et filtres : « Couverture » de la liste des SLA, statut de la liste des contrats.
 *
 * @return array<int, array<string, mixed>>
 */
function plugin_formule_getAddSearchOptionsNew($itemtype): array
{
    if (!Plugin::isPluginActive('formule')) {
        return [];
    }
    return match ($itemtype) {
        'SLM'      => SlmCoverage::getSearchOptionsForSlm(),
        'Contract' => ContractInfo::getSearchOptionsForContract(),
        default    => [],
    };
}

/**
 * Hook « addWhere » : critère sur une colonne calculée du plugin.
 *
 * @param string $link
 * @param mixed  $nott
 * @param string $itemtype
 * @param mixed  $ID         option de recherche
 * @param mixed  $val
 * @param string $searchtype
 */
function plugin_formule_addWhere($link, $nott, $itemtype, $ID, $val, $searchtype = 'contains'): string
{
    return $itemtype === 'Contract'
        ? ContractInfo::getSearchCriterion((int) $ID, $val, (string) $searchtype, (bool) $nott)
        : '';
}

function plugin_formule_slm_purge(SLM $slm): void
{
    SlaObjective::cleanForSlm($slm);
}

function plugin_formule_contracttype_purge(ContractType $type): void
{
    SlaObjective::syncRulesForFormula($type->getID());
}

/**
 * Type de contrat, donc formule : commun à tous les clients. Un compte client peut le lire, jamais
 * le modifier ni le supprimer, quels que soient les droits de son profil.
 */
function plugin_formule_contracttype_can(ContractType $type): void
{
    if ($type->right !== READ && ClientAccount::isClient()) {
        // Valeur différente du droit demandé : GLPI refuse.
        $type->right = 0;
    }
}

/**
 * Compte client : pas de création non plus (GLPI n'appelle pas « item_can » pour une création).
 */
function plugin_formule_contracttype_pre_add(ContractType $type): void
{
    if (ClientAccount::isClient()) {
        $type->input = false;
    }
}

/**
 * Formule renommée : ses règles « SLA <formule> – P<n> » aussi.
 */
function plugin_formule_contracttype_update(ContractType $type): void
{
    if (in_array('name', $type->updates ?? [], true)) {
        SlaObjective::syncRulesForFormula($type->getID());
    }
}
