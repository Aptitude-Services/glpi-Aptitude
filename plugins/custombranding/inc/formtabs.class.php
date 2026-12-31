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
 * Onglets retirés d'une fiche de GLPI, pour tous les profils (GLPI 11 et 12). Base commune
 * des fiches utilisateur (PluginCustombrandingUsertabs), contrat (PluginCustombrandingContracttabs),
 * matériel (PluginCustombrandingAssettabs) et application (PluginCustombrandingSoftwaretabs).
 *
 * GLPI ne laisse pas un plugin retirer un onglet du cœur. Pour chaque onglet coché :
 *  - son contenu n'est plus envoyé, même par l'adresse directe de l'onglet ou par la vue
 *    « Tous » : hooks « pre_show_tab » / « post_show_tab », qui le jettent ;
 *  - son titre est caché dans la barre d'onglets dès le premier affichage (feuille de style)
 *    et dans la liste qui la remplace sur petit écran (script) ; si c'était l'onglet ouvert
 *    à la dernière visite, le premier onglet restant s'ouvre à sa place.
 * Les données ne changent pas : liens, notes, coûts… restent liés à l'objet et visibles
 * depuis l'autre objet ou par la recherche.
 *
 *  - stockage : clé CONFIG_KEY de la configuration = liste JSON de clés d'onglets de GLPI
 *    (ex. ["Reservation$1","ManualLink$1"]), « [] » = aucun onglet retiré, chaîne vide =
 *    réglage d'origine (DEFAULTS) ;
 *  - script : resources/formtabs.js, servi par front/<fiche>tabs.js.php précédé des clés des
 *    onglets retirés, sur la seule page de la fiche.
 *
 * Chaque fiche déclare ses constantes (CONFIG_KEY, SECTION, DEFAULTS, FORMS, PROTECTED_TABS) et
 * ses méthodes getCardTitle(), getSampleItems() et getFallbackChoices().
 */
abstract class PluginCustombrandingFormtabs
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = '';

    /** Préfixe des champs du formulaire de configuration (« <SECTION>_form », « <SECTION>_hidden[] »). */
    public const SECTION = '';

    /** Onglets retirés tant que le réglage n'a pas été enregistré. */
    public const DEFAULTS = [];

    /** Repère laissé à la place d'un contenu jeté (vue « Tous » : son titre se cache). */
    public const MARKER_CLASS = 'custombranding-hidden-tab';

    /** Fiches visées : type d'objet => script du dossier front/ de GLPI (ex. « User » => « user.form.php »). */
    protected const FORMS = [];

    /** Onglets jamais retirés, en plus de l'onglet principal (« User$main »). */
    protected const PROTECTED_TABS = [];

    /** Script du filtre. */
    private const JS_FILE = __DIR__ . '/../resources/formtabs.js';

    /** @var int Contenus d'onglets en cours d'interception (toutes fiches confondues) */
    private static $discarding = 0;

    /**
     * Titre de la carte du formulaire de configuration.
     *
     * @return string
     */
    abstract protected static function getCardTitle(): string;

    /**
     * Fiches dont les onglets sont proposés dans la configuration.
     *
     * @return CommonGLPI[]
     */
    abstract protected static function getSampleItems(): array;

    /**
     * Intitulés et icônes des onglets d'origine, proposés quand aucune fiche modèle ne les montre.
     *
     * @return array<string, array{title: string, icon: string}>
     */
    abstract protected static function getFallbackChoices(): array;

    /**
     * La fiche de GLPI a la forme attendue (GLPI 11 et 12) ?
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
        return static::isSupported() && count(static::getHidden()) > 0;
    }

    /**
     * La requête en cours affiche une des fiches (script front/ de GLPI, pas celui d'un plugin) ?
     *
     * @return bool
     */
    public static function isFormPage(): bool
    {
        $uri  = $_SERVER['REQUEST_URI'] ?? '';
        $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
        return is_string($path)
            && preg_match('#/front/([^/]+)$#', $path, $matches) === 1
            && in_array($matches[1], static::FORMS, true)
            && preg_match('#/(plugins|marketplace)/#', $path) === 0;
    }

    /**
     * Onglets retirés, revalidés à la lecture.
     *
     * @return array<string, true> clé d'onglet => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(static::CONFIG_KEY);
        return static::normalize($raw === '' ? static::DEFAULTS : json_decode($raw, true));
    }

    /**
     * Onglets proposés : ceux des fiches modèles, dans l'ordre de GLPI, avec leurs intitulés et
     * icônes, plus les onglets déjà retirés qu'elles ne montrent pas (et, sans fiche modèle, les
     * onglets d'origine).
     *
     * @return array<string, array{title: string, icon: string}>
     */
    public static function getChoices(): array
    {
        $choices = [];
        foreach (static::getSampleItems() as $item) {
            foreach ($item->defineAllTabs() as $key => $title) {
                $key = (string) $key;
                if (isset($choices[$key]) || !self::isHideable($key) || !is_string($title)) {
                    continue;
                }
                $choices[$key] = self::parseTitle($title);
            }
        }

        $fallback = static::getFallbackChoices();
        $missing  = array_keys(static::getHidden());
        if (count($choices) === 0) {
            $missing = array_merge(array_keys($fallback), $missing);
        }
        foreach ($missing as $key) {
            if (!isset($choices[$key])) {
                $choices[$key] = $fallback[$key] ?? ['title' => $key, 'icon' => 'ti ti-file'];
            }
        }

        return $choices;
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque onglet prend l'état de sa case.
     *
     * @param mixed $posted    Valeur reçue pour « <SECTION>_hidden » : [clé, …]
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
        $json = json_encode(array_keys(static::normalize($keys)), JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '[]';
    }

    /**
     * Carte « Onglets de la fiche … » du formulaire de configuration (dans le formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $supported = static::isSupported();
        $hidden    = static::getHidden();
        $name      = static::SECTION . '_hidden[]';

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-layout-navbar me-2"></i>'
            . PluginCustombrandingToolbox::e(static::getCardTitle()) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        // Pas de repère sous GLPI 10 (aucune case, rien d'envoyé) : le réglage reste intact.
        if ($supported) {
            echo '<input type="hidden" name="' . PluginCustombrandingToolbox::e(static::SECTION . '_form') . '" value="1">';
        } else {
            echo '<div class="small text-muted mb-2">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }

        echo '<div class="row g-1">';
        foreach ($supported ? static::getChoices() : [] as $key => $tab) {
            echo '<div class="col-12 col-sm-6 col-lg-4 col-xl-3">';
            echo '<label class="form-check mb-1">'
                . '<input type="checkbox" class="form-check-input" name="' . PluginCustombrandingToolbox::e($name) . '"'
                . ' value="' . PluginCustombrandingToolbox::e($key) . '"'
                . (isset($hidden[$key]) ? ' checked' : '') . '>'
                . '<span class="form-check-label">'
                . '<i class="' . PluginCustombrandingToolbox::e($tab['icon']) . ' me-1" aria-hidden="true"></i>'
                . PluginCustombrandingToolbox::e($tab['title'])
                . '</span></label>';
            echo '</div>';
        }
        echo '</div>';

        PluginCustombrandingToolbox::showDefaultsButton($name, static::DEFAULTS, $supported);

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
        if (static::isHiddenTab($params)) {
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
        if (self::$discarding > 0 && static::isHiddenTab($params)) {
            self::$discarding--;
            ob_end_clean();
            echo '<span class="' . self::MARKER_CLASS . '" hidden></span>';
        }
    }

    /**
     * Règles de la feuille de style : titres des onglets retirés dans la barre des fiches
     * (lien direct « …/front/user.form.php?…&forcetab=Reservation$1 »), et titre d'un contenu
     * jeté dans la vue « Tous ».
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        if (!static::isEnabled()) {
            return '';
        }

        $forms = [];
        foreach (static::FORMS as $file) {
            $forms[] = '[href*="/front/' . $file . '"]';
        }
        $tabs = [];
        foreach (array_keys(static::getHidden()) as $key) {
            $tabs[] = '[href$="forcetab=' . addcslashes($key, '"\\') . '"]';
        }
        $link      = 'a:is(' . implode(', ', $forms) . '):is(' . implode(', ', $tabs) . ')';
        $selectors = [
            '#tabspanel .nav-item:has(> ' . $link . ')',
            '#tabspanel ' . $link,
            '.alltab:has(+ .' . self::MARKER_CLASS . ')',
        ];

        return '/* Onglets retirés : ' . static::SECTION . " */\n"
            . implode(",\n", $selectors) . " {\n    display: none !important;\n}\n";
    }

    /**
     * Envoie le script au navigateur (front/<fiche>tabs.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        $keys   = static::isEnabled() ? array_keys(static::getHidden()) : [];
        if (count($keys) === 0 || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : aucun onglet retiré (' . static::SECTION . '). */' . "\n";
        } else {
            $json = json_encode(
                ['tabs' => $keys],
                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            $js = 'window.customBrandingHiddenTabs = ' . ($json !== false ? $json : 'null') . ";\n" . $source;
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
    protected static function isHiddenTab($params): bool
    {
        if (!is_array($params) || !self::isTargetItem($params['item'] ?? null) || !static::isSupported()) {
            return false;
        }
        $itemtype = $params['options']['itemtype'] ?? null;
        $tabnum   = $params['options']['tabnum'] ?? null;
        if (!is_string($itemtype) || $tabnum === null) {
            return false;
        }
        return isset(static::getHidden()[$itemtype . '$' . $tabnum]);
    }

    /**
     * @param mixed $item
     *
     * @return bool objet d'une des fiches visées
     */
    private static function isTargetItem($item): bool
    {
        foreach (array_keys(static::FORMS) as $itemtype) {
            if (is_a($item, $itemtype)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fiche modèle : premier objet enregistré de ce type (hors corbeille et gabarits), car GLPI
     * ne montre certains onglets que sur un objet enregistré. De préférence un objet
     * inventorié, qui en a plus (verrous…).
     *
     * @param string $itemtype
     *
     * @return CommonDBTM|null
     */
    protected static function getFirstItem(string $itemtype): ?CommonDBTM
    {
        /** @var \DBmysql $DB */
        global $DB;

        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM) {
            return null;
        }
        $rows = $DB->request([
            'SELECT' => 'id',
            'FROM'   => $item::getTable(),
            'WHERE'  => ($item->maybeDeleted() ? ['is_deleted' => 0] : []) + ($item->maybeTemplate() ? ['is_template' => 0] : []),
            'ORDER'  => array_merge($item->maybeDynamic() ? ['is_dynamic DESC'] : [], ['id']),
            'LIMIT'  => 1,
        ]);
        foreach ($rows as $row) {
            if ($item->getFromDB((int) $row['id'])) {
                return $item;
            }
        }
        return null;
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
     * @return bool clé d'onglet de GLPI bien formée (« Reservation$1 », « GlpiPlugin\Foo\Bar$2 »),
     *              ni l'onglet principal ni un onglet protégé
     */
    private static function isHideable(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_\\\\]+\$(?!main$)[A-Za-z0-9_]+$/', $key) === 1
            && !in_array($key, static::PROTECTED_TABS, true);
    }

    /**
     * Valide une liste de clés : clés d'onglets bien formées, hors onglets protégés.
     *
     * @param mixed $raw [clé, …]
     *
     * @return array<string, true>
     */
    protected static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $hidden = [];
        foreach ($raw as $key) {
            if (is_string($key) && self::isHideable($key)) {
                $hidden[$key] = true;
            }
        }
        return $hidden;
    }
}
