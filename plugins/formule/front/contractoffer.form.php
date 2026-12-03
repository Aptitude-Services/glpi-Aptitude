<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * Enregistrement de l'onglet « Contenu de l'offre » d'un contrat.
 * (GLPI 11/12 : amorçage, session et jeton CSRF assurés par le noyau.)
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Formule\ContractOffer;

Session::checkRight('contract', UPDATE);

if (isset($_POST['save'])) {
    ContractOffer::handlePost($_POST);
}

Html::back();
