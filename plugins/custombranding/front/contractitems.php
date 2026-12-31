<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Équipements d'un contrat (GLPI 12), appelé par public/js/contractitems.js :
 *  - GET  : équipements à proposer dans la fenêtre d'ajout ;
 *  - POST : ajout ou retrait, renvoie l'onglet à jour.
 *
 * Les droits sont vérifiés par PluginCustombrandingContractitems, qui refuse un compte client.
 * L'origine d'un envoi est contrôlée par GLPI (en-têtes Sec-Fetch-Site / Origin).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!Plugin::isPluginActive('custombranding') || !PluginCustombrandingToolbox::isGlpi12OrLater()) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
Session::checkCentralAccess();

$answer = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? PluginCustombrandingContractitems::handlePost($_POST)
    : PluginCustombrandingContractitems::handleList($_GET);
if ($answer === null) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

header('Content-Type: application/json; charset=UTF-8');
Html::header_nocache();
echo json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
