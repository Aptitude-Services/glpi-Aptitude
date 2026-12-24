<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Enregistrement de l'onglet « Formulaire de ticket » d'une entité.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Perimetre\EntityScope;

Session::checkRight('entity', UPDATE);

if (!Plugin::isPluginActive('perimetre')) {
    throw new NotFoundHttpException();
}

// Protection CSRF assurée par le noyau GLPI avant d'arriver ici.
if (isset($_POST['save'])) {
    EntityScope::handlePost($_POST);
}

Html::back();
