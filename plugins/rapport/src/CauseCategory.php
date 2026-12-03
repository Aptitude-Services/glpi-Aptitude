<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonDropdown;

/**
 * Catégorie de cause d'un incident (champ comptable : le trimestriel
 * agrège les curatifs validés par catégorie).
 */
class CauseCategory extends CommonDropdown
{
    public static function getTypeName($nb = 0)
    {
        return _n('Catégorie de cause', 'Catégories de cause', $nb, 'rapport');
    }
}
