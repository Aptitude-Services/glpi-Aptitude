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
 * Onglets retirés de la fiche utilisateur, pour tous les profils (GLPI 11 et 12).
 *
 * GLPI ne laisse pas un plugin retirer un onglet du cœur. Pour chaque onglet coché :
 *  - son contenu n'est plus envoyé, même par l'adresse directe de l'onglet ou par la vue
 *    « Tous » : hooks « pre_show_tab » / « post_show_tab », qui le jettent ;
 *  - son titre est caché dans la barre d'onglets dès le premier affichage (feuille de style)
 *    et dans la liste qui la remplace sur petit écran (script) ; si c'était l'onglet ouvert
 *    à la dernière visite, le premier onglet restant s'ouvre à sa place.
 * Les données ne changent pas : réservations, liens, certificats… restent liés à
 * l'utilisateur et visibles depuis l'autre objet.
 *
 * Restent toujours affichés : l'onglet principal et « Habilitations ».
 *
 *  - stockage : clé « user_tabs_hidden » de la configuration = liste JSON de clés d'onglets
 *    de GLPI (ex. ["Reservation$1","ManualLink$1"]), « [] » = aucun onglet retiré, chaîne
 *    vide = réglage d'origine (DEFAULTS, choix du 2026-12-21) ;
 *  - script : resources/usertabs.js, servi par front/usertabs.js.php précédé des clés des
 *    onglets retirés, sur la seule page de la fiche utilisateur.
 */
class PluginCustombrandingUsertabs
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'user_tabs_hidden';

    /** Onglets retirés tant que le réglage n'a pas été enregistré : Réservations, Liens, Certificats. */
    public const DEFAULTS = ['Reservation$1', 'ManualLink$1', 'Certificate_Item$1'];

    /** Repère laissé à la place d'un contenu jeté (vue « Tous » : son titre se cache). */
    public const MARKER_CLASS = 'custombranding-hidden-tab';

    /** Onglets jamais retirés. */
    private const PROTECTED = ['User$main', 'Profile_User$1'];

    /** Script du filtre. */
    private const JS_FILE = __DIR__ . '/../resources/usertabs.js';

    /** @var int Contenus d'onglets en cours d'interception */
    private static $discarding = 0;

    /**
     * La fiche utilisateur de GLPI a la forme attendue (GLPI 11 et 12) ?
     *
     * @return bool
     */
    public static function isSupported(): bool
    {
        return PluginCustombrandingToolbox::isGlpi11OrLater();
    }

    /**
     * Des onglets sont retirés ? (appelé à chaque requête par setup.php)
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return self::isSupported() && count(self::getHidden()) > 0;
    }

    /**
     * La requête en cours affiche la fiche d'un utilisateur (front/user.form.php de GLPI) ?
     *
     * @return bool
     */
    public static function isUserFormPage(): bool
    {
        $uri  = $_SERVER['REQUEST_URI'] ?? '';
        $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
        return is_string($path)
            && preg_match('#/front/user\.form\.php$#', $path) === 1
            && preg_match('#/(plugins|marketplace)/#', $path) === 0;
    }

    /**
     * Onglets retirés, revalidés à la lecture.
     *
     * @return array<string, true> clé d'onglet => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(self::CONFIG_KEY);
        return self::normalize($raw === '' ? self::DEFAULTS : json_decode($raw, true));
    }

    /**
     * Onglets proposés : ceux de la fiche de l'administrateur lui-même, dans l'ordre de GLPI,
     * avec ses intitulés et icônes, plus les onglets déjà retirés qu'il ne voit pas.
     *
     * @return array<string, array{title: string, icon: string}>
     */
    public static function getChoices(): array
    {
        $choices = [];
        $user    = new User();
        $user_id = Session::getLoginUserID();
        if ($user_id !== false && $user->getFromDB((int) $user_id)) {
            foreach ($user->defineAllTabs() as $key => $title) {
                $key = (string) $key;
                if (in_array($key, self::PROTECTED, true) || !self::isTabKey($key) || !is_string($title)) {
                    continue;
                }
                $choices[$key] = self::parseTitle($title);
            }
        }

        $fallback = [
            'Reservation$1'      => ['title' => _n('Reservation', 'Reservations', Session::getPluralNumber()), 'icon' => 'ti ti-calendar-event'],
            'ManualLink$1'       => ['title' => _n('Link', 'Links', Session::getPluralNumber()), 'icon' => 'ti ti-link'],
            'Certificate_Item$1' => ['title' => _n('Certificate', 'Certificates', Session::getPluralNumber()), 'icon' => 'ti ti-certificate'],
        ];
        foreach (array_keys(self::getHidden()) as $key) {
            if (!isset($choices[$key])) {
                $choices[$key] = $fallback[$key] ?? ['title' => $key, 'icon' => 'ti ti-file'];
            }
        }

        return $choices;
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque onglet prend l'état de sa case.
     *
     * @param mixed $posted    Valeur reçue pour « user_tabs_hidden » : [clé, …]
     * @param bool  $is_glpi10 GLPI 10 transmet $_POST échappé pour SQL et encodé en HTML
     *
     * @return string valeur à stocker (JSON, « [] » si aucun onglet n'est retiré)
     */
    public static function buildFromPost($posted, bool $is_glpi10): string
    {
        $keys = [];
        if (is_array($posted)) {
            foreach ($posted as $key) {
                if (!is_string($key)) {
                    continue;
                }
                if ($is_glpi10) {
                    $key = html_entity_decode(stripslashes($key), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $keys[] = $key;
            }
        }
        $json = json_encode(array_keys(self::normalize($keys)), JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '[]';
    }

    /**
     * Carte « Onglets de la fiche utilisateur » du formulaire de configuration (dans le
     * formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $supported = self::isSupported();
        $hidden    = self::getHidden();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-layout-navbar me-2"></i>'
            . PluginCustombrandingToolbox::e(__('User form tabs', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        // Pas de repère sous GLPI 10 (cases grisées, jamais envoyées) : le réglage reste intact.
        if ($supported) {
            echo '<input type="hidden" name="user_tabs_form" value="1">';
        } else {
            echo '<div class="small text-muted mb-2">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }

        echo '<div class="row g-1">';
        foreach ($supported ? self::getChoices() : [] as $key => $tab) {
            echo '<div class="col-12 col-sm-6 col-lg-4 col-xl-3">';
            echo '<label class="form-check mb-1">'
                . '<input type="checkbox" class="form-check-input" name="user_tabs_hidden[]"'
                . ' value="' . PluginCustombrandingToolbox::e($key) . '"'
                . (isset($hidden[$key]) ? ' checked' : '') . '>'
                . '<span class="form-check-label">'
                . '<i class="' . PluginCustombrandingToolbox::e($tab['icon']) . ' me-1" aria-hidden="true"></i>'
                . PluginCustombrandingToolbox::e($tab['title'])
                . '</span></label>';
            echo '</div>';
        }
        echo '</div>';

        PluginCustombrandingToolbox::showDefaultsButton('user_tabs_hidden[]', self::DEFAULTS, $supported);

        echo '</div></div>';
    }

    /**
     * Hook « pre_show_tab » : début du contenu d'un onglet retiré, mis de côté.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …, 'tabnum' => …]]
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::isHiddenTab($params)) {
            self::$discarding++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab » : contenu d'un onglet retiré, jeté.
     *
     * @param mixed $params voir preShowTab()
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        if (self::$discarding > 0 && self::isHiddenTab($params)) {
            self::$discarding--;
            ob_end_clean();
            echo '<span class="' . self::MARKER_CLASS . '" hidden></span>';
        }
    }

    /**
     * Règles de la feuille de style : titres des onglets retirés dans la barre de la fiche
     * utilisateur (lien direct « …/front/user.form.php?…&forcetab=Reservation$1 »), et titre
     * d'un contenu jeté dans la vue « Tous ».
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        if (!self::isEnabled()) {
            return '';
        }

        $selectors = [];
        foreach (array_keys(self::getHidden()) as $key) {
            $link        = 'a[href*="/front/user.form.php"][href$="forcetab=' . addcslashes($key, '"\\') . '"]';
            $selectors[] = '#tabspanel .nav-item:has(> ' . $link . ')';
            $selectors[] = '#tabspanel ' . $link;
        }
        $selectors[] = '.alltab:has(+ .' . self::MARKER_CLASS . ')';

        return "/* Onglets retirés de la fiche utilisateur */\n"
            . implode(",\n", $selectors) . " {\n    display: none !important;\n}\n";
    }

    /**
     * Envoie le script au navigateur (front/usertabs.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        $keys   = self::isEnabled() ? array_keys(self::getHidden()) : [];
        if (count($keys) === 0 || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : aucun onglet retiré de la fiche utilisateur. */' . "\n";
        } else {
            $json = json_encode(
                ['tabs' => $keys],
                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            $js = 'window.customBrandingHiddenUserTabs = ' . ($json !== false ? $json : 'null') . ";\n" . $source;
        }

        $etag = '"' . md5($js) . '"';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique : un changement de la liste est pris en compte immédiatement.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $js;
    }

    /**
     * @param mixed $params voir preShowTab()
     *
     * @return bool
     */
    private static function isHiddenTab($params): bool
    {
        if (!is_array($params) || !(($params['item'] ?? null) instanceof User) || !self::isSupported()) {
            return false;
        }
        $itemtype = $params['options']['itemtype'] ?? null;
        $tabnum   = $params['options']['tabnum'] ?? null;
        if (!is_string($itemtype) || $tabnum === null) {
            return false;
        }
        return isset(self::getHidden()[$itemtype . '$' . $tabnum]);
    }

    /**
     * Intitulé et icône d'un onglet, depuis le titre HTML de GLPI (sans le compteur).
     *
     * @param string $title
     *
     * @return array{title: string, icon: string}
     */
    private static function parseTitle(string $title): array
    {
        $icon = preg_match('/<i[^>]*class=["\']([^"\']*\bti\b[^"\']*)["\']/', $title, $matches) === 1
            ? trim(str_replace(['me-2', 'me-1'], '', $matches[1]))
            : 'ti ti-file';
        $text = preg_replace('/<span[^>]*class=["\'][^"\']*\bbadge\b[^"\']*["\'][^>]*>.*?<\/span>/s', '', $title);
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return ['title' => $text, 'icon' => $icon];
    }

    /**
     * @param string $key
     *
     * @return bool clé d'onglet de GLPI (« Reservation$1 », « GlpiPlugin\Foo\Bar$2 »)
     */
    private static function isTabKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_\\\\]+\$[A-Za-z0-9_]+$/', $key) === 1;
    }

    /**
     * Valide une liste de clés : clés d'onglets bien formées, hors onglets protégés.
     *
     * @param mixed $raw [clé, …]
     *
     * @return array<string, true>
     */
    private static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $hidden = [];
        foreach ($raw as $key) {
            if (is_string($key) && self::isTabKey($key) && !in_array($key, self::PROTECTED, true)) {
                $hidden[$key] = true;
            }
        }
        return $hidden;
    }
}
