<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Version imprimable d'un rapport : bouton « Imprimer / PDF » du formulaire et
 * lien `##rapport.printurl##` des notifications.
 *
 * Même rendu que l'écran (Renderer::document()) ; le PDF est produit par le
 * navigateur (« Enregistrer au format PDF »). Rapport validé : contenu figé ;
 * brouillon : aperçu avec les données calculées à la volée.
 * Les droits sont ceux de la fiche (Report::canViewItem() : entités, et rapports
 * envoyés seulement pour les utilisateurs clients).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\Renderer;
use GlpiPlugin\Rapport\Report;

if (!Plugin::isPluginActive('rapport')) {
    throw new NotFoundHttpException();
}

Session::checkRight(Report::$rightname, READ);

$report = new Report();
$report->check((int) ($_GET['id'] ?? 0), READ);

$toolbar = '<button type="button" onclick="window.print()">' . htmlescape(__('Imprimer / Enregistrer en PDF', 'rapport')) . '</button>'
    . '<a class="rp-btn rp-secondary" href="' . htmlescape($report->getLinkURL()) . '">' . htmlescape(__('Retour au rapport', 'rapport')) . '</a>';
if (!$report->isFrozen()) {
    $toolbar .= '<span>' . htmlescape(__('Aperçu : rapport non validé', 'rapport')) . '</span>';
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');

echo Renderer::document($report->getContent(), $toolbar);
