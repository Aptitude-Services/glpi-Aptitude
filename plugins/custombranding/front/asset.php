<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Diffusion sécurisée des images personnalisées.
 *
 * Usage : front/asset.php?slot=logo_main&v=<version>
 *         front/asset.php?slot=logo_main&entity=<id>&v=<version> (logo d'une entité)
 *
 * - accessible sans authentification (page de connexion, favicon) : il ne sert
 *   que des images de branding, publiques par nature ; les logos d'entité, eux,
 *   ne sont servis qu'à un utilisateur connecté qui a accès à l'entité demandée ;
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

$slot    = isset($_GET['slot']) && is_string($_GET['slot']) ? $_GET['slot'] : '';
$version = isset($_GET['v']) && is_string($_GET['v']) ? $_GET['v'] : '';

if (isset($_GET['entity'])) {
    PluginCustombrandingEntitylogo::serve($slot, $version, is_string($_GET['entity']) ? $_GET['entity'] : '');
    return;
}

PluginCustombrandingImage::serve($slot, $version);
