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
 * Configuration du plugin.
 *
 * Les réglages sont stockés via l'API Config de GLPI (table glpi_configs,
 * contexte « plugin:custombranding ») : aucune table dédiée n'est nécessaire.
 *
 * Clés :
 *  - logo_main, logo_reduced, login_logo, login_background, login_illustration, favicon :
 *    nom du fichier stocké (ex. « logo_main.png ») ou chaîne vide ;
 *  - color_* : couleur « #rrggbb » ou chaîne vide (= couleur native de GLPI) ;
 *  - font_family, font_weight_* : police embarquée et graisse de chaque usage
 *    (voir PluginCustombrandingFont), chaîne vide = police de GLPI, graisse d'origine ;
 *  - font_size : « original » pour ne pas adapter la taille à la police, chaîne vide = adaptée ;
 *  - login_hide_help : « 1 » pour masquer le lien « Aide » des pages anonymes, sinon chaîne vide ;
 *  - login_tagline : texte affiché sous le logo de la page de connexion, chaîne vide = aucun texte ;
 *  - login_footer_text : texte affiché à la place du copyright de GLPI sur la page de connexion
 *    (« {year} » = année en cours), chaîne vide = texte de GLPI ;
 *  - login_hide_copyright : « 1 » pour n'afficher aucun copyright (le texte ci-dessus est ignoré) ;
 *  - login_layout : « split » pour la page de connexion en deux colonnes (illustration à gauche,
 *    formulaire à droite), chaîne vide = présentation de GLPI ;
 *  - menu_hidden : entrées masquées du menu principal, objet JSON { secteur: [clé, …] }
 *    (voir PluginCustombrandingMenu), chaîne vide = menu complet ;
 *  - portal_layout : « modern » pour le portail self-service moderne (menu à gauche, tableau de
 *    bord des tickets ; GLPI 11 et 12, voir PluginCustombrandingPortal), chaîne vide = portail de GLPI ;
 *  - portal_menu_hidden : entrées masquées du menu de ce portail, liste JSON de clés
 *    (voir PluginCustombrandingPortalmenu), chaîne vide = menu complet ;
 *  - app_name : nom affiché à la place de « GLPI » (titre des onglets, pied des notifications,
 *    libellé de la double authentification ; GLPI 11 et 12), chaîne vide = « GLPI » ;
 *  - languages : langues proposées dans les listes de langues, codes séparés par des virgules
 *    (ex. « fr_FR,en_GB » ; voir PluginCustombrandingLanguage), chaîne vide = toutes les langues ;
 *  - dropdowns_hidden : intitulés masqués de la page « Configuration > Intitulés », liste JSON
 *    de classes (voir PluginCustombrandingDropdowns), chaîne vide = tous les intitulés ;
 *  - home_tabs_hidden : onglets masqués de la page d'accueil, liste JSON de noms
 *    (voir PluginCustombrandingHometabs), chaîne vide = tous les onglets ;
 *  - user_fields_hidden : champs masqués de la fiche utilisateur, liste JSON de noms de champs
 *    (voir PluginCustombrandingUserfields), chaîne vide = réglage d'origine ;
 *  - user_tabs_hidden : onglets retirés de la fiche utilisateur, liste JSON de clés d'onglets
 *    (voir PluginCustombrandingUsertabs), chaîne vide = réglage d'origine ;
 *  - contract_fields_hidden, contract_tabs_hidden : même chose pour la fiche contrat
 *    (voir PluginCustombrandingContractfields et PluginCustombrandingContracttabs) ;
 *  - asset_tabs_hidden : onglets retirés des fiches de matériel, même format que user_tabs_hidden
 *    (voir PluginCustombrandingAssettabs), chaîne vide = réglage d'origine ;
 *  - computer_fields_hidden : champs masqués de la fiche ordinateur, même format
 *    (voir PluginCustombrandingComputerfields), chaîne vide = réglage d'origine ;
 *  - network_fields_hidden : même chose pour la fiche matériel réseau
 *    (voir PluginCustombrandingNetworkfields) ;
 *  - software_fields_hidden, software_tabs_hidden : même chose pour la fiche d'une application
 *    (voir PluginCustombrandingSoftwarefields et PluginCustombrandingSoftwaretabs) ;
 *  - ticket_fields_hidden : même chose pour le ticket (voir PluginCustombrandingTicketfields).
 */
class PluginCustombrandingConfig
{
    /** Contexte de stockage dans glpi_configs. */
    public const CONTEXT = 'plugin:custombranding';

    /** Couleurs gérées => valeur native de GLPI (proposée par défaut dans le sélecteur). */
    private const COLORS = [
        'color_primary'    => '#fec95c',
        'color_primary_fg' => '#1e293b',
        'color_link'       => '#3a5693',
        'color_menu_bg'    => '#2f3f64',
        'color_menu_fg'    => '#f4f6fa',
        'color_login_bg'   => '#f5f7fb',
    ];

    /** Longueur maximale du texte sous le logo de la page de connexion (caractères). */
    public const TAGLINE_MAX_LENGTH = 80;

    /** Longueur maximale du texte de copyright de la page de connexion (caractères). */
    public const FOOTER_MAX_LENGTH = 150;

    /** Longueur maximale du nom de l'application (caractères). */
    public const APP_NAME_MAX_LENGTH = 50;

    /** @var array<string, string>|null Cache mémoire : au plus une requête SQL par hit. */
    private static $cache = null;

    /**
     * Valeurs par défaut de toutes les clés (chaîne vide = comportement natif de GLPI).
     *
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        $keys = array_merge(
            PluginCustombrandingImage::getSlotKeys(),
            array_keys(self::COLORS),
            [PluginCustombrandingFont::CONFIG_KEY, PluginCustombrandingFont::SIZE_KEY],
            array_keys(PluginCustombrandingFont::USES),
            ['login_hide_help', 'login_tagline', 'login_footer_text', 'login_hide_copyright', 'login_layout', 'menu_hidden', 'portal_layout', 'app_name', 'languages', 'dropdowns_hidden', PluginCustombrandingPortalmenu::CONFIG_KEY, PluginCustombrandingHometabs::CONFIG_KEY, PluginCustombrandingUserfields::CONFIG_KEY, PluginCustombrandingUsertabs::CONFIG_KEY, PluginCustombrandingContractfields::CONFIG_KEY, PluginCustombrandingContracttabs::CONFIG_KEY, PluginCustombrandingAssettabs::CONFIG_KEY, PluginCustombrandingComputerfields::CONFIG_KEY, PluginCustombrandingNetworkfields::CONFIG_KEY, PluginCustombrandingSoftwarefields::CONFIG_KEY, PluginCustombrandingSoftwaretabs::CONFIG_KEY, PluginCustombrandingTicketfields::CONFIG_KEY, PluginCustombrandingTeamprofiles::CONFIG_KEY, PluginCustombrandingClienttypes::CONFIG_KEY, PluginCustombrandingAssetmenu::STATES_KEY]
        );
        return array_fill_keys($keys, '');
    }

    /**
     * Portail self-service moderne demandé (sans vérifier la version de GLPI : voir
     * PluginCustombrandingPortal::isEnabled()) ?
     *
     * @return bool
     */
    public static function isPortalModern(): bool
    {
        return self::get('portal_layout') === 'modern';
    }

    /**
     * Page de connexion en deux colonnes (illustration à gauche, formulaire à droite) ?
     *
     * @return bool
     */
    public static function isLoginSplit(): bool
    {
        return self::get('login_layout') === 'split';
    }

    /**
     * Lien « Aide » des pages anonymes (sous le cadre de connexion, GLPI 12) masqué ?
     *
     * @return bool
     */
    public static function isHelpLinkHidden(): bool
    {
        return self::get('login_hide_help') === '1';
    }

    /**
     * Aucun copyright sur la page de connexion (ni celui de GLPI, ni texte personnalisé) ?
     *
     * @return bool
     */
    public static function isCopyrightHidden(): bool
    {
        return self::get('login_hide_copyright') === '1';
    }

    /**
     * Texte affiché sous le logo de la page de connexion (activité, slogan…).
     *
     * @return string texte brut (non échappé) ou chaîne vide (aucun texte)
     */
    public static function getLoginTagline(): string
    {
        return self::cleanLine(self::get('login_tagline'), self::TAGLINE_MAX_LENGTH);
    }

    /**
     * Texte de copyright de la page de connexion, « {year} » remplacé par l'année en cours.
     *
     * @return string texte brut (non échappé) ou chaîne vide (texte de GLPI)
     */
    public static function getLoginFooterText(): string
    {
        return str_replace('{year}', date('Y'), self::cleanFooterText(self::get('login_footer_text')));
    }

    /**
     * Nom affiché à la place de « GLPI » (GLPI 11 et 12 : $CFG_GLPI['app_name']).
     *
     * @return string texte brut (non échappé) ou chaîne vide (« GLPI »)
     */
    public static function getAppName(): string
    {
        return self::cleanLine(self::get('app_name'), self::APP_NAME_MAX_LENGTH);
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function cleanFooterText($value): string
    {
        return self::cleanLine($value, self::FOOTER_MAX_LENGTH);
    }

    /**
     * Texte sur une ligne : caractères de contrôle remplacés, espaces de bord retirés,
     * longueur bornée. Un texte qui n'est pas de l'UTF-8 valide est refusé (chaîne vide).
     *
     * @param mixed $value
     * @param int   $max_length
     *
     * @return string
     */
    private static function cleanLine($value, int $max_length): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value);
        if ($text === null) {
            return '';
        }
        return mb_substr(trim($text), 0, $max_length, 'UTF-8');
    }

    /**
     * Champs couleur avec libellés traduits.
     *
     * @return array<string, array{default: string, label: string, help: string}>
     */
    public static function getColorFields(): array
    {
        $texts = [
            'color_primary' => [
                __('Primary colour', 'custombranding'),
                __('Buttons and active elements.', 'custombranding'),
            ],
            'color_primary_fg' => [
                __('Text on primary colour', 'custombranding'),
                __('Automatic when disabled.', 'custombranding'),
            ],
            'color_link' => [
                __('Link colour', 'custombranding'),
                '',
            ],
            'color_menu_bg' => [
                __('Menu background', 'custombranding'),
                __('Sidebar and top bar.', 'custombranding'),
            ],
            'color_menu_fg' => [
                __('Menu text', 'custombranding'),
                '',
            ],
            'color_login_bg' => [
                __('Login page background colour', 'custombranding'),
                __('When there is no background image.', 'custombranding'),
            ],
        ];

        $fields = [];
        foreach (self::COLORS as $key => $default) {
            $fields[$key] = [
                'default' => $default,
                'label'   => $texts[$key][0],
                'help'    => $texts[$key][1],
            ];
        }
        return $fields;
    }

    /**
     * Toute la configuration (valeurs par défaut complétées).
     *
     * @return array<string, string>
     */
    public static function getAll(): array
    {
        if (self::$cache === null) {
            $stored = Config::getConfigurationValues(self::CONTEXT);
            $stored = is_array($stored) ? array_map('strval', $stored) : [];
            self::$cache = array_merge(self::getDefaults(), array_intersect_key($stored, self::getDefaults()));
        }
        return self::$cache;
    }

    /**
     * @param string $key
     *
     * @return string
     */
    public static function get(string $key): string
    {
        $all = self::getAll();
        return $all[$key] ?? '';
    }

    /**
     * Couleur configurée, revalidée à la lecture.
     *
     * @param string $key
     *
     * @return string « #rrggbb » ou chaîne vide
     */
    public static function getColor(string $key): string
    {
        return PluginCustombrandingToolbox::normalizeColor(self::get($key)) ?? '';
    }

    /**
     * Enregistre des valeurs (seules les clés connues sont acceptées).
     *
     * @param array<string, string> $values
     *
     * @return void
     */
    public static function setValues(array $values): void
    {
        $values = array_intersect_key($values, self::getDefaults());
        if (count($values) > 0) {
            Config::setConfigurationValues(self::CONTEXT, $values);
        }
        self::$cache = null;
    }

    /**
     * URL publique de l'image d'un emplacement, ou null si aucune image n'est déposée.
     * Jamais d'URL vers un fichier absent : pas de référence cassée.
     *
     * @param string $slot
     *
     * @return string|null
     */
    public static function getImageUrl(string $slot): ?string
    {
        $info = PluginCustombrandingImage::getInfo($slot);
        if ($info === null) {
            return null;
        }
        return PluginCustombrandingToolbox::getFrontUrl('asset.php', ['slot' => $slot, 'v' => $info['version']]);
    }

    /**
     * Balise <link rel="icon"> injectée dans <head> (hooks « add_header_tag* »).
     *
     * @return array
     */
    public static function getFaviconHeaderTags(): array
    {
        $info = PluginCustombrandingImage::getInfo('favicon');
        if ($info === null) {
            return [];
        }
        return [
            [
                'tag'        => 'link',
                'properties' => [
                    'rel'                 => 'icon',
                    'type'                => $info['content_type'],
                    'href'                => PluginCustombrandingToolbox::getFrontUrl(
                        'asset.php',
                        ['slot' => 'favicon', 'v' => $info['version']]
                    ),
                    // Repère utilisé par public/js/branding.js
                    'data-custombranding' => 'favicon',
                ],
            ],
        ];
    }

    /**
     * Traite le formulaire de configuration (couleurs, envois et suppressions d'images).
     * La protection CSRF est assurée en amont par GLPI.
     *
     * @param array $post  Données $_POST
     * @param array $files Données $_FILES
     *
     * @return void
     */
    public static function handlePost(array $post, array $files): void
    {
        $values    = [];
        $has_error = false;

        // 1. Couleurs : interrupteur désactivé => retour à la couleur native de GLPI.
        foreach (self::getColorFields() as $key => $field) {
            if (empty($post[$key . '_enabled'])) {
                $values[$key] = '';
                continue;
            }
            $color = PluginCustombrandingToolbox::normalizeColor($post[$key] ?? null);
            if ($color === null || $color === '') {
                $has_error = true;
                Session::addMessageAfterRedirect(
                    sprintf(
                        __('%1$s: %2$s'),
                        $field['label'],
                        __('invalid colour, the previous value has been kept.', 'custombranding')
                    ),
                    false,
                    ERROR
                );
                continue;
            }
            $values[$key] = $color;
        }

        // 2. Police et graisses : seules les variantes embarquées sont acceptées.
        $values = array_merge($values, PluginCustombrandingFont::buildFromPost($post));

        // 3. Page de connexion : case non cochée => lien « Aide » natif de GLPI.
        $values['login_hide_help']      = empty($post['login_hide_help']) ? '' : '1';
        $values['login_hide_copyright'] = empty($post['login_hide_copyright']) ? '' : '1';
        $values['login_layout']         = empty($post['login_layout_split']) ? '' : 'split';
        $values['portal_layout']        = empty($post['portal_layout_modern']) ? '' : 'modern';

        // Texte sous le logo et texte de copyright. GLPI 10 transmet $_POST échappé pour SQL et
        // encodé en HTML, et attend des valeurs déjà échappées pour SQL : on nettoie le texte
        // réellement saisi. GLPI 11 et 12 transmettent le texte brut et l'échappent eux-mêmes.
        $login_texts = [
            'login_tagline'     => self::TAGLINE_MAX_LENGTH,
            'login_footer_text' => self::FOOTER_MAX_LENGTH,
        ];
        foreach ($login_texts as $key => $max_length) {
            if (!array_key_exists($key, $post)) {
                continue;
            }
            $is_glpi10 = !PluginCustombrandingToolbox::isGlpi11OrLater();
            $text      = (string) $post[$key];
            if ($is_glpi10) {
                $text = html_entity_decode(stripslashes($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $text = self::cleanLine($text, $max_length);
            if ($is_glpi10) {
                /** @var \DBmysql $DB */
                global $DB;
                $text = $DB->escape($text);
            }
            $values[$key] = $text;
        }

        // Nom de l'application : GLPI 11 et 12 seulement (le champ est désactivé en GLPI 10,
        // dont le titre des pages contient « GLPI » en dur), texte brut comme ci-dessus.
        if (array_key_exists('app_name', $post) && PluginCustombrandingToolbox::isGlpi11OrLater()) {
            $values['app_name'] = self::cleanLine($post['app_name'], self::APP_NAME_MAX_LENGTH);
        }

        // 4. Menu : seulement si la section a été envoyée (aucune case cochée = aucune valeur).
        if (!empty($post['menu_form'])) {
            $is_glpi10 = !PluginCustombrandingToolbox::isGlpi11OrLater();
            $menu      = PluginCustombrandingMenu::buildFromPost($post['menu_hidden'] ?? null, $is_glpi10);
            if ($is_glpi10) {
                /** @var \DBmysql $DB */
                global $DB;
                $menu = $DB->escape($menu);
            }
            $values['menu_hidden'] = $menu;
        }

        // 4 bis. Intitulés masqués : même principe (repère « dropdowns_form »).
        if (!empty($post['dropdowns_form'])) {
            $is_glpi10 = !PluginCustombrandingToolbox::isGlpi11OrLater();
            $dropdowns = PluginCustombrandingDropdowns::buildFromPost($post['dropdowns_hidden'] ?? null, $is_glpi10);
            if ($is_glpi10) {
                /** @var \DBmysql $DB */
                global $DB;
                $dropdowns = $DB->escape($dropdowns);
            }
            $values['dropdowns_hidden'] = $dropdowns;
        }

        // Entrées masquées du menu du portail : même principe (repère « portal_menu_form »).
        // GLPI 11 et 12 seulement, comme le portail : texte brut, échappé par GLPI.
        if (!empty($post[PluginCustombrandingPortalmenu::SECTION . '_form']) && PluginCustombrandingToolbox::isGlpi11OrLater()) {
            $values[PluginCustombrandingPortalmenu::CONFIG_KEY] = PluginCustombrandingPortalmenu::buildFromPost(
                $post[PluginCustombrandingPortalmenu::SECTION . '_hidden'] ?? null
            );
        }

        // Profils de l'équipe : même principe (repère « team_profiles_form »), GLPI 12 seulement.
        if (!empty($post[PluginCustombrandingTeamprofiles::SECTION . '_form']) && PluginCustombrandingToolbox::isGlpi12OrLater()) {
            $values[PluginCustombrandingTeamprofiles::CONFIG_KEY] = PluginCustombrandingTeamprofiles::buildFromPost(
                $post[PluginCustombrandingTeamprofiles::SECTION] ?? null
            );
        }

        // 4 ter. Onglets de l'accueil masqués : même principe (repère « home_tabs_form »).
        if (!empty($post['home_tabs_form'])) {
            $is_glpi10 = !PluginCustombrandingToolbox::isGlpi11OrLater();
            $home_tabs = PluginCustombrandingHometabs::buildFromPost($post['home_tabs_hidden'] ?? null, $is_glpi10);
            if ($is_glpi10) {
                /** @var \DBmysql $DB */
                global $DB;
                $home_tabs = $DB->escape($home_tabs);
            }
            $values[PluginCustombrandingHometabs::CONFIG_KEY] = $home_tabs;
        }

        // 4 quater. Fiches utilisateur, contrat, matériel, application et ticket : champs masqués et onglets
        //           retirés, même principe (repères « user_fields_form », « contract_tabs_form »…).
        foreach (
            [
                PluginCustombrandingUserfields::class,
                PluginCustombrandingUsertabs::class,
                PluginCustombrandingContractfields::class,
                PluginCustombrandingContracttabs::class,
                PluginCustombrandingAssettabs::class,
                PluginCustombrandingComputerfields::class,
                PluginCustombrandingNetworkfields::class,
                PluginCustombrandingSoftwarefields::class,
                PluginCustombrandingSoftwaretabs::class,
                PluginCustombrandingTicketfields::class,
            ] as $class
        ) {
            $section = $class::SECTION;
            if (empty($post[$section . '_form'])) {
                continue;
            }
            $is_glpi10 = !PluginCustombrandingToolbox::isGlpi11OrLater();
            $value     = $class::buildFromPost($post[$section . '_hidden'] ?? null, $is_glpi10);
            if ($is_glpi10) {
                /** @var \DBmysql $DB */
                global $DB;
                $value = $DB->escape($value);
            }
            $values[$class::CONFIG_KEY] = $value;
        }

        // 5. Langues proposées : seulement si la section a été envoyée (aucune langue choisie
        //    = aucune valeur reçue = toutes les langues). Codes de langues installées seulement.
        if (!empty($post['languages_form'])) {
            $values['languages'] = PluginCustombrandingLanguage::buildFromPost($post['languages'] ?? null);
        }

        // 6. Images : suppression demandée, puis éventuel nouvel envoi (prioritaire).
        foreach (PluginCustombrandingImage::getSlots() as $slot => $slot_meta) {
            if (!empty($post['delete_' . $slot])) {
                PluginCustombrandingImage::delete($slot);
                $values[$slot] = '';
            }

            $file = self::getUploadedFile($files, $slot);
            if ($file === null) {
                continue;
            }
            try {
                $values[$slot] = PluginCustombrandingImage::store($slot, $file);
            } catch (RuntimeException $e) {
                $has_error = true;
                Session::addMessageAfterRedirect(
                    sprintf(__('%1$s: %2$s'), $slot_meta['label'], $e->getMessage()),
                    false,
                    ERROR
                );
            }
        }

        self::setValues($values);

        Session::addMessageAfterRedirect(
            $has_error
                ? __('Configuration partially saved.', 'custombranding')
                : __('Configuration saved.', 'custombranding'),
            false,
            $has_error ? WARNING : INFO
        );
    }

    /**
     * Supprime toutes les personnalisations (images, couleurs, options, entrées du menu masquées).
     *
     * @return void
     */
    public static function resetAll(): void
    {
        foreach (PluginCustombrandingImage::getSlotKeys() as $slot) {
            PluginCustombrandingImage::delete($slot);
        }
        self::setValues(self::getDefaults());

        Session::addMessageAfterRedirect(__('Default GLPI branding restored.', 'custombranding'), false, INFO);
    }

    /**
     * Affiche le formulaire de configuration.
     *
     * @return void
     */
    public static function showForm(): void
    {
        $action = PluginCustombrandingToolbox::getFrontUrl('config.form.php');

        echo '<div class="container-xl custombranding-config">';

        // --- Formulaire principal ---------------------------------------------------
        echo '<form method="post" action="' . PluginCustombrandingToolbox::e($action) . '" enctype="multipart/form-data">';

        // --- Nom de l'application -------------------------------------------------
        $app_name_supported = PluginCustombrandingToolbox::isGlpi11OrLater();
        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-id me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Application name', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        echo '<div class="row g-3 align-items-center py-2">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_app_name">'
            . PluginCustombrandingToolbox::e(__('Name shown instead of GLPI', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        echo '<input type="text" class="form-control" id="custombranding_app_name" name="app_name"'
            . ' maxlength="' . self::APP_NAME_MAX_LENGTH . '" style="max-width: 20rem;"'
            . ' value="' . PluginCustombrandingToolbox::e(self::getAppName()) . '" placeholder="GLPI"'
            . ($app_name_supported ? '' : ' disabled') . '>';
        if (!$app_name_supported) {
            echo '<div class="small text-muted mt-1">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }
        echo '</div>';
        echo '</div>';
        echo '</div></div>';

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-photo me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Logos and images', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        foreach (PluginCustombrandingImage::getSlots() as $slot => $slot_meta) {
            self::showImageField($slot, $slot_meta);
        }
        echo '</div></div>';

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-palette me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Colours', 'custombranding'))
            . PluginCustombrandingToolbox::hint(__('Disabled colours follow the user palette.', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        foreach (self::getColorFields() as $key => $field) {
            self::showColorField($key, $field);
        }
        echo '</div></div>';

        // --- Police ---------------------------------------------------------------
        PluginCustombrandingFont::showFormCard();

        // --- Page de connexion ----------------------------------------------------
        $hide_help = self::isHelpLinkHidden();
        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-login me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Login page', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        echo '<div class="row g-3 align-items-center py-2 border-bottom">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_login_layout_split">'
            . PluginCustombrandingToolbox::e(__('Two-column layout', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        echo '<label class="form-check form-switch mb-0">'
            . '<input type="checkbox" class="form-check-input" id="custombranding_login_layout_split"'
            . ' name="login_layout_split" value="1"' . (self::isLoginSplit() ? ' checked' : '') . '>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Use this layout', 'custombranding')) . '</span>'
            . '</label>';
        echo '</div>';
        echo '</div>';
        echo '<div class="row g-3 align-items-center py-2 border-bottom">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_login_tagline">'
            . PluginCustombrandingToolbox::e(__('Text under the logo', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        echo '<input type="text" class="form-control" id="custombranding_login_tagline" name="login_tagline"'
            . ' maxlength="' . self::TAGLINE_MAX_LENGTH . '" style="max-width: 30rem;"'
            . ' value="' . PluginCustombrandingToolbox::e(self::getLoginTagline()) . '"'
            . ' placeholder="' . PluginCustombrandingToolbox::e(__('Your business in a few words', 'custombranding')) . '">';
        echo '</div>';
        echo '</div>';
        echo '<div class="row g-3 align-items-center py-2 border-bottom">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_login_footer_text">'
            . PluginCustombrandingToolbox::e(__('Copyright text', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8 d-flex flex-wrap align-items-center gap-3">';
        echo '<input type="text" class="form-control" id="custombranding_login_footer_text" name="login_footer_text"'
            . ' maxlength="' . self::FOOTER_MAX_LENGTH . '" style="max-width: 30rem;"'
            . ' value="' . PluginCustombrandingToolbox::e(self::cleanFooterText(self::get('login_footer_text'))) . '"'
            . ' placeholder="' . PluginCustombrandingToolbox::e(__('© {year} Your company', 'custombranding')) . '">';
        echo '<label class="form-check form-switch mb-0">'
            . '<input type="checkbox" class="form-check-input" id="custombranding_login_hide_copyright"'
            . ' name="login_hide_copyright" value="1"' . (self::isCopyrightHidden() ? ' checked' : '') . '>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Hide the copyright', 'custombranding')) . '</span>'
            . '</label>';
        echo '</div>';
        echo '</div>';
        echo '<div class="row g-3 align-items-center py-2">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_login_hide_help">'
            . PluginCustombrandingToolbox::e(__('Help link', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        echo '<label class="form-check form-switch mb-0">'
            . '<input type="checkbox" class="form-check-input" id="custombranding_login_hide_help"'
            . ' name="login_hide_help" value="1"' . ($hide_help ? ' checked' : '') . '>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Hide this link', 'custombranding')) . '</span>'
            . '</label>';
        echo '</div>';
        echo '</div>';
        echo '</div></div>';

        // --- Portail self-service -------------------------------------------------
        $portal_supported = PluginCustombrandingToolbox::isGlpi11OrLater();
        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-layout-sidebar me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Self-service portal', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        echo '<div class="row g-3 align-items-center py-2">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="custombranding_portal_layout_modern">'
            . PluginCustombrandingToolbox::e(__('Modern layout', 'custombranding')) . '</label>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        echo '<label class="form-check form-switch mb-0">'
            . '<input type="checkbox" class="form-check-input" id="custombranding_portal_layout_modern"'
            . ' name="portal_layout_modern" value="1"' . (self::isPortalModern() ? ' checked' : '')
            . ($portal_supported ? '' : ' disabled') . '>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Use this layout', 'custombranding')) . '</span>'
            . '</label>';
        if (!$portal_supported) {
            echo '<div class="small text-muted mt-1">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }
        echo '</div>';
        echo '</div>';
        if ($portal_supported) {
            PluginCustombrandingPortalmenu::showFormRow('custombranding_portal_layout_modern');
        }
        echo '</div></div>';

        // --- Langues ---------------------------------------------------------------
        PluginCustombrandingLanguage::showFormCard();

        // --- Menu -----------------------------------------------------------------
        PluginCustombrandingMenu::showFormCard();

        // --- Profils de l'équipe -----------------------------------------------------
        PluginCustombrandingTeamprofiles::showFormCard();

        // --- Onglets de l'accueil -----------------------------------------------------
        PluginCustombrandingHometabs::showFormCard();

        // --- Fiche utilisateur : champs masqués, onglets retirés ------------------------
        PluginCustombrandingUserfields::showFormCard();
        PluginCustombrandingUsertabs::showFormCard();

        // --- Fiche contrat : champs masqués, onglets retirés ----------------------------
        PluginCustombrandingContractfields::showFormCard();
        PluginCustombrandingContracttabs::showFormCard();

        // --- Fiches de matériel : onglets retirés ; ordinateur et réseau : champs masqués --
        PluginCustombrandingAssettabs::showFormCard();
        PluginCustombrandingComputerfields::showFormCard();
        PluginCustombrandingNetworkfields::showFormCard();

        // --- Fiche d'une application (Software) : champs masqués, onglets retirés ---------
        PluginCustombrandingSoftwarefields::showFormCard();
        PluginCustombrandingSoftwaretabs::showFormCard();

        // --- Ticket : champs masqués ----------------------------------------------------
        PluginCustombrandingTicketfields::showFormCard();

        // --- Intitulés --------------------------------------------------------------
        PluginCustombrandingDropdowns::showFormCard();

        echo '<div class="mb-4">';
        echo '<button type="submit" name="update" value="1" class="btn btn-primary">'
            . '<i class="ti ti-device-floppy me-1"></i>' . PluginCustombrandingToolbox::e(_sx('button', 'Save'))
            . '</button>';
        echo '</div>';

        // Html::closeForm() ajoute le jeton CSRF « _glpi_csrf_token » en GLPI 10/11 ;
        // GLPI 12 n'en émet plus (contrôle par les en-têtes Sec-Fetch-Site / Origin).
        Html::closeForm();

        // --- Réinitialisation (formulaire séparé, confirmation obligatoire) ---------
        echo '<form method="post" action="' . PluginCustombrandingToolbox::e($action) . '" class="card card-body border-danger mb-3">';
        echo '<div class="d-flex flex-wrap align-items-center gap-3">';
        echo '<label class="form-check mb-0">'
            . '<input type="checkbox" class="form-check-input" name="confirm_reset" value="1" required>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(
                __('I confirm the deletion of all custom images and colours', 'custombranding')
            ) . '</span></label>';
        echo '<button type="submit" name="reset_all" value="1" class="btn btn-outline-danger">'
            . '<i class="ti ti-restore me-1"></i>'
            . PluginCustombrandingToolbox::e(__('Restore GLPI defaults', 'custombranding'))
            . '</button>';
        echo '</div>';
        Html::closeForm();

        echo '</div>';

        // Confort : modifier une couleur active automatiquement son interrupteur.
        // Le champ « code hexadécimal » et le sélecteur de couleur restent synchronisés :
        // un code valide (#abc, #aabbcc, avec ou sans #, majuscules ou minuscules) met à jour
        // la couleur ; un code impossible est signalé, et tout code invalide est remplacé
        // par la couleur en cours à la sortie du champ.
        echo Html::scriptBlock(<<<'JS'
            (function () {
                var HEX = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i;
                // Début de code encore possible (« #ff0 » en cours de frappe) : pas d'alerte.
                var PARTIAL = /^#?[0-9a-f]{0,6}$/i;

                function toHex(text) {
                    var match = HEX.exec(text.trim());
                    if (!match) {
                        return null;
                    }
                    var hex = match[1].toLowerCase();
                    if (hex.length === 3) {
                        hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
                    }
                    return '#' + hex;
                }

                document.querySelectorAll('.custombranding-config input[type="color"]').forEach(function (input) {
                    var toggle = document.getElementById(input.id + '_enabled');
                    var code = document.getElementById(input.id + '_hex');

                    function enable() {
                        if (toggle) {
                            toggle.checked = true;
                        }
                    }

                    function markInvalid(invalid) {
                        code.classList.toggle('is-invalid', invalid);
                        if (invalid) {
                            code.setAttribute('aria-invalid', 'true');
                        } else {
                            code.removeAttribute('aria-invalid');
                        }
                    }

                    function showCurrent() {
                        code.value = input.value;
                        markInvalid(false);
                    }

                    input.addEventListener('input', function () {
                        enable();
                        if (code) {
                            showCurrent();
                        }
                    });
                    if (!code) {
                        return;
                    }

                    code.addEventListener('input', function () {
                        var hex = toHex(code.value);
                        markInvalid(hex === null && !PARTIAL.test(code.value.trim()));
                        if (hex !== null && hex !== input.value) {
                            input.value = hex;
                            enable();
                        }
                    });
                    // Sortie du champ : code réécrit au format #rrggbb (ou couleur en cours si invalide).
                    code.addEventListener('change', showCurrent);
                    // Entrée applique le code au lieu d'enregistrer tout le formulaire.
                    code.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            showCurrent();
                        }
                    });
                });
            })();
            JS);
    }

    /**
     * Ligne du formulaire pour un emplacement d'image.
     *
     * @param string $slot
     * @param array  $meta
     *
     * @return void
     */
    private static function showImageField(string $slot, array $meta): void
    {
        $info = PluginCustombrandingImage::getInfo($slot);
        $url  = self::getImageUrl($slot);
        $id   = 'custombranding_' . $slot;

        // Aperçu sur la couleur du menu pour les logos de la barre latérale,
        // sur un damier pour les autres (rend visible la transparence).
        $preview_style = in_array($slot, ['logo_main', 'logo_reduced'], true)
            ? 'background: var(--glpi-mainmenu-bg, #2f3f64);'
            : 'background: repeating-conic-gradient(#e9ecef 0% 25%, #ffffff 0% 50%) 50% / 16px 16px;';

        echo '<div class="row g-3 align-items-center py-3 border-bottom">';

        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="' . PluginCustombrandingToolbox::e($id) . '">'
            . PluginCustombrandingToolbox::e($meta['label'])
            . PluginCustombrandingToolbox::hint(PluginCustombrandingImage::getHint($meta)) . '</label>';
        echo '</div>';

        echo '<div class="col-12 col-md-5 col-lg-3">';
        if ($info !== null && $url !== null) {
            $details = [strtoupper($info['extension']), Toolbox::getSize($info['size'])];
            $dimensions = PluginCustombrandingImage::getDimensions($slot);
            if ($dimensions !== null) {
                $details[] = $dimensions[0] . ' × ' . $dimensions[1] . ' px';
            }
            echo '<div class="rounded border p-2 text-center" style="' . PluginCustombrandingToolbox::e($preview_style) . '">';
            echo '<img src="' . PluginCustombrandingToolbox::e($url) . '" alt="' . PluginCustombrandingToolbox::e($meta['label'])
                . '" style="max-width: 100%; max-height: 80px; object-fit: contain;">';
            echo '</div>';
            echo '<div class="small text-muted mt-1">' . PluginCustombrandingToolbox::e(implode(' · ', $details)) . '</div>';
        } else {
            echo '<span class="badge bg-secondary-lt">' . PluginCustombrandingToolbox::e(__('GLPI default', 'custombranding')) . '</span>';
        }
        echo '</div>';

        echo '<div class="col-12 col-md-7 col-lg-5">';
        echo '<input type="file" class="form-control" id="' . PluginCustombrandingToolbox::e($id) . '" name="'
            . PluginCustombrandingToolbox::e($slot) . '" accept="'
            . PluginCustombrandingToolbox::e('.' . implode(',.', $meta['extensions'])) . '">';
        if ($info !== null) {
            echo '<label class="form-check mt-2 mb-0">'
                . '<input type="checkbox" class="form-check-input" name="delete_' . PluginCustombrandingToolbox::e($slot) . '" value="1">'
                . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Delete the current image', 'custombranding')) . '</span>'
                . '</label>';
        }
        echo '</div>';

        echo '</div>';
    }

    /**
     * Ligne du formulaire pour une couleur.
     *
     * @param string $key
     * @param array  $field
     *
     * @return void
     */
    private static function showColorField(string $key, array $field): void
    {
        $value   = self::getColor($key);
        $enabled = $value !== '';
        $id      = 'custombranding_' . $key;

        echo '<div class="row g-3 align-items-center py-2 border-bottom">';

        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-0" for="' . PluginCustombrandingToolbox::e($id) . '">'
            . PluginCustombrandingToolbox::e($field['label']) . PluginCustombrandingToolbox::hint($field['help']) . '</label>';
        echo '</div>';

        echo '<div class="col-12 col-lg-8 d-flex align-items-center gap-3">';
        $shown = $enabled ? $value : $field['default'];
        echo '<input type="color" class="form-control form-control-color" id="' . PluginCustombrandingToolbox::e($id)
            . '" name="' . PluginCustombrandingToolbox::e($key) . '" value="'
            . PluginCustombrandingToolbox::e($shown) . '">';
        // Code hexadécimal tapé ou collé (minuscules acceptées) : la fenêtre de couleur du
        // navigateur ne s'y prête pas. Sans attribut name : seul le champ couleur est envoyé,
        // le script de showForm() synchronise les deux.
        echo '<input type="text" class="form-control font-monospace" id="' . PluginCustombrandingToolbox::e($id . '_hex')
            . '" value="' . PluginCustombrandingToolbox::e($shown) . '" maxlength="7" placeholder="#rrggbb"'
            . ' spellcheck="false" autocomplete="off" autocapitalize="off" style="width: 8rem; flex: 0 0 auto;"'
            . ' aria-label="' . PluginCustombrandingToolbox::e(
                sprintf(__('%s (hexadecimal code)', 'custombranding'), $field['label'])
            ) . '">';
        echo '<label class="form-check form-switch mb-0">'
            . '<input type="checkbox" class="form-check-input" id="' . PluginCustombrandingToolbox::e($id . '_enabled')
            . '" name="' . PluginCustombrandingToolbox::e($key . '_enabled') . '" value="1"' . ($enabled ? ' checked' : '') . '>'
            . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Use this colour', 'custombranding')) . '</span>'
            . '</label>';
        echo '</div>';

        echo '</div>';
    }

    /**
     * Extrait l'envoi d'un emplacement depuis $_FILES (un seul fichier par emplacement).
     *
     * @param array  $files
     * @param string $slot
     *
     * @return array|null
     */
    public static function getUploadedFile(array $files, string $slot): ?array
    {
        if (!isset($files[$slot]) || !is_array($files[$slot])) {
            return null;
        }
        $file = $files[$slot];
        // Refus des envois multiples (name="slot[]") et des structures inattendues.
        if (!isset($file['error']) || is_array($file['error'])) {
            return null;
        }
        if ((int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $file;
    }
}
