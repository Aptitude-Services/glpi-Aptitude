<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Enregistrement de l'onglet « Logo » de la fiche d'une entité.
 *
 * Réservé aux utilisateurs connectés (règle par défaut des scripts de plugin en GLPI 11/12) ;
 * le droit de modifier l'entité concernée est vérifié par PluginCustombrandingEntitylogo.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

// GLPI 10 : amorçage de l'application. GLPI 11/12 : déjà fait par le noyau Symfony
// (inclure inc/includes.php y est inutile, et déprécié en 12).
$is_glpi_kernel = class_exists('Glpi\Kernel\Kernel', false);
if (!$is_glpi_kernel) {
    include __DIR__ . '/../../../inc/includes.php';
}

Session::checkRight('entity', UPDATE);

if (!Plugin::isPluginActive('custombranding')) {
    // Les classes du plugin ne sont pas chargées : erreur 404 native de chaque version.
    if ($is_glpi_kernel) {
        throw new \Glpi\Exception\Http\NotFoundHttpException(); // GLPI 11/12
    }
    Html::displayNotFoundError(); // GLPI 10 (méthode supprimée en 12)
}

// Envoi dépassant « post_max_size » : PHP vide $_POST et $_FILES sans autre signal.
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && count($_POST) === 0
    && count($_FILES) === 0
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    Session::addMessageAfterRedirect(
        __('The submitted data exceeds the maximum size allowed by the server (post_max_size).', 'custombranding'),
        false,
        ERROR
    );
    Html::back();
}

// Protection CSRF déjà assurée par GLPI : jeton vérifié par inc/includes.php (v10) ou
// par l'écouteur du noyau (v11), en-têtes Sec-Fetch-Site / Origin contrôlés (v12).
if (isset($_POST['update'])) {
    $entities_id = PluginCustombrandingEntitylogo::handlePost($_POST, $_FILES);
    if ($entities_id >= 0) {
        // Retour sur la fiche de l'entité (GLPI rouvre le dernier onglet affiché : « Logo »).
        Html::redirect(Entity::getFormURLWithID($entities_id));
    }
}

Html::back();
