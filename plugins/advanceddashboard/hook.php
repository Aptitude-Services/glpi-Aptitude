<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Installation et désinstallation. Le plugin n'a pas de table : objectifs dans la
 * configuration GLPI, tableaux de bord (« Pilotage – Direction » et tableaux par profil)
 * dans les tables natives. Une mise à jour ajoute les tableaux manquants sans toucher aux autres.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Advanceddashboard\Config;
use GlpiPlugin\Advanceddashboard\DefaultDashboard;
use GlpiPlugin\Advanceddashboard\ProfileDashboards;

function plugin_advanceddashboard_install(): bool
{
    Config::installDefaults();
    DefaultDashboard::install();
    ProfileDashboards::install();
    return true;
}

function plugin_advanceddashboard_uninstall(): bool
{
    Config::uninstall();
    // Les cartes du plugin n'existeront plus : on retire les tableaux de bord qu'il a créés.
    // Les autres tableaux de bord qui utilisent ses cartes afficheront « carte vide ».
    DefaultDashboard::uninstall();
    ProfileDashboards::uninstall();
    return true;
}
