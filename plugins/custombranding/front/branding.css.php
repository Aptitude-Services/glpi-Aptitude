<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Feuille de style dynamique, chargée par GLPI via les hooks « add_css » et
 * « add_css_anonymous_page » (pages authentifiées et page de connexion).
 *
 * Elle est placée dans « front/ » (et non « css/ ») car GLPI 11 et 12 n'exécutent
 * les scripts PHP des plugins que dans « front/ », « ajax/ » et « report/ ».
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

// GLPI 10 : amorçage de l'application. GLPI 11/12 : déjà fait par le noyau Symfony
// (inclure inc/includes.php y est inutile, et déprécié en 12).
if (!class_exists('Glpi\Kernel\Kernel', false)) {
    include __DIR__ . '/../../../inc/includes.php';
}

if (!Plugin::isPluginActive('custombranding')) {
    // Feuille vide mais valide : jamais d'erreur dans la console du navigateur.
    header('Content-Type: text/css; charset=UTF-8');
    echo '/* Custom Branding : plugin inactif. */';
    return;
}

PluginCustombrandingStylesheet::send();
