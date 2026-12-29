<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation, mise à jour (dont la migration 1.x → 2.x) et désinstallation.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\DBAL\QuerySubQuery;
use GlpiPlugin\Rapport\NotificationTargetReport;
use GlpiPlugin\Rapport\Report;

// Repris en dur : ces valeurs servent aussi quand le plugin est inactif.
defined('PLUGIN_RAPPORT_RIGHTNAME') || define('PLUGIN_RAPPORT_RIGHTNAME', 'plugin_rapport_report');
defined('PLUGIN_RAPPORT_COMEX_RIGHTNAME') || define('PLUGIN_RAPPORT_COMEX_RIGHTNAME', 'plugin_rapport_comex');

/**
 * Tables du plugin (ordre de création ; suppression dans l'ordre inverse).
 *
 * @return array<string, string> nom de table => définition des colonnes
 */
function plugin_rapport_tables(): array
{
    return [
        // Catégories de cause (Configuration > Intitulés).
        'glpi_plugin_rapport_causecategories' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`)",

        // Contrôles standard proposés dans chaque nouveau préventif.
        'glpi_plugin_rapport_controltemplates' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `category` varchar(30) NOT NULL DEFAULT '',
            `comment` text,
            `ranking` int NOT NULL DEFAULT '0',
            `is_active` tinyint NOT NULL DEFAULT '1',
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `ranking` (`ranking`)",

        // Paramètres par entité : code (références), vente directe, marque blanche, adresses.
        'glpi_plugin_rapport_entityconfigs' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `entities_id` int {SIGN} NOT NULL DEFAULT '0',
            `code` varchar(20) NOT NULL DEFAULT '',
            `is_direct_sale` tinyint NOT NULL DEFAULT '0',
            `brand_name` varchar(255) DEFAULT NULL,
            `color` varchar(7) DEFAULT NULL,
            `logo` mediumtext,
            `emails` text,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`)",

        // Compteur de références : un compteur par préfixe (RPT-CUR-HUD-BLAG-2026…).
        'glpi_plugin_rapport_sequences' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `prefix` varchar(100) NOT NULL,
            `last_value` int NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `prefix` (`prefix`)",

        // Rapports : les trois types partagent la table et le circuit.
        // Tout ce que saisit le rédacteur, et le figé de validation, est dans `data` (JSON).
        'glpi_plugin_rapport_reports' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `entities_id` int {SIGN} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `entities_id_esn` int {SIGN} NOT NULL DEFAULT '0',
            `entities_id_client` int {SIGN} NOT NULL DEFAULT '0',
            `reference` varchar(100) DEFAULT NULL,
            `name` varchar(255) DEFAULT NULL,
            `type` varchar(20) NOT NULL DEFAULT 'curatif',
            `status` int NOT NULL DEFAULT '1',
            `tickets_id` int {SIGN} NOT NULL DEFAULT '0',
            `contracts_id` int {SIGN} NOT NULL DEFAULT '0',
            `date_begin` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `data` longtext,
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            `date_submit` timestamp NULL DEFAULT NULL,
            `users_id_validator` int {SIGN} NOT NULL DEFAULT '0',
            `date_validation` timestamp NULL DEFAULT NULL,
            `rejection_comment` text,
            `date_sent` timestamp NULL DEFAULT NULL,
            `sent_to` text,
            `users_id_sender` int {SIGN} NOT NULL DEFAULT '0',
            `ack_token` varchar(64) DEFAULT NULL,
            `date_received` timestamp NULL DEFAULT NULL,
            `received_by` varchar(255) DEFAULT NULL,
            `users_id_ack` int {SIGN} NOT NULL DEFAULT '0',
            `fingerprint` varchar(64) DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `reference` (`reference`),
            UNIQUE KEY `ack_token` (`ack_token`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `entities_id_esn` (`entities_id_esn`),
            KEY `entities_id_client` (`entities_id_client`),
            KEY `type` (`type`),
            KEY `status` (`status`),
            KEY `tickets_id` (`tickets_id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `users_id` (`users_id`),
            KEY `users_id_validator` (`users_id_validator`),
            KEY `users_id_sender` (`users_id_sender`),
            KEY `users_id_ack` (`users_id_ack`),
            KEY `date_begin` (`date_begin`),
            KEY `date_mod` (`date_mod`),
            KEY `date_creation` (`date_creation`)",

        // Signatures électroniques des rapports signés avant la 2.4 (tracé, preuve, empreinte
        // du contenu signé) : plus rien n'y est ajouté.
        'glpi_plugin_rapport_signatures' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `reports_id` int {SIGN} NOT NULL DEFAULT '0',
            `role` varchar(20) NOT NULL DEFAULT '',
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            `recipients_id` int {SIGN} NOT NULL DEFAULT '0',
            `name` varchar(255) NOT NULL DEFAULT '',
            `function` varchar(255) NOT NULL DEFAULT '',
            `email` varchar(255) NOT NULL DEFAULT '',
            `decision` varchar(20) NOT NULL DEFAULT 'approved',
            `comment` text,
            `image` mediumtext,
            `image_source` varchar(20) NOT NULL DEFAULT 'drawn',
            `method` varchar(20) NOT NULL DEFAULT 'session',
            `document_hash` varchar(64) NOT NULL DEFAULT '',
            `ip_address` varchar(100) NOT NULL DEFAULT '',
            `user_agent` varchar(255) NOT NULL DEFAULT '',
            `signed_utc` varchar(20) NOT NULL DEFAULT '',
            `seal` varchar(64) NOT NULL DEFAULT '',
            `is_revoked` tinyint NOT NULL DEFAULT '0',
            `date_revoked` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `reports_id` (`reports_id`),
            KEY `role` (`role`),
            KEY `users_id` (`users_id`),
            KEY `recipients_id` (`recipients_id`),
            KEY `is_revoked` (`is_revoked`),
            KEY `date_creation` (`date_creation`)",

        // Destinataires d'un envoi : un lien personnel (jeton) par destinataire.
        'glpi_plugin_rapport_recipients' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `reports_id` int {SIGN} NOT NULL DEFAULT '0',
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            `email` varchar(255) NOT NULL DEFAULT '',
            `token` varchar(64) NOT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `token` (`token`),
            KEY `reports_id` (`reports_id`),
            KEY `users_id` (`users_id`)",

        // Signatures mémorisées avant la 2.4 : plus utilisées, gardées telles quelles.
        'glpi_plugin_rapport_usersignatures' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `users_id` int {SIGN} NOT NULL DEFAULT '0',
            `image` mediumtext,
            `image_source` varchar(20) NOT NULL DEFAULT 'drawn',
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_id` (`users_id`)",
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

    // Version 1.x : une colonne par champ et des tables de lignes → migration vers `data`.
    $is_v1 = $DB->tableExists('glpi_plugin_rapport_reports')
        && $DB->fieldExists('glpi_plugin_rapport_reports', 'description');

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

    if (!$DB->fieldExists('glpi_plugin_rapport_controltemplates', 'category')) {
        $DB->doQuery("ALTER TABLE `glpi_plugin_rapport_controltemplates` ADD `category` varchar(30) NOT NULL DEFAULT '' AFTER `name`");
    }

    // 2.3 : origine de l'image de signature (tracée ou importée).
    foreach (['glpi_plugin_rapport_signatures', 'glpi_plugin_rapport_usersignatures'] as $table) {
        if (!$DB->fieldExists($table, 'image_source')) {
            $DB->doQuery("ALTER TABLE `$table` ADD `image_source` varchar(20) NOT NULL DEFAULT 'drawn' AFTER `image`");
        }
    }

    if ($is_v1) {
        plugin_rapport_migrate_v1($sign);
    }

    plugin_rapport_seed();
    plugin_rapport_install_notifications();

    // Droit « plugin_rapport_report » : ajouté à tous les profils (vide), complet pour
    // le Super-Admin et pour le profil qui installe.
    if (countElementsInTable('glpi_profilerights', ['name' => PLUGIN_RAPPORT_RIGHTNAME]) === 0) {
        ProfileRight::addProfileRights([PLUGIN_RAPPORT_RIGHTNAME]);
    }
    $full     = ALLSTANDARDRIGHT | Report::VALIDATE | Report::SEND;
    $profiles = [4];
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $profiles[] = (int) $_SESSION['glpiactiveprofile']['id'];
    }
    foreach (array_unique($profiles) as $profiles_id) {
        $current = ProfileRight::getProfileRights($profiles_id, [PLUGIN_RAPPORT_RIGHTNAME]);
        ProfileRight::updateProfileRights($profiles_id, [
            PLUGIN_RAPPORT_RIGHTNAME => ((int) ($current[PLUGIN_RAPPORT_RIGHTNAME] ?? 0)) | $full,
        ]);
    }
    if (isset($_SESSION['glpiactiveprofile'])) {
        $_SESSION['glpiactiveprofile'][PLUGIN_RAPPORT_RIGHTNAME]
            = ((int) ($_SESSION['glpiactiveprofile'][PLUGIN_RAPPORT_RIGHTNAME] ?? 0)) | $full;
    }

    // Droit « plugin_rapport_comex » : ajouté à tous les profils (vide), Lire pour le
    // Super-Admin seulement. À attribuer ensuite au profil « Direction ». Le droit ne
    // suffit pas : il faut aussi une habilitation récursive sur l'entité racine
    // (voir GlpiPlugin\Rapport\Comex::canUse()).
    if (countElementsInTable('glpi_profilerights', ['name' => PLUGIN_RAPPORT_COMEX_RIGHTNAME]) === 0) {
        ProfileRight::addProfileRights([PLUGIN_RAPPORT_COMEX_RIGHTNAME]);
    }
    $super_admin = 4;
    $current     = ProfileRight::getProfileRights($super_admin, [PLUGIN_RAPPORT_COMEX_RIGHTNAME]);
    ProfileRight::updateProfileRights($super_admin, [
        PLUGIN_RAPPORT_COMEX_RIGHTNAME => ((int) ($current[PLUGIN_RAPPORT_COMEX_RIGHTNAME] ?? 0)) | READ,
    ]);
    if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) === $super_admin) {
        $_SESSION['glpiactiveprofile'][PLUGIN_RAPPORT_COMEX_RIGHTNAME]
            = ((int) ($_SESSION['glpiactiveprofile'][PLUGIN_RAPPORT_COMEX_RIGHTNAME] ?? 0)) | READ;
    }
    // Le menu en session ne connaît pas encore la rubrique « Rapports ».
    unset($_SESSION['glpimenu']);

    return true;
}

/**
 * Migration 1.x → 2.x : les colonnes et les lignes (contrôles, équipements,
 * recommandations) sont converties dans le JSON `data`, puis supprimées.
 * Les rapports déjà validés gardent leur statut ; leur figé est reconstruit à
 * partir des données converties, et leur empreinte est calculée.
 */
function plugin_rapport_migrate_v1(string $sign): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $table = 'glpi_plugin_rapport_reports';
    $add   = [
        'entities_id_esn'    => "int $sign NOT NULL DEFAULT '0'",
        'entities_id_client' => "int $sign NOT NULL DEFAULT '0'",
        'reference'          => 'varchar(100) DEFAULT NULL',
        'data'               => 'longtext',
        'users_id_ack'       => "int $sign NOT NULL DEFAULT '0'",
        'fingerprint'        => 'varchar(64) DEFAULT NULL',
    ];
    foreach ($add as $field => $definition) {
        if (!$DB->fieldExists($table, $field)) {
            $DB->doQuery("ALTER TABLE `$table` ADD `$field` $definition");
        }
    }
    $DB->doQuery("ALTER TABLE `$table` MODIFY `sent_to` text");

    // Catégories des contrôles types livrés en 1.x (début du libellé → catégorie).
    $legacy_categories = [
        'Sauvegardes'          => 'backup',
        'Test de restauration' => 'backup',
        'Mises à jour'         => 'updates',
        'Firmwares'            => 'updates',
        'Licences'             => 'updates',
        'Antivirus'            => 'security',
        'Pare-feu'             => 'security',
        'Certificats'          => 'security',
        'Comptes'              => 'accounts',
        'Espace disque'        => 'capacity',
        'État des disques'     => 'capacity',
    ];
    foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controltemplates', 'WHERE' => ['category' => '']]) as $row) {
        $category = 'availability';
        foreach ($legacy_categories as $start => $key) {
            if (str_starts_with((string) $row['name'], $start)) {
                $category = $key;
                break;
            }
        }
        $DB->update('glpi_plugin_rapport_controltemplates', ['category' => $category], ['id' => $row['id']]);
    }
    $template_category = [];
    foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controltemplates']) as $row) {
        $template_category[(int) $row['id']] = (string) $row['category'];
    }

    $result_map   = [1 => 'ok', 2 => 'watch', 3 => 'ko', 4 => 'na'];
    $priority_map = [1 => 'high', 2 => 'medium', 3 => 'low'];
    $lines        = static fn(?string $text): array => array_values(array_filter(
        array_map('trim', preg_split('/\R/u', (string) $text) ?: []),
        static fn($l) => $l !== ''
    ));

    foreach ($DB->request(['FROM' => $table]) as $row) {
        $id   = (int) $row['id'];
        $data = [];
        switch ($row['type']) {
            case 'curatif':
                $cause = (int) $row['plugin_rapport_causecategories_id'] > 0
                    ? (string) Dropdown::getDropdownName('glpi_plugin_rapport_causecategories', (int) $row['plugin_rapport_causecategories_id'], false, true, false)
                    : '';
                $minutes = (int) $row['interruption_minutes'];
                $data    = [
                    'symptoms'          => (string) $row['description'],
                    'degraded_services' => (string) $row['impact'],
                    'interruption'      => $minutes > 0 ? sprintf('%d h %02d', intdiv($minutes, 60), $minutes % 60) : '',
                    'timeline'          => array_map(static fn($l) => ['date' => '', 'time' => '', 'action' => $l], $lines($row['chronology'])),
                    'cause_category'    => $cause,
                    'diag_state'        => trim((string) $row['cause']) !== '' ? 'identified' : '',
                    'diagnosis'         => (string) $row['cause'],
                    'workaround_state'  => (int) $row['fix_status'] === 2 ? 'applied' : '',
                    'fix_state'         => match ((int) $row['fix_status']) {
                        1       => 'applied',
                        2, 3    => 'pending',
                        default => '',
                    },
                    'fix'               => (string) $row['solution'],
                    'tests'             => array_map(static fn($l) => ['test' => $l, 'result' => ''], $lines($row['tests'])),
                    'followups'         => array_map(static fn($l) => ['action' => $l, 'owner' => '', 'due' => '', 'ticket' => ''], $lines($row['follow_up_actions'])),
                ];
                break;

            case 'preventif':
                $equipments = [];
                if ($DB->tableExists('glpi_plugin_rapport_equipments')) {
                    foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_equipments', 'WHERE' => ['plugin_rapport_reports_id' => $id]]) as $e) {
                        $equipments[] = ['name' => (string) $e['name'], 'serial' => (string) $e['serial'], 'location' => ''];
                    }
                }
                $controls = [];
                if ($DB->tableExists('glpi_plugin_rapport_controls')) {
                    foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controls', 'WHERE' => ['plugin_rapport_reports_id' => $id], 'ORDER' => ['ranking ASC']]) as $c) {
                        $controls[] = [
                            'category'  => $template_category[(int) $c['plugin_rapport_controltemplates_id']] ?? 'availability',
                            'control'   => (string) $c['name'],
                            'equipment' => '',
                            'result'    => $result_map[(int) $c['result']] ?? '',
                            'comment'   => (string) $c['comment'],
                        ];
                    }
                }
                $recommendations = [];
                if ($DB->tableExists('glpi_plugin_rapport_recommendations')) {
                    foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_recommendations', 'WHERE' => ['plugin_rapport_reports_id' => $id]]) as $r) {
                        $recommendations[] = [
                            'recommendation' => (string) $r['content'],
                            'priority'       => $priority_map[(int) $r['priority']] ?? 'medium',
                            'effort'         => 'medium',
                            'owner'          => '',
                            'due'            => '',
                            'ticket'         => '',
                        ];
                    }
                }
                $data = [
                    'start'           => (string) $row['date_begin'],
                    'mode'            => 'onsite',
                    'equipments'      => $equipments,
                    'controls'        => $controls,
                    'recommendations' => $recommendations,
                    'summary'         => (string) $row['conclusion'],
                ];
                break;

            case 'trimestriel':
                $data = ['assessment' => trim((string) $row['conclusion'] . "\n\n" . (string) $row['action_plan'])];
                break;
        }

        $DB->update($table, [
            'data'               => json_encode($data, JSON_UNESCAPED_UNICODE),
            'entities_id_esn'    => (int) $row['entities_id'],
            'entities_id_client' => 0,
            // Le statut « Reçu » de la 1.x devient « Envoyé » + date de réception.
            'status'             => (int) $row['status'] === 5 ? Report::STATUS_SENT : (int) $row['status'],
        ], ['id' => $id]);

        $report = new Report();
        if ($report->getFromDB($id)) {
            $report->assignReferenceIfMissing();
            if ($report->isFrozen()) {
                $report->freezeForMigration();
            }
        }
    }

    foreach (
        [
            'description', 'chronology', 'impact', 'plugin_rapport_causecategories_id', 'cause',
            'solution', 'tests', 'follow_up_actions', 'interruption_minutes', 'fix_status',
            'sla_tto_respected', 'sla_ttr_respected', 'conclusion', 'action_plan', 'frozen_content',
        ] as $field
    ) {
        if ($DB->fieldExists($table, $field)) {
            $DB->doQuery("ALTER TABLE `$table` DROP `$field`");
        }
    }
    foreach (['glpi_plugin_rapport_controls', 'glpi_plugin_rapport_equipments', 'glpi_plugin_rapport_recommendations'] as $old) {
        $DB->dropTable($old, true);
    }
    if (!isIndex($table, 'reference')) {
        $DB->doQuery("ALTER TABLE `$table` ADD UNIQUE KEY `reference` (`reference`)");
    }
    foreach (['entities_id_esn', 'entities_id_client', 'users_id_ack'] as $field) {
        if (!isIndex($table, $field)) {
            $DB->doQuery("ALTER TABLE `$table` ADD KEY `$field` (`$field`)");
        }
    }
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
        foreach (
            [
                'Matériel', 'Logiciel / système', 'Réseau / télécom', 'Électrique / environnement',
                'Configuration', 'Erreur humaine', 'Fournisseur / tiers', 'Sécurité', 'Cause inconnue',
            ] as $name
        ) {
            $DB->insert('glpi_plugin_rapport_causecategories', ['name' => $name, 'date_creation' => $now, 'date_mod' => $now]);
        }
    }

    if (countElementsInTable('glpi_plugin_rapport_controltemplates') === 0) {
        // 23 contrôles standard, répartis dans les 6 catégories du préventif.
        $controls = [
            ['backup', 'Exécution des sauvegardes planifiées'],
            ['backup', 'Réussite des derniers travaux de sauvegarde'],
            ['backup', 'Test de restauration'],
            ['backup', 'Rétention et externalisation des sauvegardes'],
            ['updates', 'Correctifs de sécurité du système'],
            ['updates', 'Mises à jour applicatives'],
            ['updates', 'Firmwares et pilotes'],
            ['updates', 'Licences et échéances de support'],
            ['security', 'Antivirus / EDR : signatures et alertes'],
            ['security', 'Pare-feu : règles et journaux'],
            ['security', 'Certificats et dates d\'expiration'],
            ['security', 'Journaux de sécurité et tentatives d\'accès'],
            ['availability', 'Charge processeur et mémoire'],
            ['availability', 'Journaux système et événements critiques'],
            ['availability', 'Supervision : sondes et alertes actives'],
            ['availability', 'Alimentation, onduleur et redondance des liens'],
            ['capacity', 'Espace disque et volumétrie'],
            ['capacity', 'État des disques et du RAID'],
            ['capacity', 'Croissance des données et des bases'],
            ['capacity', 'Capacité de stockage des sauvegardes'],
            ['accounts', 'Comptes inactifs ou obsolètes'],
            ['accounts', 'Comptes à privilèges et mots de passe'],
            ['accounts', 'Droits d\'accès aux partages et applications'],
        ];
        foreach ($controls as $rank => [$category, $name]) {
            $DB->insert('glpi_plugin_rapport_controltemplates', [
                'name'          => $name,
                'category'      => $category,
                'ranking'       => $rank + 1,
                'is_active'     => 1,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
        }
    }
}

/**
 * Notifications du circuit (soumission, validation, correction, envoi, confirmation).
 * Créées une seule fois : les modèles restent ensuite modifiables dans GLPI
 * (Configuration > Notifications). Modes : courriel et notification navigateur.
 */
function plugin_rapport_install_notifications(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $itemtype = Report::class;
    $now      = date('Y-m-d H:i:s');
    $header   = '<p><strong>##rapport.reference##</strong> – ##rapport.title##</p>'
        . '<p>##lang.rapport.type## : ##rapport.type##<br>##lang.rapport.contract## : ##rapport.contract##<br>'
        . '##lang.rapport.client## : ##rapport.client##<br>##lang.rapport.author## : ##rapport.author##</p>';

    $definitions = [
        'submit' => [
            'name'    => 'Rapport – soumis à validation',
            'subject' => '[##rapport.reference##] Rapport à valider',
            'html'    => '<p>Un rapport attend votre validation.</p>' . $header . '<p><a href="##rapport.url##">Ouvrir le rapport</a></p>',
            'targets' => [NotificationTargetReport::VALIDATORS],
        ],
        'validate' => [
            'name'    => 'Rapport – validé',
            'subject' => '[##rapport.reference##] Rapport validé',
            'html'    => '<p>Votre rapport a été validé par ##rapport.validator## et envoyé au client.</p>' . $header
                . '<p>##lang.rapport.fingerprint## : ##rapport.fingerprint##</p><p><a href="##rapport.url##">Ouvrir le rapport</a></p>',
            'targets' => [NotificationTargetReport::AUTHOR],
        ],
        'reject' => [
            'name'    => 'Rapport – à corriger',
            'subject' => '[##rapport.reference##] Rapport à corriger',
            'html'    => '<p>Votre rapport doit être corrigé.</p><p><strong>Motif :</strong> ##rapport.rejection##</p>' . $header
                . '<p><a href="##rapport.url##">Ouvrir le rapport</a></p>',
            'targets' => [NotificationTargetReport::AUTHOR],
        ],
        'send' => [
            'name'    => 'Rapport – envoyé au client',
            'subject' => '##rapport.brand## – ##rapport.type## ##rapport.reference##',
            'html'    => '<p>Bonjour,</p><p>Le rapport suivant est disponible.</p>' . $header
                . '<p><a href="##rapport.ackurl##">Consulter le rapport</a></p>'
                . '<p>Ce lien vous est personnel.</p>'
                . '<p>Cordialement,<br>##rapport.brand##</p>',
            'targets' => [NotificationTargetReport::CLIENT_CONTACTS, NotificationTargetReport::EXTRA_ADDRESSES],
        ],
        'confirm' => [
            'name'    => 'Rapport – réception confirmée par le client',
            'subject' => '[##rapport.reference##] Réception confirmée',
            'html'    => '<p>La réception du rapport a été confirmée par ##rapport.receivedby## le ##rapport.receiveddate##.</p>' . $header
                . '<p><a href="##rapport.url##">Ouvrir le rapport</a></p>',
            'targets' => [NotificationTargetReport::AUTHOR, NotificationTargetReport::VALIDATOR],
        ],
    ];

    // Textes livrés par les versions précédentes : remplacés par le texte actuel seulement
    // s'ils n'ont pas été personnalisés.
    $previous = [
        'validate' => [
            '<p>Votre rapport a été validé par ##rapport.validator## : il est désormais verrouillé.</p>' . $header
                . '<p>##lang.rapport.fingerprint## : ##rapport.fingerprint##</p><p><a href="##rapport.url##">Ouvrir le rapport</a></p>',
        ],
        'send'     => [
            '<p>Bonjour,</p><p>Le rapport suivant est disponible.</p>' . $header
                . '<p><a href="##rapport.printurl##">Consulter le rapport</a></p>'
                . '<p>Merci de confirmer sa réception : <a href="##rapport.ackurl##">je confirme avoir reçu ce rapport</a>.</p>'
                . '<p>Cordialement,<br>##rapport.brand##</p>',
            '<p>Bonjour,</p><p>Le rapport suivant est disponible.</p>' . $header
                . '<p><a href="##rapport.ackurl##">Consulter, accuser réception et signer le rapport</a></p>'
                . '<p>Ce lien vous est personnel : il permet de lire le rapport, d\'en accuser réception puis de le signer électroniquement.</p>'
                . '<p>Cordialement,<br>##rapport.brand##</p>',
        ],
    ];
    foreach ($previous as $event => $texts) {
        foreach (
            $DB->request([
                'SELECT'     => ['glpi_notificationtemplatetranslations.id'],
                'FROM'       => 'glpi_notificationtemplatetranslations',
                'INNER JOIN' => [
                    'glpi_notificationtemplates' => [
                        'ON' => ['glpi_notificationtemplates' => 'id', 'glpi_notificationtemplatetranslations' => 'notificationtemplates_id'],
                    ],
                ],
                'WHERE'      => [
                    'glpi_notificationtemplates.itemtype'                => $itemtype,
                    'glpi_notificationtemplatetranslations.content_html' => $texts,
                ],
            ]) as $row
        ) {
            $DB->update('glpi_notificationtemplatetranslations', [
                'content_html' => $definitions[$event]['html'],
                'content_text' => plugin_rapport_notification_text($definitions[$event]['html']),
            ], ['id' => $row['id']]);
        }
    }

    // 2.4 : le client ne signe plus. Notification désactivée, son modèle (peut-être personnalisé) reste.
    $DB->update('glpi_notifications', ['is_active' => 0], ['itemtype' => $itemtype, 'event' => 'sign']);

    foreach ($definitions as $event => $def) {
        if (countElementsInTable('glpi_notifications', ['itemtype' => $itemtype, 'event' => $event]) > 0) {
            continue;
        }
        $DB->insert('glpi_notificationtemplates', [
            'name'          => $def['name'],
            'itemtype'      => $itemtype,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $templates_id = (int) $DB->insertId();
        $DB->insert('glpi_notificationtemplatetranslations', [
            'notificationtemplates_id' => $templates_id,
            'language'                 => '',
            'subject'                  => $def['subject'],
            'content_text'             => plugin_rapport_notification_text($def['html']),
            'content_html'             => $def['html'],
        ]);
        $DB->insert('glpi_notifications', [
            'name'          => $def['name'],
            'entities_id'   => 0,
            'itemtype'      => $itemtype,
            'event'         => $event,
            'is_recursive'  => 1,
            'is_active'     => 1,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $notifications_id = (int) $DB->insertId();
        foreach (['mailing', 'ajax'] as $mode) {
            $DB->insert('glpi_notifications_notificationtemplates', [
                'notifications_id'         => $notifications_id,
                'mode'                     => $mode,
                'notificationtemplates_id' => $templates_id,
            ]);
        }
        foreach ($def['targets'] as $target) {
            $DB->insert('glpi_notificationtargets', [
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => $target,
            ]);
        }
    }
}

/** Version texte d'un modèle de notification HTML. */
function plugin_rapport_notification_text(string $html): string
{
    return trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>'], ["\n\n", "\n"], $html))));
}

/**
 * Désinstallation : tables, droits, notifications, journaux.
 */
function plugin_rapport_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (array_reverse(array_keys(plugin_rapport_tables())) as $table) {
        $DB->dropTable($table, true);
    }
    foreach (['glpi_plugin_rapport_controls', 'glpi_plugin_rapport_equipments', 'glpi_plugin_rapport_recommendations'] as $old) {
        $DB->dropTable($old, true);
    }

    ProfileRight::deleteProfileRights([PLUGIN_RAPPORT_RIGHTNAME, PLUGIN_RAPPORT_COMEX_RIGHTNAME]);

    $itemtype = 'GlpiPlugin\\Rapport\\Report';
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => $itemtype]]) as $row) {
        $DB->delete('glpi_notificationtargets', ['notifications_id' => $row['id']]);
        $DB->delete('glpi_notifications_notificationtemplates', ['notifications_id' => $row['id']]);
    }
    $DB->delete('glpi_notifications', ['itemtype' => $itemtype]);
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => $itemtype]]) as $row) {
        $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $row['id']]);
    }
    $DB->delete('glpi_notificationtemplates', ['itemtype' => $itemtype]);
    $DB->delete('glpi_queuednotifications', ['itemtype' => $itemtype]);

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

/**
 * Restriction de la recherche, comme Report::canViewItem() : un utilisateur client (sans
 * droit de rédaction, de validation ni d'envoi) ne voit que les rapports envoyés ; un
 * supérieur voit aussi ceux des ingénieurs dont il est le responsable.
 *
 * @return array<mixed>|string
 */
function plugin_rapport_addDefaultWhere($itemtype)
{
    if ($itemtype === Report::class && !Report::isTeamMember()) {
        return ['OR' => [
            [Report::getTable() . '.status' => Report::CLIENT_VISIBLE_STATUSES],
            [Report::getTable() . '.users_id' => new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => 'glpi_users',
                'WHERE'  => ['users_id_supervisor' => (int) Session::getLoginUserID()],
            ])],
        ]];
    }
    return '';
}
