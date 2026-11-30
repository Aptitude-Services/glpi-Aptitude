<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Diffusion sécurisée des images personnalisées.
 *
 * Usage : front/asset.php?slot=logo_main&v=<version>
 *
 * - accessible sans authentification (page de connexion, favicon) : il ne sert
 *   que des images de branding, publiques par nature ;
 * - le paramètre « slot » est comparé à une liste blanche : aucun nom ni chemin
 *   de fichier n'est accepté depuis l'URL (protection contre le path traversal) ;
 * - le type réel du fichier est revérifié et le type MIME envoyé est imposé.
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
    http_response_code(404);
    return;
}

PluginCustombrandingImage::serve(
    isset($_GET['slot']) && is_string($_GET['slot']) ? $_GET['slot'] : '',
    isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : ''
);
