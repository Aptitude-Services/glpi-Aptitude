<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Script de la page de connexion en deux colonnes, chargé par GLPI via le hook
 * « add_javascript_anonymous_page » quand l'option est active.
 *
 * Il est servi par PHP (et non comme fichier statique) pour porter les textes
 * traduits dans la langue de la page.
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
    // Script vide mais valide : jamais d'erreur dans la console du navigateur.
    header('Content-Type: application/javascript; charset=UTF-8');
    echo '/* Custom Branding : plugin inactif. */';
    return;
}

PluginCustombrandingLogin::sendScript();
