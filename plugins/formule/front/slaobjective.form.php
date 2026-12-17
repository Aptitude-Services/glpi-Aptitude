<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * Enregistrement de l'onglet « Objectifs SLA » d'un SLA (SLM).
 * (GLPI 11/12 : amorçage, session et jeton CSRF assurés par le noyau.)
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Formule\SlaObjective;

Session::checkRight(SLM::$rightname, UPDATE);

if (isset($_POST['save'])) {
    SlaObjective::handlePost($_POST);
}

Html::back();
