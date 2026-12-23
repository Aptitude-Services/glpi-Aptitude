<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * Enregistrement de l'onglet « Échéances des contrats » d'une entité.
 * (GLPI 11/12 : amorçage, session et jeton CSRF assurés par le noyau.)
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Formule\ContractAlertSetting;

// Super-administrateur seulement ; l'accès à l'entité est vérifié à l'enregistrement.
Session::checkRight('profile', UPDATE);

if (isset($_POST['save'])) {
    ContractAlertSetting::handlePost($_POST);
}

Html::back();
