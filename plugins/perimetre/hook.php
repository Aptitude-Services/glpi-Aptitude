<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation, désinstallation et fonctions appelées par les hooks
 * déclarés dans setup.php.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Perimetre\EntityScope;
use GlpiPlugin\Perimetre\Family;

/**
 * Tables du plugin.
 *
 * @return array<string, string> nom de table => définition des colonnes
 */
function plugin_perimetre_tables(): array
{
    return [
        // Familles proposées par entité (JSON : ["server","network"] ; "-asset_8" : type ajouté, décoché).
        // Pas de ligne = même réglage que l'entité parente.
        'glpi_plugin_perimetre_entityscopes' => "
            `id` int {SIGN} NOT NULL AUTO_INCREMENT,
            `entities_id` int {SIGN} NOT NULL DEFAULT '0',
            `families` text,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`)",
    ];
}

function plugin_perimetre_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    foreach (plugin_perimetre_tables() as $table => $columns) {
        if ($DB->tableExists($table)) {
            continue;
        }
        $columns = str_replace('{SIGN}', $sign, $columns);
        $DB->doQuery(
            "CREATE TABLE `$table` ($columns)
             ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC"
        );
    }

    return true;
}

/**
 * Attention : les questions « Équipement du client » des formulaires
 * ne s'affichent plus une fois le plugin désinstallé ; les retirer avant.
 */
function plugin_perimetre_uninstall(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach (array_reverse(array_keys(plugin_perimetre_tables())) as $table) {
        $DB->dropTable($table, true);
    }
    Family::deleteConfig();

    return true;
}

/**
 * Entité supprimée définitivement : son réglage disparaît avec elle.
 */
function plugin_perimetre_entity_purge(Entity $entity): void
{
    $scope = new EntityScope();
    if ($scope->getFromDBByCrit(['entities_id' => $entity->getID()])) {
        $scope->delete(['id' => $scope->getID()], true);
    }
}
