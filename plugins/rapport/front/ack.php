<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page du client ouverte depuis le lien reçu par e-mail (page publique, sans session) :
 * lecture du rapport, accusé de réception, puis signature électronique.
 *
 * Le lien est personnel : un jeton par destinataire (envois depuis la 2.2), ou le jeton
 * commun du rapport (envois plus anciens). Le jeton (64 caractères hexadécimaux
 * aléatoires) est le seul secret. Rien n'est enregistré à l'ouverture du lien : seulement
 * au clic (POST), pour que les antivirus de messagerie qui ouvrent les liens n'accusent
 * pas réception à la place du client.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Rapport\Renderer;
use GlpiPlugin\Rapport\Report;
use GlpiPlugin\Rapport\Signature;

/** @var array $CFG_GLPI */
global $CFG_GLPI;

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$found = Plugin::isPluginActive('rapport') ? Report::findByToken($token) : null;
$error = '';
$self  = $CFG_GLPI['root_doc'] . '/plugins/rapport/front/ack.php?token=' . rawurlencode($token);

if ($found !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (isset($_POST['confirm'])) {
        Report::acknowledgeByToken($token, (string) ($_POST['name'] ?? ''));
        Html::redirect($self . '&done=receipt#signer', 303);
    }
    if (isset($_POST['sign'])) {
        $error = Report::signByToken($token, $_POST);
        if ($error === '') {
            Html::redirect($self . '&done=sign#signer', 303);
        }
        $found = Report::findByToken($token);
    }
}

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

$report = $found['report'] ?? null;
if ($report === null || (int) $report->fields['status'] !== Report::STATUS_SENT) {
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $e(__('Lien invalide', 'rapport')) . '</title>'
        . '<style>body{font-family:Inter,"Segoe UI",system-ui,sans-serif;background:#EEF0F3;color:#1B2333;margin:0;padding:16px}'
        . '.card{max-width:32rem;margin:10vh auto;background:#fff;border-radius:8px;padding:24px;box-shadow:0 2px 8px rgba(0,0,0,.08)}</style>'
        . '</head><body><div class="card"><h1>' . $e(__('Lien invalide', 'rapport')) . '</h1>'
        . '<p>' . $e($report === null
            ? __('Ce lien est invalide ou a expiré.', 'rapport')
            : __('Ce rapport n\'est pas disponible.', 'rapport')) . '</p></div></body></html>';
    return;
}

$recipient    = $found['recipient'];
$default_name = (int) ($recipient['users_id'] ?? 0) > 0 ? (string) User::getFriendlyNameById((int) $recipient['users_id']) : '';
$client       = Signature::active($report->getID(), Signature::ROLE_CLIENT);
$done         = (string) ($_GET['done'] ?? '');

// Panneau sous le rapport : accusé de réception, puis signature.
$panel = '<div class="rp-signpanel" id="signer">';
if ($error !== '') {
    $panel .= '<p class="rp-err" role="alert">' . $e($error) . '</p>';
} elseif ($done === 'sign' && $client !== null) {
    $panel .= '<p class="rp-msg" role="status">' . $e(__('Merci : votre signature est enregistrée.', 'rapport')) . '</p>';
} elseif ($done === 'receipt' && $report->isReceived()) {
    $panel .= '<p class="rp-msg" role="status">' . $e(__('Merci : la réception du rapport est enregistrée.', 'rapport')) . '</p>';
}
$panel .= '<h2>' . $e(__('Accusé de réception et signature', 'rapport')) . '</h2>';

$panel .= '<h3>' . $e(__('1. Accusé de réception', 'rapport')) . '</h3>';
if ($report->isReceived()) {
    $panel .= '<p class="rp-ok">' . $e(sprintf(
        __('Réception confirmée le %1$s par %2$s.', 'rapport'),
        Html::convDateTime($report->fields['date_received']),
        (string) $report->fields['received_by']
    )) . '</p>';
} else {
    $panel .= '<form method="post" action="' . $e($self) . '">'
        . '<input type="hidden" name="token" value="' . $e($token) . '">'
        . '<div class="mb-2"><label class="form-label" for="rapport_ack_name">' . $e(__('Votre nom', 'rapport')) . '</label>'
        . '<input class="form-control" id="rapport_ack_name" name="name" maxlength="150" autocomplete="name" value="' . $e($default_name) . '"></div>'
        . '<button type="submit" class="rp-btn-alt" name="confirm" value="1">' . $e(__('J\'accuse réception de ce rapport', 'rapport')) . '</button>'
        . '</form>';
}

$panel .= '<h3>' . $e(__('2. Signature', 'rapport')) . '</h3>';
if ($client !== null) {
    $panel .= '<p class="rp-ok">' . $e(sprintf(
        __('Rapport signé le %1$s par %2$s.', 'rapport'),
        Html::convDateTime($client['date_creation']),
        (string) $client['name']
    )) . '</p>';
    if ($client['decision'] === Signature::DECISION_RESERVATIONS) {
        $panel .= '<p>' . $e(sprintf(__('Avec réserves : %s', 'rapport'), (string) $client['comment'])) . '</p>';
    }
} else {
    $panel .= '<p class="text-muted">' . $e(__('Votre signature vaut accusé de réception. Elle est enregistrée avec la date, l\'heure, votre adresse IP et l\'empreinte du rapport signé.', 'rapport')) . '</p>'
        . '<form method="post" action="' . $e($self) . '" class="rapport-signform">'
        . '<input type="hidden" name="token" value="' . $e($token) . '">'
        . Report::clientSignFields(null, $error !== '' ? (string) ($_POST['signer_name'] ?? '') : $default_name)
        . '<div class="mb-2">' . Signature::padHtml() . '</div>'
        . '<label class="form-check"><input class="form-check-input" type="checkbox" name="signature_consent" value="1" required>'
        . '<span class="form-check-label">' . $e(__('J\'ai pris connaissance de ce rapport et je le signe électroniquement.', 'rapport')) . '</span></label>'
        . '<button type="submit" class="rp-btn-main" name="sign" value="1">' . $e(__('Signer le rapport', 'rapport')) . '</button>'
        . '</form>';
}
$panel .= '</div>';

$toolbar = '<button type="button" onclick="window.print()">' . $e(__('Imprimer / Enregistrer en PDF', 'rapport')) . '</button>'
    . ($client === null ? '<a class="rp-btn rp-secondary" href="#signer">' . $e(__('Accuser réception et signer', 'rapport')) . '</a>' : '');

$head = '<style>' . Signature::padCss() . <<<'CSS'
.rp-signpanel{max-width:794px;box-sizing:border-box;margin:0 auto 48px;background:#fff;border-radius:8px;padding:28px 32px;box-shadow:0 2px 10px rgba(27,35,51,.08);font-size:14px;line-height:1.5;color:#1B2333}
.rp-signpanel h2{font-family:"Space Grotesk",Inter,sans-serif;font-size:22px;margin:0 0 4px}
.rp-signpanel h3{font-size:15px;margin:22px 0 8px}
.rp-signpanel p{margin:0 0 10px}
.rp-signpanel .mb-2{margin-bottom:12px}
.rp-signpanel .text-muted{color:#5B6474}
.rp-signpanel .form-label{display:block;font-weight:600;font-size:13px;margin-bottom:4px}
.rp-signpanel .form-control{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #C5CBD3;border-radius:6px;font:inherit;color:inherit}
.rp-signpanel .form-check{display:flex;gap:8px;align-items:flex-start;margin:6px 0 12px}
.rp-signpanel .form-check-input{margin-top:3px}
.rp-signpanel .rp-btn-main,.rp-signpanel .rp-btn-alt{font:inherit;font-weight:600;border-radius:6px;padding:10px 18px;cursor:pointer}
.rp-signpanel .rp-btn-main{background:#EE7D22;color:#1B2333;border:0}
.rp-signpanel .rp-btn-alt{background:#fff;color:#1B2333;border:1px solid #1B2333}
.rp-signpanel .rapport-pad-import{border-color:#1B2333;color:#1B2333}
.rp-signpanel .rp-ok{color:#146C3A;font-weight:600}
.rp-signpanel .rp-err{background:#FDECEA;color:#b3261e;padding:10px 12px;border-radius:6px}
.rp-signpanel .rp-msg{background:#E7F5EC;color:#146C3A;padding:10px 12px;border-radius:6px}
@media screen and (max-width:820px){.rp-signpanel{border-radius:0;padding:20px}}
CSS
    . '</style><script>' . Signature::padScript() . '</script>';

echo Renderer::document($report->getContent(), $toolbar, $panel, $head);
