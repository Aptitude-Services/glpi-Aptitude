<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Rapports > COMEX : synthèse de direction.
 *
 * Réservée à l'entité racine (Comex::canUse()). Pour tout autre utilisateur, la
 * page répond « introuvable » (404) plutôt qu'« accès refusé » : son existence
 * n'est pas révélée.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\Comex;
use GlpiPlugin\Rapport\Menu;

if (!Plugin::isPluginActive('rapport')) {
    throw new NotFoundHttpException();
}

Session::checkLoginUser();

if (!Comex::canUse()) {
    throw new NotFoundHttpException();
}

Html::header(Comex::getTypeName(), '', Menu::SECTOR, Menu::COMEX);
Comex::showPage((string) ($_GET['period'] ?? ''));
Html::footer();
