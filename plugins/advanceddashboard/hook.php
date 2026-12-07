<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation et désinstallation. Le plugin n'a pas de table : objectifs dans la
 * configuration GLPI, tableau de bord « Pilotage – Direction » dans les tables natives.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Advanceddashboard\Config;
use GlpiPlugin\Advanceddashboard\DefaultDashboard;

function plugin_advanceddashboard_install(): bool
{
    Config::installDefaults();
    DefaultDashboard::install();
    return true;
}

function plugin_advanceddashboard_uninstall(): bool
{
    Config::uninstall();
    // Les cartes du plugin n'existeront plus : on retire le tableau de bord qu'il a créé.
    // Les autres tableaux de bord qui utilisent ses cartes afficheront « carte vide ».
    DefaultDashboard::uninstall();
    return true;
}
