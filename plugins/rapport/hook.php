<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation, mise à jour et désinstallation.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

// Les classes du plugin ne sont pas forcément chargeables pendant l'installation :
// le nom du droit et le bit « Valider » sont repris ici en dur (cf. Report).
defined('PLUGIN_RAPPORT_RIGHTNAME') || define('PLUGIN_RAPPORT_RIGHTNAME', 'plugin_rapport_report');
defined('PLUGIN_RAPPORT_RIGHT_VALIDATE') || define('PLUGIN_RAPPORT_RIGHT_VALIDATE', 1024);

/**
 * Tables du plugin (ordre de création ; suppression dans l'ordre inverse).
 *
 * @return array<string, string> nom de table => définition des colonnes
 */
function plugin_rapport_tables(): array
{
    return [
        // Catégories de cause (liste administrable : Configuration > Intitulés).
        'glpi_plugin_rapport_causecategories' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`)",

        // Contrôles types proposés d'office dans un rapport préventif.
        'glpi_plugin_rapport_controltemplates' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `ranking` int NOT NULL DEFAULT '0',
            `is_active` tinyint NOT NULL DEFAULT '1',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `ranking` (`ranking`)",

        // Rapports (les trois types partagent la même table et le même circuit).
        'glpi_plugin_rapport_reports' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `entities_id` int {SIGN} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `name` varchar(255) DEFAULT NULL,
            `type` varchar(20) NOT NULL DEFAULT 'curatif',
            `status` int NOT NULL DEFAULT '1',
            `tickets_id` int {SIGN} NOT NULL DEFAULT '0',
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `date_begin` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            `users_id_validator` int {SIGN} NOT NULL DEFAULT '0',
            `date_submit` timestamp NULL DEFAULT NULL,
            `date_validation` timestamp NULL DEFAULT NULL,
            `rejection_comment` text,
            `date_sent` timestamp NULL DEFAULT NULL,
            `sent_to` varchar(255) DEFAULT NULL,
            `users_id_sender` int {SIGN} NOT NULL DEFAULT '0',
            `ack_token` varchar(64) DEFAULT NULL,
            `date_received` timestamp NULL DEFAULT NULL,
            `received_by` varchar(255) DEFAULT NULL,
            `description` longtext,
            `chronology` longtext,
            `impact` longtext,
            `plugin_rapport_causecategories_id` int {SIGN} NOT NULL DEFAULT '0',
            `cause` longtext,
            `solution` longtext,
            `tests` longtext,
            `follow_up_actions` longtext,
            `interruption_minutes` int NOT NULL DEFAULT '0',
            `fix_status` int NOT NULL DEFAULT '0',
            `sla_tto_respected` tinyint DEFAULT NULL,
            `sla_ttr_respected` tinyint DEFAULT NULL,
            `conclusion` longtext,
            `action_plan` longtext,
            `frozen_content` longtext,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `ack_token` (`ack_token`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `type` (`type`),
            KEY `status` (`status`),
            KEY `tickets_id` (`tickets_id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `users_id` (`users_id`),
            KEY `users_id_validator` (`users_id_validator`),
            KEY `users_id_sender` (`users_id_sender`),
            KEY `plugin_rapport_causecategories_id` (`plugin_rapport_causecategories_id`),
            KEY `date_begin` (`date_begin`),
            KEY `date_mod` (`date_mod`),
            KEY `date_creation` (`date_creation`)",

        // Résultat de chaque contrôle d'un rapport préventif.
        'glpi_plugin_rapport_controls' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `plugin_rapport_reports_id` int {SIGN} NOT NULL DEFAULT '0',
            `plugin_rapport_controltemplates_id` int {SIGN} NOT NULL DEFAULT '0',
            `name` varchar(255) DEFAULT NULL,
            `result` int NOT NULL DEFAULT '0',
            `comment` text,
            `ranking` int NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            KEY `plugin_rapport_reports_id` (`plugin_rapport_reports_id`),
            KEY `plugin_rapport_controltemplates_id` (`plugin_rapport_controltemplates_id`),
            KEY `result` (`result`)",

        // Équipements du contrat passés en revue lors d'une visite préventive.
        'glpi_plugin_rapport_equipments' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `plugin_rapport_reports_id` int {SIGN} NOT NULL DEFAULT '0',
            `itemtype` varchar(100) NOT NULL DEFAULT '',
            `items_id` int {SIGN} NOT NULL DEFAULT '0',
            `name` varchar(255) DEFAULT NULL,
            `serial` varchar(255) DEFAULT NULL,
            `result` int NOT NULL DEFAULT '0',
            `comment` text,
            PRIMARY KEY (`id`),
            KEY `plugin_rapport_reports_id` (`plugin_rapport_reports_id`),
            KEY `item` (`itemtype`,`items_id`),
            KEY `result` (`result`)",

        // Recommandations (préventif) avec leur priorité.
        'glpi_plugin_rapport_recommendations' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `plugin_rapport_reports_id` int {SIGN} NOT NULL DEFAULT '0',
            `content` text,
            `priority` int NOT NULL DEFAULT '2',
            PRIMARY KEY (`id`),
            KEY `plugin_rapport_reports_id` (`plugin_rapport_reports_id`),
            KEY `priority` (`priority`)",
    ];
}

/**
 * Installation et mise à jour (même fonction).
 */
function plugin_rapport_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    foreach (plugin_rapport_tables() as $table => $columns) {
        if ($DB->tableExists($table)) {
            continue;
        }
        $columns = str_replace('{SIGN}', $sign, $columns);
        $DB->doQuery(
            "CREATE TABLE `$table` ($columns)
             ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC"
        );
    }

    plugin_rapport_seed();

    // Droit « plugin_rapport_report » : ajouté à tous les profils (vide),
    // complet pour le profil Super-Admin et pour le profil en cours.
    // (contrainte UNIQUE profiles_id + name : ne l'ajouter qu'à la première installation)
    if (countElementsInTable('glpi_profilerights', ['name' => PLUGIN_RAPPORT_RIGHTNAME]) === 0) {
        ProfileRight::addProfileRights([PLUGIN_RAPPORT_RIGHTNAME]);
    }
    $full = ALLSTANDARDRIGHT | PLUGIN_RAPPORT_RIGHT_VALIDATE;
    $profiles = [4];
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $profiles[] = (int) $_SESSION['glpiactiveprofile']['id'];
    }
    foreach (array_unique($profiles) as $profiles_id) {
        ProfileRight::updateProfileRights($profiles_id, [PLUGIN_RAPPORT_RIGHTNAME => $full]);
    }
    if (isset($_SESSION['glpiactiveprofile'])) {
        $_SESSION['glpiactiveprofile'][PLUGIN_RAPPORT_RIGHTNAME] = $full;
    }

    return true;
}

/**
 * Données initiales, insérées seulement si les listes sont vides
 * (une mise à jour ne touche pas aux listes déjà personnalisées).
 */
function plugin_rapport_seed(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $now = date('Y-m-d H:i:s');

    if (countElementsInTable('glpi_plugin_rapport_causecategories') === 0) {
        $causes = [
            'Matériel',
            'Logiciel / système',
            'Réseau / télécom',
            'Électrique / environnement',
            'Configuration',
            'Erreur humaine',
            'Fournisseur / tiers',
            'Sécurité',
            'Cause inconnue',
        ];
        foreach ($causes as $name) {
            $DB->insert('glpi_plugin_rapport_causecategories', [
                'name'          => $name,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
        }
    }

    if (countElementsInTable('glpi_plugin_rapport_controltemplates') === 0) {
        // 23 contrôles types : à remplacer par la liste officielle Aptitude
        // (Configuration > Intitulés > Rapports - Contrôles types).
        $controls = [
            'État physique et propreté des équipements',
            'Température et ventilation (salle, baie)',
            'Alimentation électrique et onduleur (autonomie, alarmes)',
            'Voyants et alarmes matérielles',
            'Journaux système et événements critiques',
            'Espace disque et volumétrie',
            'Charge processeur et mémoire',
            'État des disques et du RAID',
            'Sauvegardes : exécution et réussite',
            'Test de restauration',
            'Mises à jour système et correctifs de sécurité',
            'Firmwares et pilotes',
            'Antivirus / EDR : signatures et alertes',
            'Licences et échéances de support',
            'Comptes et droits d\'accès',
            'Comptes à privilèges et mots de passe',
            'Pare-feu : règles et journaux',
            'Connectivité et redondance des liens',
            'Équipements réseau : erreurs et saturation',
            'Supervision : sondes et alertes actives',
            'Certificats et dates d\'expiration',
            'Synchronisation horaire (NTP)',
            'Documentation et inventaire à jour',
        ];
        foreach ($controls as $rank => $name) {
            $DB->insert('glpi_plugin_rapport_controltemplates', [
                'name'          => $name,
                'ranking'       => $rank + 1,
                'is_active'     => 1,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
        }
    }
}

/**
 * Désinstallation : suppression des tables, des droits et des journaux.
 */
function plugin_rapport_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (array_reverse(array_keys(plugin_rapport_tables())) as $table) {
        $DB->dropTable($table, true);
    }

    ProfileRight::deleteProfileRights([PLUGIN_RAPPORT_RIGHTNAME]);

    $DB->delete('glpi_logs', ['itemtype' => ['LIKE', 'GlpiPlugin\\\\Rapport\\\\%']]);
    $DB->delete('glpi_displaypreferences', ['itemtype' => ['LIKE', 'GlpiPlugin\\\\Rapport\\\\%']]);

    return true;
}

/**
 * Listes administrables du plugin (Configuration > Intitulés > Rapport).
 *
 * @return array<class-string, string>
 */
function plugin_rapport_getDropdown(): array
{
    if (!Plugin::isPluginActive('rapport')) {
        return [];
    }
    return [
        \GlpiPlugin\Rapport\CauseCategory::class   => \GlpiPlugin\Rapport\CauseCategory::getTypeName(2),
        \GlpiPlugin\Rapport\ControlTemplate::class => \GlpiPlugin\Rapport\ControlTemplate::getTypeName(2),
    ];
}
