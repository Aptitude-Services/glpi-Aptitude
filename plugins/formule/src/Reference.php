<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use RuntimeException;

/**
 * Référence de contrat : APT<n° du contrat dans la journée>-<JJMM>/COM/<AAAA>.
 * Exemple : APT1-0911/COM/2026 = 1er contrat du 9 novembre 2026.
 *
 * Le compteur repart à 1 chaque jour. Il est incrémenté de façon atomique
 * (une ligne par jour, INSERT … ON DUPLICATE KEY UPDATE), ce qui évite deux
 * fois le même numéro quand deux contrats sont créés en même temps.
 */
final class Reference
{
    public static function next(?int $timestamp = null): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $timestamp ??= time();
        $day = date('Y-m-d', $timestamp);

        // LAST_INSERT_ID(expr) mémorise la valeur pour cette connexion.
        $DB->doQuery(
            "INSERT INTO `glpi_plugin_formule_referencecounters` (`day`, `value`)
             VALUES ('" . $day . "', LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE `value` = LAST_INSERT_ID(`value` + 1)"
        );
        $row = $DB->doQuery('SELECT LAST_INSERT_ID() AS `n`')->fetch_assoc();
        $n   = (int) ($row['n'] ?? 0);
        if ($n <= 0) {
            throw new RuntimeException('Compteur de référence de contrat indisponible.');
        }

        return self::format($n, $timestamp);
    }

    public static function format(int $n, int $timestamp): string
    {
        return sprintf('APT%d-%s/COM/%s', $n, date('dm', $timestamp), date('Y', $timestamp));
    }
}
