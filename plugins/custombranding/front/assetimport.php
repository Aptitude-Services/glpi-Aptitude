<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * « Importer un parc » (voir inc/assetimport.class.php) :
 *  - GET « template » : modèle Excel à remplir ;
 *  - GET : formulaire, aperçu ou compte rendu, selon l'étape gardée en session ;
 *  - POST « check » (client, contrat, fichier), « import » ou « cancel ».
 *
 * Réservé aux utilisateurs connectés (règle par défaut de GLPI pour les scripts « front/ »), puis
 * à notre équipe. L'origine d'un envoi est contrôlée par GLPI (en-têtes Sec-Fetch-Site / Origin).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!Plugin::isPluginActive('custombranding') || !PluginCustombrandingToolbox::isGlpi12OrLater()) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
if (!PluginCustombrandingAssetimport::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Envoi dépassant « post_max_size » : PHP vide $_POST et $_FILES sans autre signal.
    if (count($_POST) === 0 && count($_FILES) === 0) {
        Session::addMessageAfterRedirect(
            __s('The submitted data exceeds the maximum size allowed by the server (post_max_size).', 'custombranding'),
            false,
            ERROR
        );
        Html::redirect(PluginCustombrandingToolbox::getFrontUrl('assetimport.php'));
    }
    Html::redirect(PluginCustombrandingAssetimport::handlePost($_POST, $_FILES));
}

if (isset($_GET['template'])) {
    $content = PluginCustombrandingAssetsheet::buildTemplate();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . __('equipment-to-import', 'custombranding') . '.xlsx"');
    header('Content-Length: ' . strlen($content));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $content;
    return;
}

if (isset($_GET['new'])) {
    PluginCustombrandingAssetimport::forget();
    Html::redirect(PluginCustombrandingToolbox::getFrontUrl('assetimport.php'));
}

Html::header(PluginCustombrandingAssetimport::getTypeName(), '', 'assets', strtolower(PluginCustombrandingAssetimport::class));
echo PluginCustombrandingAssetimport::render($_GET);
Html::footer();
