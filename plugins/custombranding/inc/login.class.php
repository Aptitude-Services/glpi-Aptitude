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
 * Page de connexion en deux colonnes : illustration à gauche, formulaire à droite.
 *
 *  - feuille de style : resources/login-split.css, insérée dans la feuille dynamique
 *    (front/branding.css.php) ;
 *  - script : resources/login-split.js, servi par front/login.js.php précédé de ses
 *    textes traduits (les traductions du plugin ne sont pas encore chargées quand
 *    GLPI appelle plugin_init_custombranding()) ;
 *  - illustration : image déposée (emplacement « login_illustration »), à défaut
 *    public/images/login-illustration.jpg.
 *
 * Seule la page de connexion change : les règles visent le cadre qui contient « #login_name ».
 */
class PluginCustombrandingLogin
{
    /** Feuille de style de la mise en page. */
    private const CSS_FILE = __DIR__ . '/../resources/login-split.css';

    /** Script de la mise en page. */
    private const JS_FILE = __DIR__ . '/../resources/login-split.js';

    /** Illustration par défaut, relative au dossier « public/ » du plugin. */
    private const DEFAULT_ILLUSTRATION = 'images/login-illustration.jpg';

    /**
     * Mise en page en deux colonnes active ?
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PluginCustombrandingConfig::isLoginSplit();
    }

    /**
     * Règles CSS de la mise en page (contenu de resources/login-split.css).
     *
     * @return string chaîne vide si le fichier est illisible
     */
    public static function getStylesheet(): string
    {
        $css = is_readable(self::CSS_FILE) ? file_get_contents(self::CSS_FILE) : false;
        return is_string($css) ? $css : '';
    }

    /**
     * URL de l'illustration : image déposée, à défaut celle livrée avec le plugin.
     *
     * @return string|null null si aucune image n'est disponible (dégradé seul)
     */
    public static function getIllustrationUrl(): ?string
    {
        $custom = PluginCustombrandingConfig::getImageUrl('login_illustration');
        if ($custom !== null) {
            return $custom;
        }

        $file = __DIR__ . '/../public/' . self::DEFAULT_ILLUSTRATION;
        if (!is_file($file)) {
            return null;
        }
        // GLPI 11/12 servent « public/ » à la racine web du plugin ; GLPI 10 l'expose tel quel.
        return PluginCustombrandingToolbox::getWebDir()
            . (PluginCustombrandingToolbox::isGlpi11OrLater() ? '' : '/public')
            . '/' . self::DEFAULT_ILLUSTRATION . '?v=' . (int) filemtime($file);
    }

    /**
     * Textes du script, traduits dans la langue de la page.
     *
     * @return array<string, string>
     */
    public static function getScriptTexts(): array
    {
        return [
            'title'        => __('Log in', 'custombranding'),
            'showPassword' => __('Show password', 'custombranding'),
            'hidePassword' => __('Hide password', 'custombranding'),
            'capsLock'     => __('Caps Lock is on', 'custombranding'),
        ];
    }

    /**
     * Envoie le script au navigateur (front/login.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        if (!self::isEnabled() || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : page de connexion en deux colonnes inactive. */' . "\n";
        } else {
            $texts = json_encode(
                self::getScriptTexts(),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
            );
            $js = 'window.customBrandingLogin = ' . ($texts !== false ? $texts : '{}') . ";\n" . $source;
        }

        $etag = '"' . md5($js) . '"';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique, comme la feuille de style : une mise à jour du plugin
        // ou un changement de langue est pris en compte immédiatement.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $js;
    }
}
