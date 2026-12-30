<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Ancienne adresse du PDF : renvoie vers la version imprimable, que le navigateur enregistre
 * en PDF. Elle sera reprise par le PDF fait par le serveur (ARCHITECTURE.md, lot 4).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\Report;

if (!Plugin::isPluginActive('rapport')) {
    throw new NotFoundHttpException();
}

Session::checkRight(Report::$rightname, READ);

$report = new Report();
$report->check((int) ($_GET['id'] ?? 0), READ);

Html::redirect($report->getPrintURL());
