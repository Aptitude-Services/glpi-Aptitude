<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Gestion des images personnalisées : validation des envois, stockage et diffusion.
 *
 * Les fichiers sont stockés dans GLPI_PLUGIN_DOC_DIR/custombranding (par défaut
 * « files/_plugins/custombranding »), hors du dossier du plugin : ils survivent
 * donc aux mises à jour et ne sont jamais servis directement par le serveur web.
 *
 * Chaque emplacement (« slot ») possède un nom de fichier imposé :
 * « <emplacement>.<extension> ». Le nom fourni par l'utilisateur n'est jamais
 * utilisé, ce qui exclut toute tentative de path traversal.
 */
class PluginCustombrandingImage
{
    /** Largeur / hauteur maximale acceptée, en pixels. */
    public const MAX_DIMENSION = 6000;

    /** Emplacements : extensions autorisées et taille maximale (octets). */
    private const SLOTS = [
        'logo_main' => [
            'extensions' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'],
            'max_size'   => 2097152, // 2 Mio
        ],
        'logo_reduced' => [
            'extensions' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'],
            'max_size'   => 2097152,
        ],
        'login_logo' => [
            'extensions' => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'],
            'max_size'   => 2097152,
        ],
        'login_background' => [
            'extensions' => ['png', 'jpg', 'jpeg', 'webp', 'svg'],
            'max_size'   => 5242880, // 5 Mio
        ],
        'login_illustration' => [
            'extensions' => ['png', 'jpg', 'jpeg', 'webp', 'svg'],
            'max_size'   => 5242880,
        ],
        'favicon' => [
            'extensions' => ['ico', 'png', 'gif', 'svg'],
            'max_size'   => 524288, // 512 Kio
        ],
    ];

    /** Emplacements qu'une entité peut personnaliser (les autres restent communs à toutes). */
    public const ENTITY_SLOTS = ['logo_main', 'logo_reduced'];

    /** @var int[]|null Entités qui ont un logo (cache de la requête, vidé à chaque envoi ou suppression). */
    private static $entities_cache = null;

    /**
     * Types MIME acceptés après détection du contenu réel (finfo), par extension.
     * Le type MIME déclaré par le navigateur n'est jamais pris en compte.
     */
    private const ACCEPTED_MIME_TYPES = [
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'ico'  => ['image/vnd.microsoft.icon', 'image/x-icon', 'image/ico', 'image/icon', 'image/x-ico'],
        // Selon la version de libmagic, un SVG sans prologue XML peut être détecté
        // comme du texte : son contenu est de toute façon analysé par validateSvg().
        'svg'  => ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain'],
    ];

    /** Type MIME envoyé au navigateur, déterminé uniquement par l'extension stockée. */
    private const CONTENT_TYPES = [
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'ico'  => 'image/x-icon',
        'svg'  => 'image/svg+xml',
    ];

    /** Type attendu par getimagesize() pour les formats matriciels. */
    private const IMAGE_TYPES = [
        'png'  => IMAGETYPE_PNG,
        'jpg'  => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'gif'  => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
        'ico'  => IMAGETYPE_ICO,
    ];

    /**
     * Motifs interdits dans un SVG (scripts, gestionnaires d'événements,
     * entités XML, ressources externes…). Défense en profondeur : les SVG sont
     * de plus servis avec une politique CSP « sandbox ».
     */
    private const SVG_FORBIDDEN_PATTERNS = [
        '/<\s*script/i',
        '/<\s*foreignObject/i',
        '/<\s*(iframe|embed|object|audio|video|canvas|handler|listener)\b/i',
        // Un DOCTYPE simple (exports Illustrator) est toléré, pas un sous-ensemble interne « [ … ] ».
        '/<!DOCTYPE[^>]*\[/i',
        '/<!ENTITY/i',
        '/<\?xml-stylesheet/i',
        '/[\s\/]on[a-z]+\s*=/i',
        '/(java|vb)script\s*:/i',
        '/data\s*:\s*text\/html/i',
        '/@import/i',
        '/href\s*=\s*+["\']\s*+(?!#|data:image\/)/i',
        // Quantificateurs possessifs : pas de retour arrière qui rejetterait url("#degrade").
        '/url\s*\(\s*+["\']?+\s*+(?!#|data:image\/)/i',
    ];

    /**
     * Liste des emplacements (sans libellés : utilisable à chaque requête).
     *
     * @return string[]
     */
    public static function getSlotKeys(): array
    {
        return array_keys(self::SLOTS);
    }

    /**
     * Emplacements avec libellés et aides traduits, pour le formulaire.
     *
     * @return array<string, array{extensions: string[], max_size: int, label: string, help: string}>
     */
    public static function getSlots(): array
    {
        $texts = [
            'logo_main' => [
                __('Main logo', 'custombranding'),
                __('Expanded menu, 100 × 55 px.', 'custombranding'),
            ],
            'logo_reduced' => [
                __('Reduced logo', 'custombranding'),
                __('Collapsed menu, 40 × 40 px.', 'custombranding'),
            ],
            'login_logo' => [
                __('Login page logo', 'custombranding'),
                __('Above the login form, 70 px high.', 'custombranding'),
            ],
            'login_background' => [
                __('Login page background', 'custombranding'),
                '',
            ],
            'login_illustration' => [
                __('Login page illustration', 'custombranding'),
                __('Left panel of the two-column layout, about 900 × 1100 px. Default: support technician.', 'custombranding'),
            ],
            'favicon' => [
                __('Favicon', 'custombranding'),
                __('Browser tab, 32 × 32 px.', 'custombranding'),
            ],
        ];

        $slots = [];
        foreach (self::SLOTS as $slot => $meta) {
            $slots[$slot] = $meta + [
                'label' => $texts[$slot][0],
                'help'  => $texts[$slot][1],
            ];
        }
        return $slots;
    }

    /**
     * Explication d'un emplacement : où il s'affiche, formats et taille acceptés.
     *
     * @param array $meta Emplacement (getSlots())
     *
     * @return string texte brut
     */
    public static function getHint(array $meta): string
    {
        return trim($meta['help'] . ' ' . sprintf(
            __('%1$s – max. %2$s', 'custombranding'),
            strtoupper(implode(', ', $meta['extensions'])),
            Toolbox::getSize($meta['max_size'])
        ));
    }

    /**
     * @param mixed $slot
     *
     * @return bool
     */
    public static function isValidSlot($slot): bool
    {
        return is_string($slot) && isset(self::SLOTS[$slot]);
    }

    /**
     * Emplacement qu'une entité peut personnaliser (logos de la barre latérale) ?
     *
     * @param mixed $slot
     *
     * @return bool
     */
    public static function isValidEntitySlot($slot): bool
    {
        return is_string($slot) && in_array($slot, self::ENTITY_SLOTS, true);
    }

    /**
     * Dossier de stockage, hors du dossier du plugin.
     *
     * @return string
     */
    public static function getStorageDir(): string
    {
        return GLPI_PLUGIN_DOC_DIR . '/' . PluginCustombrandingToolbox::PLUGIN_KEY;
    }

    /**
     * Dossier des logos propres aux entités : « entities/<id>/<emplacement>.<extension> ».
     *
     * @return string
     */
    public static function getEntitiesDir(): string
    {
        return self::getStorageDir() . '/entities';
    }

    /**
     * Dossier des logos d'une entité (l'identifiant est un entier : aucun chemin ne vient de l'utilisateur).
     *
     * @param int $entities_id
     *
     * @return string
     */
    public static function getEntityDir(int $entities_id): string
    {
        return self::getEntitiesDir() . '/' . $entities_id;
    }

    /**
     * Crée le dossier de stockage si besoin et vérifie qu'il est accessible en écriture.
     *
     * @return bool
     */
    public static function ensureStorageDir(): bool
    {
        return self::ensureDir(self::getStorageDir());
    }

    /**
     * Crée un dossier si besoin et vérifie qu'il est accessible en écriture.
     *
     * @param string $dir
     *
     * @return bool
     */
    private static function ensureDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        return is_writable($dir);
    }

    /**
     * Identifiants des entités qui ont au moins un logo à elles.
     * Lecture du disque seulement : sans logo d'entité, aucun accès à la base.
     *
     * @return int[]
     */
    public static function getEntitiesWithImages(): array
    {
        if (self::$entities_cache !== null) {
            return self::$entities_cache;
        }

        $ids     = [];
        $entries = is_dir(self::getEntitiesDir()) ? scandir(self::getEntitiesDir()) : false;
        foreach ($entries !== false ? $entries : [] as $entry) {
            if (preg_match('/^\d+$/', $entry) !== 1) {
                continue;
            }
            foreach (self::ENTITY_SLOTS as $slot) {
                if (self::getStoredPath($slot, (int) $entry) !== null) {
                    $ids[] = (int) $entry;
                    break;
                }
            }
        }

        return self::$entities_cache = $ids;
    }

    /**
     * Chemin réel du fichier d'un emplacement, ou null s'il n'existe pas.
     *
     * Le nom de fichier provient de la configuration et doit respecter le format
     * « <emplacement>.<extension autorisée> » ; le chemin résolu doit en outre
     * rester dans le dossier de stockage (protection contre le path traversal).
     * Pour une entité, le fichier est cherché sous chacune des extensions autorisées.
     *
     * @param string   $slot
     * @param int|null $entities_id Entité propriétaire du logo, null pour le logo général
     *
     * @return string|null
     */
    public static function getStoredPath(string $slot, ?int $entities_id = null): ?string
    {
        if ($entities_id !== null) {
            return self::getEntityStoredPath($slot, $entities_id);
        }

        if (!self::isValidSlot($slot)) {
            return null;
        }

        $filename  = PluginCustombrandingConfig::get($slot);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if (
            $filename !== $slot . '.' . $extension
            || !in_array($extension, self::SLOTS[$slot]['extensions'], true)
        ) {
            return null;
        }

        return self::realPathInStorage(self::getStorageDir() . '/' . $filename);
    }

    /**
     * Chemin réel du logo d'une entité, ou null s'il n'existe pas.
     *
     * @param string $slot
     * @param int    $entities_id
     *
     * @return string|null
     */
    private static function getEntityStoredPath(string $slot, int $entities_id): ?string
    {
        if (!self::isValidEntitySlot($slot) || $entities_id < 0) {
            return null;
        }
        $dir = self::getEntityDir($entities_id);
        if (!is_dir($dir)) {
            return null;
        }
        foreach (self::SLOTS[$slot]['extensions'] as $extension) {
            if (is_file($dir . '/' . $slot . '.' . $extension)) {
                return self::realPathInStorage($dir . '/' . $slot . '.' . $extension);
            }
        }
        return null;
    }

    /**
     * Chemin réel d'un fichier, à condition qu'il reste dans le dossier de stockage
     * (protection contre le path traversal et les liens symboliques).
     *
     * @param string $path
     *
     * @return string|null
     */
    private static function realPathInStorage(string $path): ?string
    {
        $real_dir  = realpath(self::getStorageDir());
        $real_path = realpath($path);
        if (
            $real_dir === false
            || $real_path === false
            || strpos($real_path, $real_dir . DIRECTORY_SEPARATOR) !== 0
            || !is_file($real_path)
        ) {
            return null;
        }

        return $real_path;
    }

    /**
     * Informations sur l'image d'un emplacement (URL, en-têtes HTTP).
     * Appelée à chaque requête : volontairement légère (aucune lecture du contenu).
     *
     * @param string   $slot
     * @param int|null $entities_id Entité propriétaire du logo, null pour le logo général
     *
     * @return array{path: string, extension: string, content_type: string, size: int, mtime: int, version: string}|null
     */
    public static function getInfo(string $slot, ?int $entities_id = null): ?array
    {
        $path = self::getStoredPath($slot, $entities_id);
        if ($path === null) {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $size      = (int) filesize($path);
        $mtime     = (int) filemtime($path);

        return [
            'path'         => $path,
            'extension'    => $extension,
            'content_type' => self::CONTENT_TYPES[$extension],
            'size'         => $size,
            'mtime'        => $mtime,
            // Version d'URL : change à chaque nouvel envoi (date de modification + taille)
            // et, pour un logo d'entité, avec l'entité qui le fournit.
            'version'      => ($entities_id !== null ? 'e' . $entities_id . '-' : '') . $mtime . '-' . $size,
        ];
    }

    /**
     * Dimensions d'une image matricielle stockée (aperçu du formulaire).
     *
     * @param string   $slot
     * @param int|null $entities_id Entité propriétaire du logo, null pour le logo général
     *
     * @return int[]|null [largeur, hauteur], null pour un SVG ou en cas d'échec
     */
    public static function getDimensions(string $slot, ?int $entities_id = null): ?array
    {
        $path = self::getStoredPath($slot, $entities_id);
        if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
            return null;
        }
        $dimensions = @getimagesize($path);
        return is_array($dimensions) ? [(int) $dimensions[0], (int) $dimensions[1]] : null;
    }

    /**
     * Valide puis enregistre un fichier envoyé pour un emplacement.
     *
     * @param string   $slot        Emplacement
     * @param array    $file        Entrée de $_FILES (name, tmp_name, error, size)
     * @param int|null $entities_id Entité propriétaire du logo, null pour le logo général
     *
     * @return string Nom du fichier enregistré, à stocker dans la configuration
     *
     * @throws RuntimeException Message traduit, affichable à l'administrateur
     */
    public static function store(string $slot, array $file, ?int $entities_id = null): string
    {
        if (
            !self::isValidSlot($slot)
            || ($entities_id !== null && (!self::isValidEntitySlot($slot) || $entities_id < 0))
        ) {
            throw new RuntimeException(__('Unknown image slot.', 'custombranding'));
        }
        $rules = self::SLOTS[$slot];

        self::checkUploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));

        $tmp_path = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if ($tmp_path === '' || !is_uploaded_file($tmp_path)) {
            throw new RuntimeException(__('The file was not received through a valid upload.', 'custombranding'));
        }

        // 1. Taille
        $size = (int) filesize($tmp_path);
        if ($size <= 0) {
            throw new RuntimeException(__('The file is empty.', 'custombranding'));
        }
        if ($size > $rules['max_size']) {
            throw new RuntimeException(sprintf(
                __('The file is too large (maximum: %s).', 'custombranding'),
                Toolbox::getSize($rules['max_size'])
            ));
        }

        // 2. Extension (liste blanche propre à l'emplacement)
        $original_name = is_string($file['name'] ?? null) ? $file['name'] : '';
        $extension     = strtolower((string) pathinfo($original_name, PATHINFO_EXTENSION));
        if (!in_array($extension, $rules['extensions'], true)) {
            throw new RuntimeException(sprintf(
                __('File type not allowed. Allowed extensions: %s.', 'custombranding'),
                implode(', ', $rules['extensions'])
            ));
        }

        // 3. Type réel, détecté à partir du contenu
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($tmp_path);
        if (!in_array($mime, self::ACCEPTED_MIME_TYPES[$extension], true)) {
            throw new RuntimeException(__('The file content does not match its extension.', 'custombranding'));
        }

        // 4. Validation du contenu
        if ($extension === 'svg') {
            self::validateSvg($tmp_path);
        } else {
            self::validateRaster($tmp_path, $extension);
        }

        // 5. Enregistrement sous un nom imposé, de façon atomique
        $dir = $entities_id === null ? self::getStorageDir() : self::getEntityDir($entities_id);
        if (!self::ensureDir($dir)) {
            throw new RuntimeException(__('The storage directory is not writable.', 'custombranding'));
        }
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }
        $filename    = $slot . '.' . $extension;
        $temp_target = $dir . '/.upload-' . bin2hex(random_bytes(8));

        if (!move_uploaded_file($tmp_path, $temp_target)) {
            throw new RuntimeException(__('Unable to save the file.', 'custombranding'));
        }
        @chmod($temp_target, 0644);
        if (!@rename($temp_target, $dir . '/' . $filename)) {
            @unlink($temp_target); // aucun fichier temporaire orphelin
            throw new RuntimeException(__('Unable to save the file.', 'custombranding'));
        }

        // 6. Suppression de l'ancienne image de l'emplacement (si autre extension)
        self::delete($slot, $filename, $entities_id);
        self::$entities_cache = null;

        return $filename;
    }

    /**
     * Supprime le(s) fichier(s) d'un emplacement.
     *
     * @param string      $slot
     * @param string|null $keep        Nom de fichier à conserver
     * @param int|null    $entities_id Entité propriétaire du logo, null pour le logo général
     *
     * @return void
     */
    public static function delete(string $slot, ?string $keep = null, ?int $entities_id = null): void
    {
        if (
            !self::isValidSlot($slot)
            || ($entities_id !== null && (!self::isValidEntitySlot($slot) || $entities_id < 0))
        ) {
            return;
        }
        $dir = $entities_id === null ? self::getStorageDir() : self::getEntityDir($entities_id);
        foreach (self::SLOTS[$slot]['extensions'] as $extension) {
            $filename = $slot . '.' . $extension;
            $path     = $dir . '/' . $filename;
            if ($filename !== $keep && is_file($path)) {
                @unlink($path);
            }
        }
        if ($entities_id !== null) {
            self::$entities_cache = null;
            // Dossier vide (plus aucun logo) : retiré, l'entité hérite de nouveau.
            @rmdir($dir);
        }
    }

    /**
     * Supprime tous les logos d'une entité (entité supprimée définitivement).
     *
     * @param int $entities_id
     *
     * @return void
     */
    public static function deleteEntityDir(int $entities_id): void
    {
        if ($entities_id < 0) {
            return;
        }
        self::emptyDir(self::getEntityDir($entities_id));
        self::$entities_cache = null;
    }

    /**
     * Supprime les fichiers d'un dossier, puis le dossier lui-même.
     *
     * @param string $dir
     *
     * @return void
     */
    private static function emptyDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                $path = $dir . '/' . $entry;
                if ($entry !== '.' && $entry !== '..' && (is_file($path) || is_link($path))) {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    /**
     * Supprime toutes les images et le dossier de stockage (désinstallation).
     *
     * @return void
     */
    public static function deleteStorageDir(): void
    {
        $entities_dir = self::getEntitiesDir();
        $entries      = is_dir($entities_dir) && !is_link($entities_dir) ? scandir($entities_dir) : false;
        foreach ($entries !== false ? $entries : [] as $entry) {
            if (preg_match('/^\d+$/', $entry) === 1) {
                self::emptyDir($entities_dir . '/' . $entry);
            }
        }
        self::emptyDir($entities_dir);
        self::emptyDir(self::getStorageDir());
        self::$entities_cache = null;
    }

    /**
     * Envoie l'image d'un emplacement au navigateur.
     *
     * @param string   $slot              Emplacement demandé (non fiable : vient de l'URL)
     * @param string   $requested_version Paramètre « v » de l'URL
     * @param int|null $entities_id       Entité qui fournit le logo (déjà contrôlée), null pour le logo général
     *
     * @return void
     */
    public static function serve(string $slot, string $requested_version = '', ?int $entities_id = null): void
    {
        $info = self::isValidSlot($slot) ? self::getInfo($slot, $entities_id) : null;

        if ($info === null || !self::hasExpectedContent($info['path'], $info['extension'])) {
            self::sendNotFound();
            return;
        }

        $etag = '"' . md5($slot . '|' . $info['version'] . '|' . $info['size']) . '"';
        // Logo d'entité : réservé aux utilisateurs connectés, jamais gardé par un cache partagé.
        $scope = $entities_id === null ? 'public' : 'private';

        header('Content-Type: ' . $info['content_type']);
        header('X-Content-Type-Options: nosniff');
        // Un SVG ouvert directement ne peut ni exécuter de script ni charger de ressource.
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        header('Content-Disposition: inline; filename="' . $slot . '.' . $info['extension'] . '"');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $info['mtime']) . ' GMT');

        // URL versionnée (?v=<date>-<taille>) : cache longue durée ; sinon revalidation.
        PluginCustombrandingToolbox::sendCacheHeaders(
            $etag,
            $requested_version === $info['version'] ? $scope . ', max-age=31536000, immutable' : $scope . ', no-cache'
        );

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        header('Content-Length: ' . $info['size']);
        readfile($info['path']);
    }

    /**
     * Réponse « 404 Not Found » (image absente ou non autorisée : aucune différence visible).
     *
     * @return void
     */
    public static function sendNotFound(): void
    {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        echo 'Not found';
    }

    /**
     * Traduit un code d'erreur d'envoi PHP en message.
     *
     * @param int $error Code UPLOAD_ERR_*
     *
     * @return void
     *
     * @throws RuntimeException
     */
    private static function checkUploadError(int $error): void
    {
        switch ($error) {
            case UPLOAD_ERR_OK:
                return;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new RuntimeException(__('The file exceeds the maximum upload size allowed by the server (upload_max_filesize).', 'custombranding'));
            case UPLOAD_ERR_PARTIAL:
                throw new RuntimeException(__('The file was only partially uploaded.', 'custombranding'));
            default:
                throw new RuntimeException(__('The file could not be uploaded.', 'custombranding'));
        }
    }

    /**
     * Valide une image matricielle (PNG, JPEG, GIF, WebP, ICO).
     *
     * @param string $path
     * @param string $extension
     *
     * @return void
     *
     * @throws RuntimeException
     */
    private static function validateRaster(string $path, string $extension): void
    {
        $info = @getimagesize($path);
        if (!is_array($info)) {
            throw new RuntimeException(__('The file is not a valid image.', 'custombranding'));
        }
        if ((int) $info[2] !== self::IMAGE_TYPES[$extension]) {
            throw new RuntimeException(__('The file content does not match its extension.', 'custombranding'));
        }
        $width  = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new RuntimeException(sprintf(
                __('Image dimensions must not exceed %1$d × %2$d pixels.', 'custombranding'),
                self::MAX_DIMENSION,
                self::MAX_DIMENSION
            ));
        }
    }

    /**
     * Valide une image SVG : document XML dont la racine est <svg>, sans contenu actif.
     *
     * @param string $path
     *
     * @return void
     *
     * @throws RuntimeException
     */
    private static function validateSvg(string $path): void
    {
        $content = (string) file_get_contents($path);
        if (trim($content) === '') {
            throw new RuntimeException(__('The file is not a valid SVG image.', 'custombranding'));
        }

        foreach (self::SVG_FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                throw new RuntimeException(__('The SVG image contains forbidden content (scripts, event handlers, XML entities or external resources).', 'custombranding'));
            }
        }

        if (class_exists('DOMDocument')) {
            // Pas d'accès réseau ni chargement de DTD externe ; les entités ont déjà été refusées ci-dessus (XXE).
            $dom      = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $loaded   = $dom->loadXML($content, LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            if (!$loaded || $dom->documentElement === null || strtolower($dom->documentElement->localName) !== 'svg') {
                throw new RuntimeException(__('The file is not a valid SVG image.', 'custombranding'));
            }
        } elseif (preg_match('/<svg[\s>]/i', $content) !== 1) {
            throw new RuntimeException(__('The file is not a valid SVG image.', 'custombranding'));
        }
    }

    /**
     * Revérifie le type réel d'un fichier stocké avant de le servir
     * (protège contre un fichier remplacé manuellement sur le serveur).
     *
     * @param string $path
     * @param string $extension
     *
     * @return bool
     */
    private static function hasExpectedContent(string $path, string $extension): bool
    {
        if (!isset(self::ACCEPTED_MIME_TYPES[$extension]) || !class_exists('finfo')) {
            return false;
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        return in_array((string) $finfo->file($path), self::ACCEPTED_MIME_TYPES[$extension], true);
    }
}
