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
 * Police de l'interface : famille embarquée et graisse de chaque usage.
 *
 * L'interface de GLPI demande quatre graisses : 400 (texte), 500 (boutons, libellés),
 * 600 et 700 (titres, gras). Le choix de l'administrateur ne change aucune règle de GLPI :
 * c'est le fichier servi pour chacune de ces graisses qui change (voir getWeightMap()).
 * Tous les écrans suivent donc, y compris ceux des autres plugins.
 */
class PluginCustombrandingFont
{
    /** Clé de configuration de la famille. */
    public const CONFIG_KEY = 'font_family';

    /** Clé de configuration de la taille : chaîne vide = adaptée à la police, « original » = non. */
    public const SIZE_KEY = 'font_size';

    /**
     * Polices embarquées (public/fonts/<clé>/) : nom de famille CSS, première et dernière
     * graisse disponibles, taille en % qui donne à un texte la largeur qu'il a en Inter, la
     * police pour laquelle les écrans de GLPI sont dessinés (moyenne mesurée sur des textes
     * français en 400, 500 et 600). Deux formes de fichiers :
     *  - « otf » : un fichier par graisse, « <otf>-Light.otf » ;
     *  - sinon : un fichier par graisse et par jeu de caractères, « <clé>-latin-300.woff2 ».
     */
    public const FONTS = [
        'dm-sans'               => ['name' => 'DM Sans', 'weights' => [100, 900], 'size' => 101],
        'inter'                 => ['name' => 'Inter', 'weights' => [100, 900], 'size' => 100],
        'manrope'               => ['name' => 'Manrope', 'weights' => [200, 800], 'size' => 102],
        'montserrat'            => ['name' => 'Montserrat', 'weights' => [100, 900], 'size' => 94, 'otf' => 'Montserrat'],
        'montserrat-alternates' => ['name' => 'Montserrat Alternates', 'weights' => [100, 900], 'size' => 94, 'otf' => 'MontserratAlternates'],
        'open-sans'             => ['name' => 'Open Sans', 'weights' => [300, 800], 'size' => 100],
        'plus-jakarta-sans'     => ['name' => 'Plus Jakarta Sans', 'weights' => [200, 800], 'size' => 101],
        'poppins'               => ['name' => 'Poppins', 'weights' => [100, 900], 'size' => 95],
        'roboto'                => ['name' => 'Roboto', 'weights' => [100, 900], 'size' => 107],
        'work-sans'             => ['name' => 'Work Sans', 'weights' => [100, 900], 'size' => 97],
    ];

    /**
     * Jeu de caractères => caractères concernés. Le navigateur ne télécharge « latin-ext »
     * (Europe centrale, Turquie…) que si la page en contient. Clé vide : fichier complet.
     */
    private const RANGES = [
        ''          => 'U+0-10FFFF',
        'latin-ext' => 'U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF',
        'latin'     => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
    ];

    /** Graisse CSS => nom de la variante. */
    public const STYLES = [
        100 => 'Thin',
        200 => 'ExtraLight',
        300 => 'Light',
        400 => 'Regular',
        500 => 'Medium',
        600 => 'SemiBold',
        700 => 'Bold',
        800 => 'ExtraBold',
        900 => 'Black',
    ];

    /** Clé de configuration d'un usage => graisses demandées par l'interface pour cet usage. */
    public const USES = [
        'font_weight_bold'   => [600, 700],
        'font_weight_medium' => [500],
        'font_weight_text'   => [400],
    ];

    /**
     * Police configurée, revalidée à la lecture.
     *
     * @return string clé de self::FONTS ou chaîne vide (police native de GLPI)
     */
    public static function getFont(): string
    {
        return self::cleanFont(PluginCustombrandingConfig::get(self::CONFIG_KEY));
    }

    /**
     * Taille adaptée à la police ?
     *
     * @return bool
     */
    public static function isSizeAdapted(): bool
    {
        return PluginCustombrandingConfig::get(self::SIZE_KEY) !== 'original';
    }

    /**
     * Graisses disponibles d'une police.
     *
     * @param string $font clé de self::FONTS
     *
     * @return int[]
     */
    public static function getWeights(string $font): array
    {
        [$first, $last] = self::FONTS[$font]['weights'];
        return range($first, $last, 100);
    }

    /**
     * Fichier à servir pour chaque graisse demandée par l'interface. Une graisse choisie que
     * la police n'a pas (« Thin » puis Open Sans) est remplacée par la plus proche.
     *
     * @param string $font clé de self::FONTS
     *
     * @return array<int, int> graisse demandée => graisse du fichier
     */
    public static function getWeightMap(string $font): array
    {
        $weights = self::getWeights($font);
        $map     = array_combine($weights, $weights);
        foreach (self::USES as $key => $requested) {
            $chosen = self::cleanWeight($key, PluginCustombrandingConfig::get($key));
            if ($chosen === '') {
                continue;
            }
            foreach ($requested as $weight) {
                $map[$weight] = min(max((int) $chosen, min($weights)), max($weights));
            }
        }
        return $map;
    }

    /**
     * Fichiers d'une graisse.
     *
     * @param string $font   clé de self::FONTS
     * @param int    $weight une des graisses de self::getWeights()
     *
     * @return array<string, string> jeu de caractères (clé de self::RANGES) => URL
     */
    private static function getFiles(string $font, int $weight): array
    {
        // GLPI 11/12 servent « public/ » à la racine web du plugin ; GLPI 10 l'expose tel quel.
        $base = PluginCustombrandingToolbox::getWebDir()
            . (PluginCustombrandingToolbox::isGlpi11OrLater() ? '' : '/public')
            . '/fonts/' . $font . '/';

        if (isset(self::FONTS[$font]['otf'])) {
            return ['' => $base . self::FONTS[$font]['otf'] . '-' . self::STYLES[$weight] . '.otf'];
        }
        return [
            'latin-ext' => $base . $font . '-latin-ext-' . $weight . '.woff2',
            'latin'     => $base . $font . '-latin-' . $weight . '.woff2',
        ];
    }

    /**
     * Règles « @font-face » de la police, une graisse demandée après l'autre.
     *
     * @param string $font clé de self::FONTS
     *
     * @return string
     */
    public static function getFontFaces(string $font): string
    {
        $css  = '';
        $size = self::isSizeAdapted() ? self::FONTS[$font]['size'] : 100;
        foreach (self::getWeightMap($font) as $css_weight => $weight) {
            foreach (self::getFiles($font, $weight) as $subset => $url) {
                $css .= "@font-face {\n"
                    . '    font-family: "' . self::FONTS[$font]['name'] . "\";\n"
                    . '    src: ' . PluginCustombrandingStylesheet::cssUrl($url)
                    . ' format("' . ($subset === '' ? 'opentype' : 'woff2') . "\");\n"
                    . "    font-weight: {$css_weight};\n"
                    . "    font-style: normal;\n"
                    . "    font-display: swap;\n"
                    . ($size === 100 ? '' : "    size-adjust: {$size}%;\n")
                    . ($subset === '' ? '' : '    unicode-range: ' . self::RANGES[$subset] . ";\n")
                    . "}\n";
            }
        }
        return $css;
    }

    /**
     * Valeurs à enregistrer à partir du formulaire : seules les polices et les graisses
     * embarquées sont acceptées, les champs absents ne sont pas modifiés.
     *
     * @param array $post Données $_POST
     *
     * @return array<string, string>
     */
    public static function buildFromPost(array $post): array
    {
        $values = [];
        if (array_key_exists(self::CONFIG_KEY, $post)) {
            $values[self::CONFIG_KEY] = self::cleanFont($post[self::CONFIG_KEY]);
            // Case non cochée : absente de l'envoi.
            $values[self::SIZE_KEY]   = empty($post['font_size_adapted']) ? 'original' : '';
        }
        foreach (array_keys(self::USES) as $key) {
            if (array_key_exists($key, $post)) {
                $values[$key] = self::cleanWeight($key, $post[$key]);
            }
        }
        return $values;
    }

    /**
     * @param mixed $value
     *
     * @return string clé de self::FONTS ou chaîne vide
     */
    private static function cleanFont($value): string
    {
        return is_string($value) && isset(self::FONTS[$value]) ? $value : '';
    }

    /**
     * @param string $key   clé de self::USES
     * @param mixed  $value
     *
     * @return string graisse (clé de self::STYLES) ou chaîne vide (graisse d'origine de l'usage)
     */
    private static function cleanWeight(string $key, $value): string
    {
        if (!is_string($value) || !ctype_digit($value) || !isset(self::STYLES[(int) $value])) {
            return '';
        }
        return self::USES[$key] === [(int) $value] ? '' : (string) (int) $value;
    }

    /**
     * Carte « Police » du formulaire de configuration.
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $current = self::getFont();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-typography me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Font', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';

        echo '<div class="row g-3 align-items-center py-2 border-bottom">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-1" for="custombranding_font_family">'
            . PluginCustombrandingToolbox::e(__('Interface font', 'custombranding')) . '</label>';
        echo '<div class="small text-muted">'
            . PluginCustombrandingToolbox::e(__('All pages, including login.', 'custombranding')) . '</div>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8 d-flex flex-wrap align-items-center gap-3">';
        echo '<select class="form-select" id="custombranding_font_family" name="' . self::CONFIG_KEY . '" style="max-width: 20rem;">';
        echo '<option value=""' . ($current === '' ? ' selected' : '') . '>'
            . PluginCustombrandingToolbox::e(__('GLPI default', 'custombranding')) . '</option>';
        foreach (self::FONTS as $key => $meta) {
            echo '<option value="' . PluginCustombrandingToolbox::e($key) . '"' . ($current === $key ? ' selected' : '') . '>'
                . PluginCustombrandingToolbox::e($meta['name']) . '</option>';
        }
        echo '</select>';
        echo '<label class="form-check form-switch mb-0" style="flex: 1 1 0; min-width: 12rem;">'
            . '<input type="checkbox" class="form-check-input" id="custombranding_font_size_adapted"'
            . ' name="font_size_adapted" value="1"' . (self::isSizeAdapted() ? ' checked' : '') . '>'
            . '<span class="form-check-label">'
            . PluginCustombrandingToolbox::e(__('Adapt the size automatically', 'custombranding')) . '</span>'
            . '</label>';
        echo '</div>';
        echo '</div>';

        // Graisses : sans objet avec la police de GLPI.
        echo '<div id="custombranding_font_weights"' . ($current === '' ? ' class="d-none"' : '')
            . ' data-fonts="' . PluginCustombrandingToolbox::e(self::getPreviewData()) . '">';
        self::showWeightRow(
            'font_weight_bold',
            __('Titles and bold text', 'custombranding'),
            '<span class="fs-2" %s>' . PluginCustombrandingToolbox::e(__('Tickets in progress', 'custombranding')) . '</span>'
        );
        self::showWeightRow(
            'font_weight_medium',
            __('Buttons and field names', 'custombranding'),
            '<span class="btn btn-primary pe-none" %s>' . PluginCustombrandingToolbox::e(__('Create a ticket', 'custombranding')) . '</span>'
        );
        self::showWeightRow(
            'font_weight_text',
            __('Text', 'custombranding'),
            '<span %s>' . PluginCustombrandingToolbox::e(__('Your request is being handled.', 'custombranding')) . '</span>'
        );
        echo '</div>';

        echo '</div></div>';

        self::showPreviewScript();
    }

    /**
     * Ligne du formulaire pour la graisse d'un usage, avec son exemple.
     *
     * @param string $key    clé de self::USES
     * @param string $label
     * @param string $sample HTML de l'exemple, « %s » = attributs lus par le script d'aperçu
     *
     * @return void
     */
    private static function showWeightRow(string $key, string $label, string $sample): void
    {
        $defaults = self::USES[$key];
        $id       = 'custombranding_' . $key;
        $value    = self::cleanWeight($key, PluginCustombrandingConfig::get($key));
        $selected = $value !== '' ? (int) $value : (count($defaults) === 1 ? $defaults[0] : 0);

        $name = static function (int $weight): string {
            return self::STYLES[$weight] . ' (' . $weight . ')';
        };

        echo '<div class="row g-3 align-items-center py-2 border-bottom">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="' . PluginCustombrandingToolbox::e($id) . '">'
            . PluginCustombrandingToolbox::e($label) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8 d-flex flex-wrap align-items-center gap-3">';
        echo '<select class="form-select" id="' . PluginCustombrandingToolbox::e($id) . '" name="'
            . PluginCustombrandingToolbox::e($key) . '" style="max-width: 20rem;">';
        if (count($defaults) > 1) {
            // Usage à plusieurs graisses : l'origine n'est aucune des variantes de la liste.
            echo '<option value=""' . ($selected === 0 ? ' selected' : '') . '>'
                . PluginCustombrandingToolbox::e(implode(' + ', array_map($name, $defaults))) . '</option>';
        }
        foreach (array_keys(self::STYLES) as $weight) {
            echo '<option value="' . $weight . '"' . ($selected === $weight ? ' selected' : '') . '>'
                . PluginCustombrandingToolbox::e($name($weight)) . '</option>';
        }
        echo '</select>';
        // À droite de la liste tant qu'il reste 12rem, un exemple long passe alors à la ligne.
        echo '<div aria-hidden="true" style="flex: 1 1 0; min-width: 12rem;">';
        echo '<div class="small text-muted mb-1">' . PluginCustombrandingToolbox::e(__('Preview', 'custombranding')) . '</div>';
        echo sprintf(
            $sample,
            'data-font-use="' . PluginCustombrandingToolbox::e($id) . '" data-font-default="' . $defaults[0] . '"'
        );
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }

    /**
     * Fichiers de toutes les polices, pour l'aperçu.
     *
     * @return string JSON { ranges: {jeu: caractères}, sizes: {police: %}, files: {police: {graisse: {jeu: URL}}} }
     */
    private static function getPreviewData(): string
    {
        $files = [];
        $sizes = [];
        foreach (self::FONTS as $font => $meta) {
            $sizes[$font] = $meta['size'];
            foreach (self::getWeights($font) as $weight) {
                $files[$font][$weight] = self::getFiles($font, $weight);
            }
        }
        return (string) json_encode(
            ['ranges' => self::RANGES, 'sizes' => $sizes, 'files' => $files],
            JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Aperçu immédiat : le script déclare les fichiers de la police choisie au moment où elle
     * l'est (une famille CSS par graisse et taille, « cb-poppins-300-95 ») et n'offre que ses
     * graisses.
     *
     * @return void
     */
    private static function showPreviewScript(): void
    {
        // « important » : la police de l'interface l'est aussi (voir PluginCustombrandingStylesheet).
        echo Html::scriptBlock(<<<'JS'
            (function () {
                var family = document.getElementById('custombranding_font_family');
                var weights = document.getElementById('custombranding_font_weights');
                var data = JSON.parse(weights.dataset.fonts);
                var adapted = document.getElementById('custombranding_font_size_adapted');
                var sheet = document.head.appendChild(document.createElement('style')).sheet;
                var declared = {};

                function declare(font, weight) {
                    var size = adapted.checked ? data.sizes[font] : 100;
                    var name = 'cb-' + font + '-' + weight + '-' + size;
                    if (!declared[name]) {
                        declared[name] = true;
                        Object.entries(data.files[font][weight]).forEach(function (file) {
                            sheet.insertRule(
                                '@font-face { font-family: "' + name + '"; src: url("' + file[1] + '");'
                                    + ' unicode-range: ' + data.ranges[file[0]] + ';'
                                    + ' size-adjust: ' + size + '%; font-display: swap; }',
                                sheet.cssRules.length
                            );
                        });
                    }
                    return name;
                }

                // Graisses absentes de la police retirées ; si l'une était choisie, la plus proche.
                function limit(select, files) {
                    Array.from(select.options).forEach(function (option) {
                        option.disabled = option.value !== '' && !files[option.value];
                        option.hidden = option.disabled;
                    });
                    if (select.selectedOptions[0].disabled) {
                        var wanted = Number(select.value);
                        select.value = Object.keys(files).reduce(function (best, weight) {
                            return Math.abs(weight - wanted) < Math.abs(best - wanted) ? weight : best;
                        });
                    }
                }

                function refresh() {
                    var files = data.files[family.value];
                    weights.classList.toggle('d-none', !files);
                    adapted.closest('label').classList.toggle('d-none', !files);
                    if (!files) {
                        return;
                    }
                    weights.querySelectorAll('[data-font-use]').forEach(function (sample) {
                        var select = document.getElementById(sample.dataset.fontUse);
                        limit(select, files);
                        var name = declare(family.value, select.value || sample.dataset.fontDefault);
                        sample.style.setProperty('font-family', '"' + name + '", sans-serif', 'important');
                        sample.style.setProperty('font-weight', '400', 'important');
                    });
                }

                family.addEventListener('change', refresh);
                adapted.addEventListener('change', refresh);
                weights.addEventListener('change', refresh);
                refresh();
            })();
            JS);
    }
}
