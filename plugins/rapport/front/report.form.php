<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formulaire d'un rapport et actions du circuit de validation.
 * Les contrôles de droits fins (brouillon, valideur ≠ rédacteur…) sont
 * appliqués dans GlpiPlugin\Rapport\Report.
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

$report = new Report();

if (isset($_POST['add'])) {
    $report->check(-1, CREATE, $_POST);
    if ($report->add($_POST)) {
        Html::redirect($report->getLinkURL());
    }
    Html::back();
}

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);

// Titre et saisies (`_data`) sont enregistrés par Report::prepareInputForUpdate().
if (isset($_POST['update'])) {
    $report->check($id, UPDATE);
    $report->update($_POST);
    Html::back();
}

if (isset($_POST['purge'])) {
    $report->check($id, PURGE);
    $report->delete(['id' => $id], true);
    Html::redirect(Report::getSearchURL());
}

if (isset($_POST['refresh'])) {
    $report->check($id, UPDATE);
    $report->refreshFromTicket();
    Html::back();
}

if (isset($_POST['submit_report'])) {
    $report->check($id, UPDATE);
    if ($report->submit($_POST)) {
        Session::addMessageAfterRedirect(__('Rapport signé et soumis à validation.', 'rapport'));
    }
    Html::back();
}

if (isset($_POST['validate_report'])) {
    $report->check($id, READ);
    if ($report->validate($_POST)) {
        Session::addMessageAfterRedirect(__('Rapport signé et validé : son contenu est désormais figé.', 'rapport'));
    }
    Html::back();
}

if (isset($_POST['client_sign'])) {
    $report->check($id, READ);
    if ($report->clientSign($_POST)) {
        Session::addMessageAfterRedirect(__('Rapport signé. Merci.', 'rapport'));
    }
    Html::back();
}

if (isset($_POST['reject_report'])) {
    $report->check($id, READ);
    if ($report->reject(trim((string) ($_POST['rejection_comment'] ?? '')))) {
        Session::addMessageAfterRedirect(__('Rapport renvoyé en brouillon.', 'rapport'));
    }
    Html::back();
}

// Adresses supplémentaires : séparées par des virgules, points-virgules ou espaces
// (les contacts clients de l'entité sont ajoutés par la notification).
if (isset($_POST['send_report'])) {
    $report->check($id, READ);
    $emails = preg_split('/[\s,;]+/', (string) ($_POST['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($report->send($emails)) {
        Session::addMessageAfterRedirect(__('Rapport envoyé au client.', 'rapport'));
    } else {
        Session::addMessageAfterRedirect(__('Le rapport n\'a pas pu être envoyé.', 'rapport'), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['confirm_reception'])) {
    $report->check($id, READ);
    if ($report->confirmReception()) {
        Session::addMessageAfterRedirect(__('Réception confirmée.', 'rapport'));
    } else {
        Session::addMessageAfterRedirect(__('La réception n\'a pas pu être confirmée.', 'rapport'), false, ERROR);
    }
    Html::back();
}

// Création : `?type=` vient de l'entrée de menu (Rapports > Curatif > Ajouter…) ;
// seul le formulaire de ce type est affiché.
$types = Report::getTypes();
$type  = (string) ($_GET['type'] ?? '');
if ($type !== '' && !isset($types[$type])) {
    throw new NotFoundHttpException();
}

// Entrée de menu active : le type du rapport (rien n'est affiché avant le contrôle de display()).
$active = ($id > 0 && $report->getFromDB($id)) ? (string) $report->fields['type'] : $type;
$title  = $id <= 0 && $type !== '' ? sprintf(__('Rapports – %s', 'rapport'), $types[$type]) : Report::getTypeName(2);

$options = ['id' => $id];
if ($id <= 0 && $type !== '') {
    $options['type'] = $type;
}

if (Session::getCurrentInterface() === 'helpdesk') {
    Html::helpHeader($title, Menu::SECTOR, $active);
    $report->display($options);
    Html::helpFooter();
} else {
    Html::header($title, '', Menu::SECTOR, $active);
    $report->display($options);
    Html::footer();
}
