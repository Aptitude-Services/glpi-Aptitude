<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Listes des rapports : Rapports > Curatif / Préventif / Trimestriel.
 *
 * `?type=curatif|preventif|trimestriel` filtre la liste à l'ouverture depuis le
 * menu ; les critères restent modifiables. La visibilité ne dépend pas de ce
 * filtre : le moteur de recherche applique toujours la restriction d'entité et,
 * pour les utilisateurs clients, le statut « envoyé » (plugin_rapport_addDefaultWhere).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Rapport\Menu;
use GlpiPlugin\Rapport\Report;

if (!Plugin::isPluginActive('rapport')) {
    throw new NotFoundHttpException();
}

Session::checkRight(Report::$rightname, READ);

$types = Report::getTypes();
$type  = (string) ($_GET['type'] ?? '');
if ($type !== '' && !isset($types[$type])) {
    throw new NotFoundHttpException();
}

// Ouverture depuis le menu : filtre sur le type. Les recherches suivantes
// transmettent leurs propres critères.
if ($type !== '' && !isset($_GET['criteria'])) {
    $_GET['criteria'] = [[
        'link'       => 'AND',
        'field'      => Report::SEARCH_OPTION_TYPE,
        'searchtype' => 'equals',
        'value'      => $type,
    ]];
}

// Entrée de menu active : le type demandé, sinon celui du critère « Type = … ».
$active = $type;
if ($active === '' && is_array($_GET['criteria'] ?? null)) {
    foreach ($_GET['criteria'] as $criterion) {
        if (
            is_array($criterion)
            && (int) ($criterion['field'] ?? 0) === Report::SEARCH_OPTION_TYPE
            && ($criterion['searchtype'] ?? '') === 'equals'
            && isset($types[(string) ($criterion['value'] ?? '')])
        ) {
            $active = (string) $criterion['value'];
            break;
        }
    }
}
$title = $active !== '' ? sprintf(__('Rapports – %s', 'rapport'), $types[$active]) : Report::getTypeName(2);

if (Session::getCurrentInterface() === 'helpdesk') {
    Html::helpHeader($title, Menu::SECTOR, $active);
    Search::show(Report::class);
    Html::helpFooter();
} else {
    Html::header($title, '', Menu::SECTOR, $active);
    Search::show(Report::class);
    Html::footer();
}
