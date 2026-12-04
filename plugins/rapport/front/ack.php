<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Confirmation de réception par le client (page publique, sans session).
 *
 * Le lien reçu par e-mail affiche une page avec un bouton : la confirmation
 * n'est enregistrée qu'au clic (POST), pour que les antivirus de messagerie
 * qui ouvrent les liens ne confirment pas à la place du client.
 * Le jeton (64 caractères hexadécimaux aléatoires) est le seul secret.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Rapport\Report;

$token  = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$report = null;
$done   = false;

if (Plugin::isPluginActive('rapport') && preg_match('/^[a-f0-9]{64}$/', $token)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['confirm'])) {
        $report = Report::acknowledgeByToken($token, (string) ($_POST['name'] ?? ''));
        $done   = $report !== null;
    } else {
        $candidate = new Report();
        if ($candidate->getFromDBByCrit(['ack_token' => $token])) {
            $report = $candidate;
        }
    }
}

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>' . $e(__('Confirmation de réception', 'rapport')) . '</title>'
    . '<style>body{font-family:Montserrat,system-ui,sans-serif;background:#faf7f4;color:#111111;margin:0;padding:16px}'
    . '.card{max-width:32rem;margin:10vh auto;background:#fff;border-radius:8px;padding:24px;box-shadow:0 2px 8px rgba(0,0,0,.08)}'
    . 'input{width:100%;padding:8px;margin:8px 0 16px;box-sizing:border-box;border:1px solid #ccd;border-radius:4px}'
    . 'button{background:#a85a25;color:#fff;border:0;border-radius:4px;padding:10px 16px;font-size:1rem;cursor:pointer}'
    . '.ok{color:#4d704c}</style></head><body><div class="card">';

if ($report === null) {
    echo '<h1>' . $e(__('Lien invalide', 'rapport')) . '</h1>'
        . '<p>' . $e(__('Ce lien de confirmation est invalide ou a expiré.', 'rapport')) . '</p>';
} elseif ((int) $report->fields['status'] === Report::STATUS_RECEIVED) {
    echo '<h1 class="ok">' . $e(__('Réception confirmée', 'rapport')) . '</h1>'
        . '<p>' . $e(sprintf(__('Merci. La réception du rapport « %s » est enregistrée.', 'rapport'), (string) $report->fields['name'])) . '</p>';
} elseif ((int) $report->fields['status'] === Report::STATUS_SENT) {
    echo '<h1>' . $e(__('Confirmer la réception', 'rapport')) . '</h1>'
        . '<p>' . $e(sprintf(__('Rapport : « %s »', 'rapport'), (string) $report->fields['name'])) . '</p>'
        . '<form method="post">'
        . '<input type="hidden" name="token" value="' . $e($token) . '">'
        . '<label for="name">' . $e(__('Votre nom', 'rapport')) . '</label>'
        . '<input id="name" name="name" maxlength="150" autocomplete="name">'
        . '<button type="submit" name="confirm" value="1">' . $e(__('Je confirme avoir reçu ce rapport', 'rapport')) . '</button>'
        . '</form>';
} else {
    echo '<h1>' . $e(__('Lien invalide', 'rapport')) . '</h1>'
        . '<p>' . $e(__('Ce rapport n\'est pas en attente de confirmation.', 'rapport')) . '</p>';
}

echo '</div></body></html>';
