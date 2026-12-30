<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page du client ouverte depuis le lien reçu par e-mail (page publique, sans session) :
 * lecture du rapport et, s'il le souhaite, accusé de réception.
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

/** @var array $CFG_GLPI */
global $CFG_GLPI;

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$found = Plugin::isPluginActive('rapport') ? Report::findByToken($token) : null;
$self  = $CFG_GLPI['root_doc'] . '/plugins/rapport/front/ack.php?token=' . rawurlencode($token);

if ($found !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['confirm'])) {
    Report::acknowledgeByToken($token, (string) ($_POST['name'] ?? ''));
    Html::redirect($self . '&done=receipt#reception', 303);
}

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
// L'adresse contient le jeton : elle ne part vers aucun autre site. Pas « no-referrer » : le
// navigateur enverrait « Origin: null » avec le formulaire, que GLPI refuse sur un site en HTTP.
header('Referrer-Policy: same-origin');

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

// Panneau sous le rapport : accusé de réception, facultatif.
$panel = '<div class="rp-ackpanel" id="reception">';
if ((string) ($_GET['done'] ?? '') === 'receipt' && $report->isReceived()) {
    $panel .= '<p class="rp-msg" role="status">' . $e(__('Merci : la réception du rapport est enregistrée.', 'rapport')) . '</p>';
}
$panel .= '<h2>' . $e(__('Accusé de réception', 'rapport')) . '</h2>';
if ($report->isReceived()) {
    $panel .= '<p class="rp-ok">' . $e(sprintf(
        __('Réception confirmée le %1$s par %2$s.', 'rapport'),
        Html::convDateTime($report->fields['date_received']),
        (string) $report->fields['received_by']
    )) . '</p>';
} else {
    $panel .= '<p class="text-muted">' . $e(__('Facultatif : vous pouvez nous indiquer que vous avez bien reçu ce rapport.', 'rapport')) . '</p>'
        . '<form method="post" action="' . $e($self) . '">'
        . '<input type="hidden" name="token" value="' . $e($token) . '">'
        . '<div class="mb-2"><label class="form-label" for="rapport_ack_name">' . $e(__('Votre nom', 'rapport')) . '</label>'
        . '<input class="form-control" id="rapport_ack_name" name="name" maxlength="150" autocomplete="name" value="' . $e($default_name) . '"></div>'
        . '<button type="submit" class="rp-btn-alt" name="confirm" value="1">' . $e(__('J\'accuse réception de ce rapport', 'rapport')) . '</button>'
        . '</form>';
}
$panel .= '</div>';

$toolbar = '<button type="button" onclick="window.print()">' . $e(__('Imprimer / Enregistrer en PDF', 'rapport')) . '</button>';

$head = <<<'CSS'
<style>
.rp-ackpanel{max-width:794px;box-sizing:border-box;margin:0 auto 48px;background:#fff;border-radius:8px;padding:28px 32px;box-shadow:0 2px 10px rgba(27,35,51,.08);font-size:14px;line-height:1.5;color:#1B2333}
.rp-ackpanel h2{font-family:"Space Grotesk",Inter,sans-serif;font-size:22px;margin:0 0 4px}
.rp-ackpanel p{margin:0 0 10px}
.rp-ackpanel .mb-2{margin-bottom:12px}
.rp-ackpanel .text-muted{color:#5B6474}
.rp-ackpanel .form-label{display:block;font-weight:600;font-size:13px;margin-bottom:4px}
.rp-ackpanel .form-control{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #C5CBD3;border-radius:6px;font:inherit;color:inherit}
.rp-ackpanel .rp-btn-alt{font:inherit;font-weight:600;border-radius:6px;padding:10px 18px;cursor:pointer;background:#fff;color:#1B2333;border:1px solid #1B2333}
.rp-ackpanel .rp-ok{color:#146C3A;font-weight:600}
.rp-ackpanel .rp-msg{background:#E7F5EC;color:#146C3A;padding:10px 12px;border-radius:6px}
@media screen and (max-width:820px){.rp-ackpanel{border-radius:0;padding:20px}}
</style>
CSS;

echo Renderer::document($report->getContent(), $toolbar, $panel, $head);
