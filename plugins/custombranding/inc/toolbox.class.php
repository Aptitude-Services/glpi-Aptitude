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
 * Fonctions utilitaires partagées : compatibilité GLPI 10/11/12, URL, échappement,
 * couleurs et cache HTTP.
 *
 * Code volontairement compatible PHP 7.4 (minimum de GLPI 10).
 */
class PluginCustombrandingToolbox
{
    /** Nom technique (dossier) du plugin. */
    public const PLUGIN_KEY = 'custombranding';

    /**
     * Indique si l'instance tourne sous GLPI 11 ou supérieur (11.x, 12.x).
     * Ces versions partagent le noyau Symfony, le routage « /plugins/<clé> » et le
     * dossier « public/ » des plugins.
     *
     * @return bool
     */
    public static function isGlpi11OrLater(): bool
    {
        return defined('GLPI_VERSION') && version_compare(GLPI_VERSION, '11.0.0-dev', '>=');
    }

    /**
     * GLPI 12 ou plus récent ? (règles des comptes clients, frise des tickets, formule)
     *
     * @return bool
     */
    public static function isGlpi12OrLater(): bool
    {
        return defined('GLPI_VERSION') && version_compare(GLPI_VERSION, '12.0.0-dev', '>=');
    }

    /**
     * URL absolue (sans domaine) de la racine web du plugin.
     *
     * @return string ex. « /glpi/plugins/custombranding »
     */
    public static function getWebDir(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (self::isGlpi11OrLater()) {
            // GLPI 11/12 : toutes les ressources de plugin sont servies sous « /plugins/<clé> »
            // (Plugin::getWebDir() est déprécié en 11 et supprimé en 12 : ne jamais l'appeler ici).
            return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/' . self::PLUGIN_KEY;
        }

        // GLPI 10 : gère aussi bien le dossier « plugins/ » que « marketplace/ ».
        return rtrim((string) Plugin::getWebDir(self::PLUGIN_KEY, true), '/');
    }

    /**
     * Adresse d'une page sous sa forme simple, pour la comparer : GLPI ouvre aussi « /front/x.php »
     * avec « /front/x.php/y » ou « /front//x.php », et ses autres routes avec des lettres codées
     * (« /%43onfig »). Une page fermée à un compte le reste sous ces écritures.
     *
     * @param string $uri adresse demandée, avec ou sans paramètres
     *
     * @return string
     */
    public static function normalizePath(string $uri): string
    {
        $path = (string) preg_replace('/[?#].*$/s', '', $uri);
        if ($path !== '' && $path[0] !== '/') {
            $path = (string) parse_url($path, PHP_URL_PATH); // « https://serveur/page »
        }
        $path = (string) preg_replace('#/{2,}#', '/', rawurldecode($path));

        return (string) preg_replace('#\.php/.*$#s', '.php', $path);
    }

    /**
     * @return string adresse de la page demandée, racine de l'application comprise (voir normalizePath())
     */
    public static function getRequestPath(): string
    {
        return self::normalizePath((string) ($_SERVER['REQUEST_URI'] ?? ''));
    }

    /**
     * URL d'un script du dossier « front/ » du plugin.
     *
     * @param string $script Nom du script, ex. « asset.php »
     * @param array  $params Paramètres de requête
     *
     * @return string
     */
    public static function getFrontUrl(string $script, array $params = []): string
    {
        $url = self::getWebDir() . '/front/' . $script;
        if (count($params) > 0) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /**
     * Échappement HTML (contenu et attributs).
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Normalise une couleur hexadécimale.
     *
     * @param mixed $value Valeur reçue (ex. « #1B2F62 », « #fff », « »)
     *
     * @return string|null « #rrggbb », chaîne vide si aucune valeur, null si invalide
     */
    public static function normalizeColor($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $value) !== 1) {
            return null;
        }
        if (strlen($value) === 4) {
            // #abc => #aabbcc
            $value = '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
        }
        return $value;
    }

    /**
     * Décompose une couleur « #rrggbb » en composantes RVB.
     *
     * @param string $hex
     *
     * @return int[] [r, v, b]
     */
    public static function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * Triplet « r, v, b » attendu par les variables « --tblr-*-rgb ».
     *
     * @param string $hex
     *
     * @return string
     */
    public static function rgbTriplet(string $hex): string
    {
        return implode(', ', self::hexToRgb($hex));
    }

    /**
     * Assombrit (pourcentage négatif) ou éclaircit (positif) une couleur.
     *
     * @param string $hex     Couleur « #rrggbb »
     * @param int    $percent De -100 à 100
     *
     * @return string
     */
    public static function adjustBrightness(string $hex, int $percent): string
    {
        $percent = max(-100, min(100, $percent));
        $result  = '#';
        foreach (self::hexToRgb($hex) as $channel) {
            $target   = $percent < 0 ? 0 : 255;
            $channel  = (int) round($channel + ($target - $channel) * abs($percent) / 100);
            $result  .= str_pad(dechex($channel), 2, '0', STR_PAD_LEFT);
        }
        return $result;
    }

    /**
     * Couleur de texte lisible (foncé ou blanc) sur un fond donné (formule YIQ).
     *
     * @param string $hex
     *
     * @return string
     */
    public static function getContrastColor(string $hex): string
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        $yiq = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;
        return $yiq >= 150 ? '#1e293b' : '#ffffff';
    }

    /**
     * Envoie les en-têtes de cache d'une ressource dynamique.
     *
     * La session PHP démarrée par GLPI envoie des en-têtes « nocache »
     * (Pragma / Expires) qu'il faut retirer pour que le cache navigateur fonctionne.
     *
     * @param string $etag          ETag (entre guillemets)
     * @param string $cache_control Valeur de l'en-tête Cache-Control
     *
     * @return void
     */
    public static function sendCacheHeaders(string $etag, string $cache_control): void
    {
        header_remove('Pragma');
        header_remove('Expires');
        header('Cache-Control: ' . $cache_control);
        header('ETag: ' . $etag);
    }

    /**
     * Indique si le navigateur possède déjà la version courante (en-tête If-None-Match).
     *
     * @param string $etag ETag courant (entre guillemets)
     *
     * @return bool
     */
    public static function isNotModified(string $etag): bool
    {
        $header = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string) $_SERVER['HTTP_IF_NONE_MATCH'] : '';
        if ($header === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            // Les proxys qui compressent transforment l'ETag en ETag « faible » (W/"…").
            if (stripos($candidate, 'W/') === 0) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag || $candidate === '*') {
                return true;
            }
        }
        return false;
    }

    /**
     * Explication d'un libellé : petite icône, texte au survol, au clavier ou au toucher.
     *
     * Le texte est dans « title », pas dans « data-bs-title » : GLPI prépare les nouvelles
     * info-bulles à chaque requête Ajax, et ne saute que celles dont il a déjà retiré « title ».
     *
     * @param string $text texte brut ; vide : pas d'icône
     *
     * @return string
     */
    public static function hint(string $text): string
    {
        if ($text === '') {
            return '';
        }
        // Dans un <label>, toucher l'icône ne doit pas activer le champ.
        return ' <span class="text-muted ms-1" tabindex="0" role="img" onclick="event.preventDefault()"'
            . ' aria-label="' . self::e($text) . '" title="' . self::e($text) . '"'
            . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus" data-bs-placement="top">'
            . '<i class="ti ti-info-circle" aria-hidden="true"></i></span>';
    }

    /**
     * Bouton « Revenir aux réglages d'origine » d'une carte de cases à cocher : coche les cases
     * d'origine et décoche les autres. Rien n'est enregistré avant « Sauvegarder ».
     *
     * @param string   $name     Nom des cases (ex. « user_fields_hidden[] »)
     * @param string[] $defaults Valeurs cochées à l'origine
     * @param bool     $enabled  Bouton actif
     *
     * @return void
     */
    public static function showDefaultsButton(string $name, array $defaults, bool $enabled = true): void
    {
        $json = json_encode(array_values($defaults), JSON_UNESCAPED_SLASHES);
        echo '<button type="button" class="btn btn-ghost-secondary btn-sm mt-3"'
            . ' data-custombranding-defaults="' . self::e(is_string($json) ? $json : '[]') . '"'
            . ' data-custombranding-name="' . self::e($name) . '"'
            . ($enabled ? '' : ' disabled')
            . ' onclick="(function (button) {'
            . 'var values = JSON.parse(button.getAttribute(\'data-custombranding-defaults\'));'
            . 'var name = button.getAttribute(\'data-custombranding-name\');'
            . 'button.closest(\'.card\').querySelectorAll(\'input[type=checkbox]\').forEach(function (box) {'
            . 'if (box.name === name) { box.checked = values.indexOf(box.value) !== -1; }'
            . '});'
            . '})(this)">'
            . '<i class="ti ti-restore me-1" aria-hidden="true"></i>'
            . self::e(__('Restore the original selection', 'custombranding'))
            . '</button>';
    }
}
