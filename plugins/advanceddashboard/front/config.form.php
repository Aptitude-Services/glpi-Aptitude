<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Objectifs des indicateurs (clé à molette dans « Configuration > Plugins »).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Advanceddashboard\Config;

Session::checkRight('config', UPDATE);

if (!Plugin::isPluginActive('advanceddashboard')) {
    throw new NotFoundHttpException();
}

// Jeton CSRF vérifié par le noyau GLPI avant d'arriver ici.
if (isset($_POST['update'])) {
    if (Config::save($_POST)) {
        Session::addMessageAfterRedirect(__('Objectifs enregistrés.', 'advanceddashboard'));
    } else {
        Session::addMessageAfterRedirect(__('Aucune valeur valide à enregistrer.', 'advanceddashboard'), false, ERROR);
    }
    Html::redirect(Config::getFormUrl());
}

Html::header(__('Tableau de bord avancé', 'advanceddashboard'), '', 'config', 'plugin');
Config::showForm();
Html::footer();
