<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * Enregistrement de l'onglet « Formule » d'un type de contrat.
 * (GLPI 11/12 : amorçage, session et jeton CSRF assurés par le noyau.)
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Formule\Formula;

Session::checkRight('dropdown', UPDATE);

if (isset($_POST['save'])) {
    Formula::handlePost($_POST);
}

Html::back();
