<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Enregistrement de l'onglet « Rapports » d'une entité (EntityConfig).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\EntityConfig;

if (!Plugin::isPluginActive('rapport') || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    throw new NotFoundHttpException();
}

$entities_id = (int) ($_POST['entities_id'] ?? -1);
if ($entities_id < 0 || !EntityConfig::canEditEntity($entities_id)) {
    throw new AccessDeniedHttpException();
}

if (EntityConfig::saveFromForm($_POST, $_FILES)) {
    Session::addMessageAfterRedirect(__('Paramètres des rapports enregistrés.', 'rapport'));
}
Html::back();
