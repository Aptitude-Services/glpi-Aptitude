<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Téléchargement du PDF d'un rapport validé (généré depuis son contenu figé).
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

if (!$report->isFrozen()) {
    throw new NotFoundHttpException();
}

$content = $report->generatePdf();

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $report->getPdfFilename() . '"');
header('Content-Length: ' . strlen($content));
header('Cache-Control: private, no-store');
echo $content;
