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
 * Onglets masqués de la page d'accueil (interface standard), pour tous les profils.
 *
 * GLPI affiche toujours « Vue personnelle », « Vue globale » et « Tous » sur l'accueil, et les
 * autres onglets selon les droits ; aucun réglage ne permet d'en retirer, et son modèle n'offre
 * aucun point d'accroche côté serveur pour ces onglets. Les onglets cochés disparaissent :
 *  - de la barre d'onglets et de la liste qui la remplace sur petit écran ;
 *  - de « Tous », qui n'affiche plus que les onglets restants.
 * Si l'onglet ouvert (le dernier consulté, gardé par GLPI) est masqué, le premier onglet
 * restant s'ouvre à sa place. Une page qui n'aurait plus aucun onglet (hors « Tous ») reste
 * telle que GLPI l'affiche.
 *
 * Ce n'est qu'un filtre d'affichage : le contenu d'un onglet masqué reste accessible par son
 * adresse, selon les droits de GLPI.
 *
 *  - stockage : clé « home_tabs_hidden » de la configuration = liste JSON de noms d'onglets
 *    (ex. ["personal","rss","all"]), chaîne vide = tous les onglets ;
 *  - script : resources/hometabs.js, servi par front/hometabs.js.php précédé des clés GLPI des
 *    onglets masqués (« Central$1 »…, « -1 » pour « Tous »), sur la seule page d'accueil ;
 *  - feuille de style : les liens des onglets masqués sont cachés dès le premier affichage
 *    (GLPI 11 et 12), avant le passage du script.
 */
class PluginCustombrandingHometabs
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'home_tabs_hidden';

    /** Classe posée par le script sur la barre d'onglets quand il la laisse intacte. */
    public const KEEP_CLASS = 'custombranding-hometabs-keep';

    /** Script du filtre. */
    private const JS_FILE = __DIR__ . '/../resources/hometabs.js';

    /** Onglets de l'accueil : nom stocké => clé de l'onglet dans GLPI (voir Central::getTabNameForItem()). */
    private const TABS = [
        'dashboard' => 'Central$0',
        'personal'  => 'Central$1',
        'group'     => 'Central$2',
        'global'    => 'Central$3',
        'rss'       => 'Central$4',
        'all'       => '-1',
    ];

    /**
     * Des onglets sont masqués ? (lecture seule de la configuration : appelé à chaque
     * requête par setup.php)
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PluginCustombrandingConfig::get(self::CONFIG_KEY) !== '';
    }

    /**
     * La requête en cours affiche la page d'accueil de l'interface standard
     * (front/central.php de GLPI, pas celui d'un plugin) ?
     *
     * @return bool
     */
    public static function isHomePage(): bool
    {
        $uri  = $_SERVER['REQUEST_URI'] ?? '';
        $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
        return is_string($path)
            && preg_match('#/front/central\.php$#', $path) === 1
            && preg_match('#/(plugins|marketplace)/#', $path) === 0;
    }

    /**
     * Onglets masqués, revalidés à la lecture.
     *
     * @return array<string, true> nom => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(self::CONFIG_KEY);
        if ($raw === '') {
            return [];
        }
        return self::normalize(json_decode($raw, true));
    }

    /**
     * Onglets proposés dans le formulaire, dans l'ordre de la page d'accueil, avec les
     * intitulés et icônes de GLPI. Tous sont proposés : leur présence dépend des droits
     * et des groupes de chaque utilisateur, pas de ceux de l'administrateur.
     *
     * @return array<string, array{title: string, icon: string}>
     */
    public static function getChoices(): array
    {
        return [
            'dashboard' => ['title' => __('Dashboard'), 'icon' => 'ti ti-dashboard'],
            'personal'  => ['title' => __('Personal View'), 'icon' => 'ti ti-user'],
            'group'     => ['title' => __('Group View'), 'icon' => 'ti ti-users'],
            'global'    => ['title' => __('Global View'), 'icon' => 'ti ti-world'],
            'rss'       => ['title' => _n('RSS feed', 'RSS feeds', Session::getPluralNumber()), 'icon' => 'ti ti-rss'],
            'all'       => ['title' => __('All'), 'icon' => 'ti ti-layout-list'],
        ];
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque onglet prend l'état de sa case.
     *
     * @param mixed $posted    Valeur reçue pour « home_tabs_hidden » : [nom, …]
     * @param bool  $is_glpi10 GLPI 10 transmet $_POST échappé pour SQL et encodé en HTML
     *
     * @return string valeur à stocker (JSON), chaîne vide si rien n'est masqué
     */
    public static function buildFromPost($posted, bool $is_glpi10): string
    {
        $names = [];
        if (is_array($posted)) {
            foreach ($posted as $name) {
                if (!is_string($name)) {
                    continue;
                }
                if ($is_glpi10) {
                    $name = html_entity_decode(stripslashes($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $names[] = $name;
            }
        }
        return self::encode(self::normalize($names));
    }

    /**
     * Carte « Onglets de l'accueil » du formulaire de configuration (dans le formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $hidden = self::getHidden();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-home me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Home page tabs', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        echo '<input type="hidden" name="home_tabs_form" value="1">';

        echo '<div class="row g-1">';
        foreach (self::getChoices() as $name => $tab) {
            echo '<div class="col-12 col-sm-6 col-lg-4 col-xl-3">';
            echo '<label class="form-check mb-1">'
                . '<input type="checkbox" class="form-check-input"'
                . ' name="home_tabs_hidden[]"'
                . ' value="' . PluginCustombrandingToolbox::e($name) . '"'
                . (isset($hidden[$name]) ? ' checked' : '') . '>'
                . '<span class="form-check-label">'
                . '<i class="' . PluginCustombrandingToolbox::e($tab['icon']) . ' me-1" aria-hidden="true"></i>'
                . PluginCustombrandingToolbox::e($tab['title'])
                . '</span></label>';
            echo '</div>';
        }
        echo '</div>';

        echo '</div></div>';
    }

    /**
     * Règles de la feuille de style : liens des onglets masqués cachés dès le premier
     * affichage (adresses directes « ?forcetab=Central$1 » de GLPI 11 et 12), sauf si le
     * script laisse la barre intacte. Les autres pages n'ont pas ces liens.
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        $keys = self::getHiddenKeys();
        if (count($keys) === 0) {
            return '';
        }

        $bar       = '#tabspanel:not(.' . self::KEEP_CLASS . ')';
        $selectors = [];
        foreach ($keys as $key) {
            if ($key !== self::TABS['all']) {
                $selectors[] = $bar . ' a[href$="forcetab=' . $key . '"]';
            }
        }

        $css = "/* Onglets de l'accueil masqués : cachés dès l'affichage, retirés par le script */\n";
        if (count($selectors) > 0) {
            $css .= implode(",\n", $selectors) . " {\n    display: none !important;\n}\n";
        }
        if (in_array(self::TABS['all'], $keys, true)) {
            // Règle à part : un navigateur sans « :has() » l'ignore sans perdre les autres.
            $css .= $bar . ':has(a[href*="forcetab=Central$"]) a[data-show-all-tabs] {' . "\n"
                . "    display: none !important;\n}\n";
        }
        return $css;
    }

    /**
     * Envoie le script au navigateur (front/hometabs.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        $keys   = self::getHiddenKeys();
        if (count($keys) === 0 || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : aucun onglet masqué. */' . "\n";
        } else {
            $json = json_encode(
                ['tabs' => $keys, 'keepClass' => self::KEEP_CLASS],
                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            $js = 'window.customBrandingHiddenHomeTabs = ' . ($json !== false ? $json : 'null') . ";\n" . $source;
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
     * Clés GLPI des onglets masqués, dans l'ordre de la page.
     *
     * @return string[]
     */
    private static function getHiddenKeys(): array
    {
        return array_values(array_intersect_key(self::TABS, self::getHidden()));
    }

    /**
     * Valide une liste de noms : onglets connus seulement, dans l'ordre de la page.
     *
     * @param mixed $raw [nom, …]
     *
     * @return array<string, true>
     */
    private static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $names = array_flip(array_filter($raw, 'is_string'));
        $hidden = [];
        foreach (array_keys(self::TABS) as $name) {
            if (isset($names[$name])) {
                $hidden[$name] = true;
            }
        }
        return $hidden;
    }

    /**
     * @param array<string, true> $hidden
     *
     * @return string JSON, chaîne vide si rien n'est masqué
     */
    private static function encode(array $hidden): string
    {
        if (count($hidden) === 0) {
            return '';
        }
        $json = json_encode(array_keys($hidden), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }
}
