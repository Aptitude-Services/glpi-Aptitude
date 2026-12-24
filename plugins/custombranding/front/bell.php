<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Contenu de la cloche de l'en-tête (JSON), demandé par public/js/bell.js. En POST : l'utilisateur
 * vient de l'ouvrir (celle du portail aussi, resources/portal.js), ce qu'elle contient est vu.
 *
 * Réservé aux utilisateurs connectés (règle par défaut de GLPI pour les scripts « front/ »).
 * L'origine d'un envoi est contrôlée par GLPI (en-têtes Sec-Fetch-Site / Origin).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!Plugin::isPluginActive('custombranding')) {
    header('Content-Type: application/json; charset=UTF-8');
    echo '{}';
    return;
}

PluginCustombrandingBell::send(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
