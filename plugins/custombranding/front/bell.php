<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Contenu de la cloche de l'en-tête (JSON), demandé par public/js/bell.js. Réservé aux
 * utilisateurs connectés (règle par défaut de GLPI pour les scripts « front/ »).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!Plugin::isPluginActive('custombranding')) {
    header('Content-Type: application/json; charset=UTF-8');
    echo '{}';
    return;
}

PluginCustombrandingBell::send();
