<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use GLPIKey;

/**
 * Signatures électroniques d'un rapport.
 *
 * - Intervenant (rédacteur) : en soumettant le rapport.
 * - Valideur (supérieur ou Manager) : en le validant.
 * - Client : après l'envoi, dans GLPI (interface simplifiée) ou par son lien personnel.
 *
 * Le signataire trace sa signature dans le cadre ou importe une image (PNG ou JPG) :
 * le navigateur la recadre, rend son fond transparent et la dessine dans le cadre, qui
 * est envoyé comme un tracé. L'origine (`drawn`, `imported`) est gardée avec la preuve.
 *
 * Chaque signature garde le signataire, son tracé (PNG), la date, l'adresse IP, le
 * navigateur, le moyen (session GLPI ou lien e-mail) et l'empreinte SHA-256 du contenu
 * signé (Report::computeContentHash()). Une signature dont l'empreinte ne correspond plus
 * au contenu est signalée ; le sceau (HMAC avec la clé de GLPI) signale une ligne modifiée
 * directement en base. Une signature annulée (rapport renvoyé en correction) est gardée,
 * marquée « révoquée ».
 */
final class Signature
{
    public const TABLE            = 'glpi_plugin_rapport_signatures';
    public const RECIPIENTS_TABLE = 'glpi_plugin_rapport_recipients';
    public const SAVED_TABLE      = 'glpi_plugin_rapport_usersignatures';

    public const ROLE_AUTHOR    = 'author';
    public const ROLE_VALIDATOR = 'validator';
    public const ROLE_CLIENT    = 'client';

    public const DECISION_APPROVED     = 'approved';
    public const DECISION_RESERVATIONS = 'reservations';

    public const METHOD_SESSION = 'session';
    public const METHOD_LINK    = 'link';

    /** Origine de l'image : tracée dans le cadre, ou image importée par le signataire. */
    public const SOURCE_DRAWN    = 'drawn';
    public const SOURCE_IMPORTED = 'imported';

    /** État d'une signature par rapport au contenu actuel. */
    public const STATE_VALID    = 'valid';
    public const STATE_OUTDATED = 'outdated';
    public const STATE_ALTERED  = 'altered';

    /** Taille maximale du PNG reçu (octets, après décodage). */
    private const MAX_BYTES = 400000;

    /** @return array<string, string> */
    public static function roles(): array
    {
        return [
            self::ROLE_AUTHOR    => __('Intervenant', 'rapport'),
            self::ROLE_VALIDATOR => __('Valideur', 'rapport'),
            self::ROLE_CLIENT    => __('Client', 'rapport'),
        ];
    }

    /** Origine déclarée par le formulaire (champ `signature_source`) : `imported`, sinon `drawn`. */
    public static function source(string $value): string
    {
        return $value === self::SOURCE_IMPORTED ? self::SOURCE_IMPORTED : self::SOURCE_DRAWN;
    }

    // ------------------------------------------------------------------
    // Tracé
    // ------------------------------------------------------------------

    /**
     * Contrôle et normalise le tracé reçu du navigateur : PNG en data URL, taille
     * raisonnable, au moins quelques points d'encre. L'image est redessinée par GD,
     * ce qui retire tout contenu autre que les pixels.
     *
     * @return string|null data URL PNG propre, ou null si le tracé est absent ou invalide
     */
    public static function sanitizeImage(string $data_url): ?string
    {
        $prefix = 'data:image/png;base64,';
        if (!str_starts_with($data_url, $prefix) || strlen($data_url) > intdiv(self::MAX_BYTES * 4, 3) + 100) {
            return null;
        }
        $binary = base64_decode(substr($data_url, strlen($prefix)), true);
        if ($binary === false || strlen($binary) > self::MAX_BYTES || !str_starts_with($binary, "\x89PNG")) {
            return null;
        }
        $source = @imagecreatefromstring($binary);
        if ($source === false) {
            return null;
        }
        $width  = imagesx($source);
        $height = imagesy($source);
        if ($width < 100 || $width > 3000 || $height < 40 || $height > 1500) {
            return null;
        }

        // Au moins 30 points d'encre (pixels non transparents) sur un échantillon.
        $ink       = 0;
        $truecolor = imageistruecolor($source);
        $step      = max(1, intdiv(min($width, $height), 150));
        for ($y = 0; $y < $height && $ink < 30; $y += $step) {
            for ($x = 0; $x < $width && $ink < 30; $x += $step) {
                $color = imagecolorat($source, $x, $y);
                $alpha = $truecolor ? ($color >> 24) & 0x7F : imagecolorsforindex($source, $color)['alpha'];
                if ($alpha < 100) {
                    $ink++;
                }
            }
        }
        if ($ink < 30) {
            return null;
        }

        $clean = imagecreatetruecolor($width, $height);
        imagealphablending($clean, false);
        imagesavealpha($clean, true);
        imagefill($clean, 0, 0, imagecolorallocatealpha($clean, 255, 255, 255, 127));
        imagealphablending($clean, true);
        imagecopy($clean, $source, 0, 0, 0, 0, $width, $height);
        imagealphablending($clean, false);

        ob_start();
        imagepng($clean, null, 9);
        $png = (string) ob_get_clean();

        return $png !== '' ? $prefix . base64_encode($png) : null;
    }

    // ------------------------------------------------------------------
    // Enregistrement et lecture
    // ------------------------------------------------------------------

    /**
     * Enregistre une signature. Le tracé doit avoir été contrôlé (sanitizeImage()).
     *
     * @param array{users_id?: int, name: string, function?: string, email?: string, method: string,
     *              recipients_id?: int, decision?: string, comment?: string, image_source?: string} $signer
     */
    public static function record(Report $report, string $role, string $image, string $document_hash, array $signer): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = [
            'reports_id'    => $report->getID(),
            'role'          => $role,
            'users_id'      => (int) ($signer['users_id'] ?? 0),
            'recipients_id' => (int) ($signer['recipients_id'] ?? 0),
            'name'          => mb_substr(trim($signer['name']), 0, 255),
            'function'      => mb_substr(trim((string) ($signer['function'] ?? '')), 0, 255),
            'email'         => mb_substr(trim((string) ($signer['email'] ?? '')), 0, 255),
            'decision'      => ($signer['decision'] ?? '') === self::DECISION_RESERVATIONS ? self::DECISION_RESERVATIONS : self::DECISION_APPROVED,
            'comment'       => mb_substr(trim((string) ($signer['comment'] ?? '')), 0, 5000),
            'image'         => $image,
            'image_source'  => self::source((string) ($signer['image_source'] ?? '')),
            'method'        => $signer['method'] === self::METHOD_LINK ? self::METHOD_LINK : self::METHOD_SESSION,
            'document_hash' => $document_hash,
            'ip_address'    => self::clientIp(),
            'user_agent'    => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'signed_utc'    => gmdate('Y-m-d\TH:i:s\Z'),
            'is_revoked'    => 0,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];
        $row['seal'] = self::seal($row);

        return $DB->insert(self::TABLE, $row) !== false;
    }

    /**
     * Signatures d'un rapport, dans l'ordre du circuit.
     *
     * @return list<array<string, mixed>>
     */
    public static function forReport(int $reports_id, bool $with_revoked = false): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($reports_id <= 0) {
            return [];
        }
        $where = ['reports_id' => $reports_id];
        if (!$with_revoked) {
            $where['is_revoked'] = 0;
        }
        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'id ASC']) as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Signature en vigueur pour un rôle, ou null. @return array<string, mixed>|null */
    public static function active(int $reports_id, string $role): ?array
    {
        foreach (array_reverse(self::forReport($reports_id)) as $row) {
            if ($row['role'] === $role) {
                return $row;
            }
        }
        return null;
    }

    /** Annule les signatures en vigueur d'un rôle (rapport renvoyé en correction). */
    public static function revoke(int $reports_id, string $role): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(self::TABLE, [
            'is_revoked'   => 1,
            'date_revoked' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['reports_id' => $reports_id, 'role' => $role, 'is_revoked' => 0]);
    }

    public static function deleteForReport(int $reports_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, ['reports_id' => $reports_id]);
        $DB->delete(self::RECIPIENTS_TABLE, ['reports_id' => $reports_id]);
    }

    /**
     * Valide si le sceau est intact et si l'empreinte signée est celle du contenu actuel.
     *
     * @param array<string, mixed> $row
     */
    public static function state(array $row, string $content_hash): string
    {
        if (!hash_equals(self::seal($row), (string) ($row['seal'] ?? ''))) {
            return self::STATE_ALTERED;
        }
        return hash_equals((string) $row['document_hash'], $content_hash) ? self::STATE_VALID : self::STATE_OUTDATED;
    }

    /**
     * Sceau d'une signature : HMAC-SHA256 de ses champs avec la clé de GLPI (fichier
     * glpicrypt.key, hors base). Sans clé lisible : simple SHA-256.
     *
     * L'origine de l'image n'entre dans le sceau que pour une image importée : les
     * signatures tracées, dont celles d'avant la 2.3, gardent le même sceau.
     *
     * @param array<string, mixed> $row
     */
    private static function seal(array $row): string
    {
        $fields = [
            (int) $row['reports_id'],
            (string) $row['role'],
            (int) $row['users_id'],
            (int) $row['recipients_id'],
            (string) $row['name'],
            (string) $row['function'],
            (string) $row['email'],
            (string) $row['decision'],
            (string) $row['comment'],
            hash('sha256', (string) $row['image']),
            (string) $row['method'],
            (string) $row['document_hash'],
            (string) $row['ip_address'],
            (string) $row['signed_utc'],
        ];
        if (($row['image_source'] ?? self::SOURCE_DRAWN) !== self::SOURCE_DRAWN) {
            $fields[] = 'image_source=' . $row['image_source'];
        }
        $payload = implode("\n", $fields);
        try {
            $key = (new GLPIKey())->get();
        } catch (\Throwable) {
            $key = null;
        }
        return $key !== null && $key !== ''
            ? hash_hmac('sha256', $payload, $key)
            : hash('sha256', $payload);
    }

    /** Adresse du poste : celle vue par le serveur, et celle transmise par le proxy s'il y en a un. */
    private static function clientIp(): string
    {
        $remote    = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if ($forwarded !== '' && $forwarded !== $remote && filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
            return mb_substr(sprintf('%s (via %s)', $forwarded, $remote), 0, 100);
        }
        return mb_substr($remote, 0, 100);
    }

    // ------------------------------------------------------------------
    // Signature mémorisée (intervenants et valideurs)
    // ------------------------------------------------------------------

    /**
     * Signature mémorisée d'un utilisateur et son origine (tracée ou importée).
     *
     * @return array{image: string, source: string} image vide si rien n'est mémorisé
     */
    public static function savedSignature(int $users_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $none = ['image' => '', 'source' => self::SOURCE_DRAWN];
        if ($users_id <= 0) {
            return $none;
        }
        $row = $DB->request(['FROM' => self::SAVED_TABLE, 'WHERE' => ['users_id' => $users_id], 'LIMIT' => 1])->current();
        return is_array($row)
            ? ['image' => (string) $row['image'], 'source' => self::source((string) ($row['image_source'] ?? ''))]
            : $none;
    }

    public static function saveImage(int $users_id, string $image, string $source = self::SOURCE_DRAWN): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($users_id <= 0 || $image === '') {
            return;
        }
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $DB->updateOrInsert(
            self::SAVED_TABLE,
            ['image' => $image, 'image_source' => self::source($source), 'date_mod' => $now],
            ['users_id' => $users_id]
        );
    }

    // ------------------------------------------------------------------
    // Destinataires : un lien personnel par destinataire de l'envoi
    // ------------------------------------------------------------------

    /** Jeton du destinataire (créé au premier envoi, repris aux renvois). */
    public static function recipientToken(int $reports_id, int $users_id, string $email): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $email = mb_strtolower(trim($email));
        $where = ['reports_id' => $reports_id, 'users_id' => $users_id, 'email' => $email];
        $row   = $DB->request(['FROM' => self::RECIPIENTS_TABLE, 'WHERE' => $where, 'LIMIT' => 1])->current();
        if (is_array($row)) {
            return (string) $row['token'];
        }
        $token = bin2hex(random_bytes(32));
        $DB->insert(self::RECIPIENTS_TABLE, $where + [
            'token'         => $token,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
        return $token;
    }

    /** @return array<string, mixed>|null */
    public static function recipientByToken(string $token): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $DB->request(['FROM' => self::RECIPIENTS_TABLE, 'WHERE' => ['token' => $token], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    // ------------------------------------------------------------------
    // Zone de signature (formulaires GLPI et page publique)
    // ------------------------------------------------------------------

    /**
     * Zone de signature : canevas, boutons « Importer une image » et « Effacer », champs
     * cachés `signature_image` (rempli à l'envoi du formulaire) et `signature_source`
     * (`drawn` ou `imported`). $saved : signature mémorisée, redessinée d'office ;
     * $saved_source : son origine.
     */
    public static function padHtml(string $saved = '', string $saved_source = self::SOURCE_DRAWN): string
    {
        $e        = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $imported = $saved !== '' && $saved_source === self::SOURCE_IMPORTED;
        $import   = __('Importer une image', 'rapport');
        $replace  = __('Remplacer l\'image', 'rapport');
        $icon     = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/><path d="M7 9l5-5 5 5"/><path d="M12 4v12"/></svg>';

        return '<div class="rapport-pad' . ($imported ? ' is-imported' : '') . '" data-rapport-pad'
            . ($saved !== '' ? ' data-saved="' . $e($saved) . '"' : '')
            . ' data-empty-message="' . $e(__('Merci de signer dans le cadre avant de valider.', 'rapport')) . '"'
            . ' data-import-error="' . $e(__('Image refusée : choisissez un PNG ou un JPG de 2 Mo au plus, où la signature est lisible.', 'rapport')) . '"'
            . ' data-label-import="' . $e($import) . '" data-label-replace="' . $e($replace) . '">'
            . '<div class="rapport-pad-frame">'
            . '<canvas class="rapport-pad-canvas" role="img" aria-label="' . $e(__('Zone de signature', 'rapport')) . '"></canvas>'
            . '<span class="rapport-pad-chip">' . $e(__('Image importée · fond blanc retiré', 'rapport')) . '</span>'
            . '</div>'
            . '<div class="rapport-pad-error" role="alert" hidden></div>'
            . '<div class="rapport-pad-bar"><span>' . $e(__('Signez dans le cadre (souris, doigt ou stylet) ou importez une image de votre signature (PNG ou JPG).', 'rapport')) . '</span>'
            . '<button type="button" class="rapport-pad-import" data-pad-import>' . $icon . '<span data-pad-import-label>' . $e($imported ? $replace : $import) . '</span></button>'
            . '<button type="button" class="rapport-pad-clear" data-pad-clear>' . $e(__('Effacer', 'rapport')) . '</button></div>'
            . '<input type="file" accept="image/png,image/jpeg" hidden tabindex="-1" aria-hidden="true" data-pad-file>'
            . '<input type="hidden" name="signature_image" value="" data-pad-input>'
            . '<input type="hidden" name="signature_source" value="' . ($imported ? self::SOURCE_IMPORTED : self::SOURCE_DRAWN) . '" data-pad-source>'
            . '</div>';
    }

    public static function padCss(): string
    {
        return '.rapport-pad{max-width:560px}'
            . '.rapport-pad-frame{position:relative}'
            . '.rapport-pad-canvas{display:block;width:100%;height:180px;background:#fff;border:1px dashed #9AA2AF;border-radius:8px;touch-action:none;cursor:crosshair}'
            . '.rapport-pad.is-imported .rapport-pad-canvas{border-style:solid}'
            . '.rapport-pad-chip{display:none;position:absolute;top:8px;left:10px;background:#E8EEF9;color:#2f3f64;font-size:12px;font-weight:600;line-height:1.5;padding:2px 9px;border-radius:999px;pointer-events:none}'
            . '.rapport-pad.is-imported .rapport-pad-chip{display:inline-block}'
            . '.rapport-pad-error{margin-top:6px;background:#FDECEA;color:#b3261e;font-size:13px;padding:8px 10px;border-radius:6px}'
            . '.rapport-pad-error[hidden]{display:none}'
            . '.rapport-pad-bar{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:6px;font-size:12px;color:#5B6474}'
            . '.rapport-pad-bar>span{flex:1}'
            . '.rapport-pad-import{display:inline-flex;align-items:center;gap:5px;background:#fff;border:1px solid #3a5693;border-radius:6px;padding:3px 10px;font-size:12px;font-weight:600;color:#3a5693;cursor:pointer;white-space:nowrap}'
            . '.rapport-pad-clear{background:none;border:1px solid #C5CBD3;border-radius:6px;padding:3px 10px;font-size:12px;color:#1B2333;cursor:pointer;white-space:nowrap}'
            . '.rapport-pad.is-missing .rapport-pad-canvas{border-color:#b3261e;border-style:solid}';
    }

    /**
     * Comportement des zones de signature de la page (sans dépendance).
     *
     * Image importée : PNG ou JPG de 2 Mo au plus. Le fond (luminance du papier, prise au
     * 75e centile) devient transparent, l'encre garde sa couleur, l'image est recadrée sur
     * l'encre puis dessinée dans le cadre. Le serveur reçoit le cadre, comme un tracé.
     */
    public static function padScript(): string
    {
        return <<<'JS'
(function () {
    var MAX_FILE = 2 * 1024 * 1024;
    var MAX_SIDE = 1600;

    // Fond rendu transparent et recadrage sur l'encre ; null si l'image n'a pas de signature lisible.
    function prepareImport(img) {
        var k = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
        var w = Math.max(1, Math.round(img.naturalWidth * k));
        var h = Math.max(1, Math.round(img.naturalHeight * k));
        var work = document.createElement('canvas');
        work.width = w;
        work.height = h;
        var wc = work.getContext('2d');
        wc.fillStyle = '#fff';
        wc.fillRect(0, 0, w, h);
        wc.drawImage(img, 0, 0, w, h);
        var data = wc.getImageData(0, 0, w, h);
        var px = data.data;
        var sample = [];
        var step = Math.max(1, Math.floor(w * h / 40000));
        for (var i = 0; i < w * h; i += step) {
            sample.push(0.299 * px[i * 4] + 0.587 * px[i * 4 + 1] + 0.114 * px[i * 4 + 2]);
        }
        sample.sort(function (a, b) { return a - b; });
        var paper = sample[Math.floor(sample.length * 0.75)];
        if (paper < 110) { return null; }
        var hi = paper - 30;
        var lo = Math.max(0, paper - 120);
        var minX = w, minY = h, maxX = -1, maxY = -1, ink = 0;
        for (var y = 0; y < h; y++) {
            for (var x = 0; x < w; x++) {
                var p = (y * w + x) * 4;
                var l = 0.299 * px[p] + 0.587 * px[p + 1] + 0.114 * px[p + 2];
                var a = l >= hi ? 0 : (l <= lo ? 255 : Math.round(255 * (hi - l) / (hi - lo)));
                if (a === 0) {
                    px[p] = px[p + 1] = px[p + 2] = px[p + 3] = 0;
                    continue;
                }
                px[p + 3] = a;
                if (a > 60) {
                    ink++;
                    if (x < minX) { minX = x; }
                    if (x > maxX) { maxX = x; }
                    if (y < minY) { minY = y; }
                    if (y > maxY) { maxY = y; }
                }
            }
        }
        if (ink < 30) { return null; }
        wc.putImageData(data, 0, 0);
        var m = Math.round(Math.max(maxX - minX, maxY - minY) * 0.04) + 2;
        minX = Math.max(0, minX - m);
        minY = Math.max(0, minY - m);
        maxX = Math.min(w - 1, maxX + m);
        maxY = Math.min(h - 1, maxY + m);
        var crop = document.createElement('canvas');
        crop.width = maxX - minX + 1;
        crop.height = maxY - minY + 1;
        crop.getContext('2d').drawImage(work, minX, minY, crop.width, crop.height, 0, 0, crop.width, crop.height);
        return crop;
    }

    function setup(root) {
        if (root.dataset.ready) { return; }
        root.dataset.ready = '1';
        var canvas = root.querySelector('canvas');
        var input = root.querySelector('[data-pad-input]');
        var source = root.querySelector('[data-pad-source]');
        var file = root.querySelector('[data-pad-file]');
        var importButton = root.querySelector('[data-pad-import]');
        var importLabel = root.querySelector('[data-pad-import-label]');
        var errorBox = root.querySelector('.rapport-pad-error');
        var ctx = canvas.getContext('2d');
        var ratio = Math.max(window.devicePixelRatio || 1, 1);
        var width = canvas.offsetWidth || 560;
        var height = canvas.offsetHeight || 180;
        var inked = false;
        var drawing = false;
        canvas.width = Math.round(width * ratio);
        canvas.height = Math.round(height * ratio);
        ctx.scale(ratio, ratio);
        ctx.lineWidth = 2.4;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.strokeStyle = '#1B2333';
        function point(event) {
            var box = canvas.getBoundingClientRect();
            return { x: (event.clientX - box.left) * width / box.width, y: (event.clientY - box.top) * height / box.height };
        }
        canvas.addEventListener('pointerdown', function (event) {
            event.preventDefault();
            drawing = true;
            canvas.setPointerCapture(event.pointerId);
            var p = point(event);
            ctx.beginPath();
            ctx.moveTo(p.x, p.y);
            ctx.lineTo(p.x + 0.1, p.y + 0.1);
            ctx.stroke();
            inked = true;
            root.classList.remove('is-missing');
            showError('');
        });
        canvas.addEventListener('pointermove', function (event) {
            if (!drawing) { return; }
            var p = point(event);
            ctx.lineTo(p.x, p.y);
            ctx.stroke();
        });
        ['pointerup', 'pointercancel'].forEach(function (name) {
            canvas.addEventListener(name, function () { drawing = false; });
        });
        function drawFitted(picture, fill) {
            var scale = Math.min(width * fill / picture.width, height * fill / picture.height);
            var w = picture.width * scale, h = picture.height * scale;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(picture, (width - w) / 2, (height - h) / 2, w, h);
        }
        function setImported(on) {
            root.classList.toggle('is-imported', on);
            source.value = on ? 'imported' : 'drawn';
            importLabel.textContent = on ? root.dataset.labelReplace : root.dataset.labelImport;
        }
        function showError(message) {
            errorBox.textContent = message || '';
            errorBox.hidden = !message;
        }
        function clearPad() {
            ctx.clearRect(0, 0, width, height);
            inked = false;
            input.value = '';
        }
        function refuse() {
            showError(root.dataset.importError);
        }
        root.querySelector('[data-pad-clear]').addEventListener('click', function () {
            clearPad();
            setImported(false);
            showError('');
        });
        importButton.addEventListener('click', function () { file.click(); });
        file.addEventListener('change', function () {
            var chosen = file.files && file.files[0];
            file.value = '';
            if (!chosen) { return; }
            if (!/^image\/(png|jpeg)$/.test(chosen.type) || chosen.size > MAX_FILE) {
                refuse();
                return;
            }
            var reader = new FileReader();
            reader.onerror = refuse;
            reader.onload = function () {
                var img = new Image();
                img.onerror = refuse;
                img.onload = function () {
                    var crop = prepareImport(img);
                    if (!crop) {
                        refuse();
                        return;
                    }
                    clearPad();
                    drawFitted(crop, 0.92);
                    inked = true;
                    showError('');
                    root.classList.remove('is-missing');
                    setImported(true);
                };
                img.src = reader.result;
            };
            reader.readAsDataURL(chosen);
        });
        if (root.dataset.saved) {
            var img = new Image();
            img.onload = function () {
                drawFitted(img, 1);
                inked = true;
            };
            img.src = root.dataset.saved;
        }
        var form = root.closest('form');
        if (form) {
            form.addEventListener('submit', function (event) {
                if (!inked) {
                    event.preventDefault();
                    root.classList.add('is-missing');
                    window.alert(root.dataset.emptyMessage);
                    return;
                }
                input.value = canvas.toDataURL('image/png');
            });
        }
    }
    function init() { document.querySelectorAll('[data-rapport-pad]').forEach(setup); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
JS;
    }
}
