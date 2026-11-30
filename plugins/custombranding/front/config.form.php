<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page de configuration (clé à molette dans « Configuration > Plugins »).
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

// Réservé aux profils autorisés à modifier la configuration générale.
// (GLPI 11/12 appliquent déjà ce contrôle via le pare-feu déclaré dans setup.php.)
Session::checkRight('config', UPDATE);

if (!Plugin::isPluginActive('custombranding')) {
    // Les classes du plugin ne sont pas chargées : erreur 404 native de chaque version.
    if ($is_glpi_kernel) {
        throw new \Glpi\Exception\Http\NotFoundHttpException(); // GLPI 11/12
    }
    Html::displayNotFoundError(); // GLPI 10 (méthode supprimée en 12)
}

$config_url = PluginCustombrandingToolbox::getFrontUrl('config.form.php');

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
    Html::redirect($config_url);
}

// Protection CSRF déjà assurée par GLPI : jeton vérifié par inc/includes.php (v10) ou
// par l'écouteur du noyau (v11), en-têtes Sec-Fetch-Site / Origin contrôlés (v12).
if (isset($_POST['update'])) {
    PluginCustombrandingConfig::handlePost($_POST, $_FILES);
    Html::redirect($config_url);
}

if (isset($_POST['reset_all'])) {
    if (!empty($_POST['confirm_reset'])) {
        PluginCustombrandingConfig::resetAll();
    }
    Html::redirect($config_url);
}

Html::header(__('Custom Branding', 'custombranding'), '', 'config', 'plugin');
PluginCustombrandingConfig::showForm();
Html::footer();
