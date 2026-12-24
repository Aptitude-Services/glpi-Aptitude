<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * « Un client à la fois » (voir inc/clientspace.class.php) :
 *  - GET : page de choix du client. Rien ne change tant qu'aucun client n'est choisi ;
 *  - POST « client » (et « redirect », page à ouvrir ensuite) : entre chez ce client. À un script
 *    (public/js/clientspace.js), répond par le client en JSON.
 *
 * Réservé aux utilisateurs connectés (règle par défaut de GLPI pour les scripts « front/ »).
 * L'origine d'un envoi est contrôlée par GLPI (en-têtes Sec-Fetch-Site / Origin).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!Plugin::isPluginActive('custombranding')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (!PluginCustombrandingClientspace::isActive()) {
    Html::redirect(PluginCustombrandingClientspace::getHomeUrl());
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    echo PluginCustombrandingClientchoice::render();
    return;
}

$client    = $_POST['client'] ?? null;
$entered   = is_string($client) && ctype_digit($client) && PluginCustombrandingClientspace::enter((int) $client);
$is_script = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

if ($is_script) {
    http_response_code($entered ? 200 : 403);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store');
    echo json_encode(
        ['client' => PluginCustombrandingClientspace::describe(PluginCustombrandingClientspace::getCurrent())],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    return;
}

if (!$entered) {
    Session::addMessageAfterRedirect(
        __s('You are no longer in charge of this client.', 'custombranding'),
        false,
        ERROR
    );
    Html::redirect(PluginCustombrandingClientspace::getChoiceUrl());
}
Html::redirect(PluginCustombrandingClientspace::getSafeTarget($_POST['redirect'] ?? null));
