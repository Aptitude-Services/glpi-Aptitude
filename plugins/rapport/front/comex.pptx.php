<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Rapports > COMEX : présentation PowerPoint d'un trimestriel validé ou envoyé.
 *
 * Même règle d'accès que la page COMEX (entité racine, Comex::canUse()) : tout autre
 * utilisateur reçoit « introuvable » (404), comme pour un trimestriel inexistant,
 * hors périmètre ou pas encore validé.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\Comex;
use GlpiPlugin\Rapport\ComexDeck;
use GlpiPlugin\Rapport\Report;

if (!Plugin::isPluginActive('rapport')) {
    throw new NotFoundHttpException();
}

Session::checkLoginUser();

$report = new Report();
if (!Comex::canUse() || !$report->getFromDB((int) ($_GET['id'] ?? 0)) || !Comex::canExport($report)) {
    throw new NotFoundHttpException();
}

$deck = ComexDeck::forReport($report);
$file = tempnam(GLPI_TMP_DIR, 'rapport-comex-');
if ($file === false) {
    throw new RuntimeException('Fichier temporaire impossible à créer.');
}

try {
    $deck->build($file);
    header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
    header('Content-Disposition: attachment; filename="' . $deck->filename() . '"');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, no-store');
    readfile($file);
} finally {
    @unlink($file);
}
