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
 * Masquage d'entrées du menu principal (interface standard), pour tous les profils.
 *
 * Une entrée masquée disparaît du menu latéral et de la recherche « Chercher dans le menu ».
 * Les droits ne changent pas : la page reste accessible par son adresse et par les liens
 * des autres pages, avec ses boutons « Ajouter », « Modèles »… en haut de page.
 *
 * Stockage : clé « menu_hidden » de la configuration = objet JSON
 * { secteur: [clé d'entrée, …] }, par ex. {"assets":["pdu","rack"],"helpdesk":["__dashboard"]}.
 * Les clés sont celles du menu de GLPI ; « __dashboard » désigne le lien « Tableau de bord »
 * en tête d'un secteur, « __sector » le secteur entier (toutes ses entrées, y compris celles
 * qu'un plugin ou une mise à jour y ajoutera). Avec « __sector », les autres clés du secteur
 * sont gardées : elles reprennent effet quand on réaffiche le secteur.
 *
 * Les intitulés masqués de la page « Configuration > Intitulés » (PluginCustombrandingDropdowns)
 * sont aussi retirés de « Chercher dans le menu » ici, au même moment.
 *
 * Un type masqué n'est plus proposé non plus pour rattacher un élément à un contrat
 * (PluginCustombrandingContracttypes).
 *
 * GLPI 12 : le menu « Parc » est ensuite réduit à « Hardware » et « Software »
 * (PluginCustombrandingAssetmenu). Un type de matériel masqué ici n'est pas dans « Hardware ».
 *
 * GLPI garde le menu en session ($_SESSION['glpimenu']) et le passe au hook « redefine_menus »
 * avant chaque affichage. La recherche « Chercher dans le menu » lit directement la session :
 * les entrées masquées y sont vidées (tableau vide, clé conservée), et leurs valeurs d'origine
 * sont gardées dans le secteur lui-même (clé self::ORIGINAL). Quand GLPI régénère le menu
 * (connexion, changement de profil…), ce repère disparaît avec l'ancien secteur : il ne peut
 * pas devenir obsolète.
 *
 * Limite : sur une page masquée ouverte par son adresse, le fil d'Ariane s'arrête au secteur
 * (le modèle de GLPI exige le lien « page » que le menu latéral ne doit plus avoir).
 */
class PluginCustombrandingMenu
{
    /** Pseudo-entrée : lien « Tableau de bord » en tête d'un secteur. */
    public const DASHBOARD = '__dashboard';

    /** Pseudo-entrée : le secteur entier. */
    public const SECTOR = '__sector';

    /**
     * Entrées jamais masquées : « Configuration > Plugins » mène à la page de réglage du plugin.
     * Un secteur qui en contient une ne peut pas non plus être masqué en entier.
     */
    private const PROTECTED_ENTRIES = [
        'config' => ['plugin'],
    ];

    /** Secteur et entrée du menu qui mènent à la page « Intitulés ». */
    private const DROPDOWNS_SECTOR = 'config';
    private const DROPDOWNS_ENTRY  = 'commondropdown';

    /** Types sans entrée à eux : celle du menu où GLPI les range. */
    private const PARENT_ENTRIES = [
        'DCRoom'           => 'datacenter',
        'DatabaseInstance' => 'database',
    ];

    /** Entrée des composants (« Item_Device… ») qui n'ont pas la leur. */
    private const DEVICES_ENTRY = 'commondevice';

    /** Repère posé dans un secteur de $_SESSION['glpimenu'] : valeurs d'origine des champs modifiés. */
    private const ORIGINAL = '_custombranding_original';

    /** Champs d'un secteur que le filtrage de la session peut modifier. */
    private const SESSION_FIELDS = ['content', 'default_dashboard', 'default'];

    /** Bornes de la configuration stockée. */
    private const MAX_KEY_LENGTH = 255;
    private const MAX_ENTRIES    = 500;

    /**
     * Hook « redefine_menus » : appelé par GLPI juste avant d'afficher le menu
     * (interface standard et interface simplifiée ; seule la première est filtrée).
     *
     * Toujours appliqué, même sans entrée masquée : il rétablit aussi les entrées
     * qu'on vient de réafficher dans la session des utilisateurs déjà connectés.
     *
     * @param mixed $menu Menu fourni par GLPI
     *
     * @return mixed Menu à afficher
     */
    public static function apply($menu)
    {
        if (!is_array($menu) || Session::getCurrentInterface() !== 'central') {
            return $menu;
        }

        // Compte client (GLPI 12) : « Configuration » et « Entités » toujours retirés. Profil de
        // l'équipe : sections masquées pour lui seul.
        $hidden = self::getHidden();
        foreach ([PluginCustombrandingClientpages::getHiddenMenu(), PluginCustombrandingTeamprofiles::getHiddenMenu()] as $more) {
            foreach ($more as $sector => $entries) {
                $hidden[$sector] = ($hidden[$sector] ?? []) + $entries;
            }
        }
        self::filterSession($hidden);

        return self::hideInMenu(PluginCustombrandingAssetmenu::moveSoftware(self::restore($menu)), $hidden);
    }

    /**
     * Filtre le menu de la session (lu par « Chercher dans le menu »).
     *
     * @param array<string, array<string, true>> $hidden
     *
     * @return void
     */
    private static function filterSession(array $hidden): void
    {
        if (isset($_SESSION['glpimenu']) && is_array($_SESSION['glpimenu'])) {
            $_SESSION['glpimenu'] = self::hideInSession(
                self::restore($_SESSION['glpimenu']),
                PluginCustombrandingAssetmenu::toNativePlaces($hidden),
                PluginCustombrandingDropdowns::getHidden()
            );
        }
    }

    /**
     * Entrées masquées, revalidées à la lecture.
     *
     * @return array<string, array<string, true>> secteur => [clé d'entrée => true]
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get('menu_hidden');
        if ($raw === '') {
            return [];
        }
        return self::normalize(json_decode($raw, true));
    }

    /**
     * Types dont l'entrée n'est pas masquée du menu. Un type sans entrée dans le menu est gardé.
     * Si tous sont masqués, la liste est rendue entière : elle ne doit pas rester vide.
     *
     * @param array<int, string> $types
     *
     * @return array<int, string>
     */
    public static function visibleTypes(array $types): array
    {
        $hidden = self::getHidden();
        if (count($hidden) === 0) {
            return $types;
        }

        // Clé d'entrée => visible dans au moins un secteur.
        $entries = [];
        foreach (self::getMenuTypes() as $sector => $menu_types) {
            foreach ($menu_types as $type) {
                if (is_string($type) && $type !== '') {
                    $key           = strtolower($type);
                    $entries[$key] = ($entries[$key] ?? false)
                        || (!isset($hidden[$sector][self::SECTOR]) && !isset($hidden[$sector][$key]));
                }
            }
        }

        $visible = [];
        foreach ($types as $type) {
            $key = strtolower($type);
            if (!isset($entries[$key])) {
                $key = self::PARENT_ENTRIES[$type]
                    ?? (is_subclass_of($type, Item_Devices::class) ? self::DEVICES_ENTRY : $key);
            }
            if ($entries[$key] ?? true) {
                $visible[] = $type;
            }
        }
        return count($visible) > 0 ? $visible : $types;
    }

    /**
     * Types du menu « Parc », applications comprises, dans l'ordre du menu, sans ceux masqués pour
     * tous.
     *
     * @return array<int, string>
     */
    public static function getAssetTypes(): array
    {
        return self::visibleTypes(array_values(array_filter(
            self::getMenuTypes()['assets'] ?? [],
            static function ($type): bool {
                return is_string($type) && is_subclass_of($type, CommonDBTM::class);
            }
        )));
    }

    /**
     * Entrées proposées dans le formulaire, dans l'ordre du menu de l'utilisateur courant,
     * complété des entrées que son profil ne voit pas faute de droit (ex. « Changements »
     * pour un profil sans droit sur les changements) : elles restent masquables pour les
     * profils qui les voient.
     *
     * @return array<string, array{title: string, icon: string, can_hide_sector: bool, entries: array<string, array{title: string, icon: string}>}>
     */
    public static function getChoices(): array
    {
        $choices = [];
        $menu    = Html::generateMenuSession();
        // Hors production, GLPI régénère le menu à chaque appel et remplace celui de la
        // session, déjà filtré par l'en-tête de la page : il faut le filtrer à nouveau.
        if (Session::getCurrentInterface() === 'central') {
            self::filterSession(self::getHidden());
        }
        $types = self::getMenuTypes();
        foreach (PluginCustombrandingAssetmenu::moveSoftware(self::restore($menu)) as $sector => $category) {
            $sector = (string) $sector;
            if (!self::isValidSector($sector) || !is_array($category)) {
                continue;
            }
            $content = isset($category['content']) && is_array($category['content']) ? $category['content'] : [];

            $entries = [];
            if (isset($category['default_dashboard'])) {
                $entries[self::DASHBOARD] = [
                    'title' => __('Dashboard'),
                    'icon'  => 'ti ti-dashboard',
                ];
            }
            foreach ($content as $key => $entry) {
                $key = (string) $key;
                if (
                    !is_array($entry)
                    || !isset($entry['page'])
                    || !isset($entry['title'])
                    || (string) $entry['title'] === ''
                    || !self::isValidKey($key)
                    || self::isProtected($sector, $key)
                    // « Global » de GLPI 12 : devenue « Hardware », qui suit les types de matériel.
                    || ($sector === 'assets' && $key === 'allassets' && PluginCustombrandingAssetmenu::isActive())
                ) {
                    continue;
                }
                $entries[$key] = [
                    'title' => (string) $entry['title'],
                    'icon'  => (string) ($entry['icon'] ?? ''),
                ];
            }
            $entries = self::addEntriesWithoutRight($sector, $entries, $types[$sector] ?? []);

            if (count($entries) > 0) {
                $choices[$sector] = [
                    'title'           => (string) ($category['title'] ?? $sector),
                    'icon'            => (string) ($category['icon'] ?? ''),
                    'can_hide_sector' => !self::isProtected($sector, self::SECTOR),
                    'entries'         => $entries,
                ];
            }
        }
        return $choices;
    }

    /**
     * Types que GLPI range dans chaque secteur du menu (les siens, puis ceux des plugins
     * actifs), dans l'ordre du menu, quels que soient les droits de l'utilisateur courant.
     * Même lecture que Html::generateMenuSession().
     *
     * @return array<string, array<int, mixed>> secteur => [type, …]
     */
    private static function getMenuTypes(): array
    {
        /** @var array<string, mixed> $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;

        $types = [];
        if (method_exists(Html::class, 'getMenuInfos')) {
            foreach (Html::getMenuInfos() as $sector => $category) {
                $types[(string) $sector] = is_array($category) && isset($category['types']) && is_array($category['types'])
                    ? array_values($category['types'])
                    : [];
            }
        }

        $types = PluginCustombrandingAssetmenu::moveSoftwareType($types);

        $to_add = $PLUGIN_HOOKS['menu_toadd'] ?? [];
        if (!is_array($to_add)) {
            return $types;
        }
        foreach ($to_add as $plugin => $items) {
            if (!is_array($items) || !Plugin::isPluginActive((string) $plugin)) {
                continue;
            }
            foreach ($items as $sector => $value) {
                $sector = (string) $sector;
                if (is_array($value)) {
                    foreach ($value as $type) {
                        $types[$sector][] = $type;
                    }
                } elseif (isset($types[$sector])) {
                    $types[$sector][] = $value;
                }
            }
        }
        return $types;
    }

    /**
     * Ajoute aux entrées d'un secteur celles des types que le profil de l'utilisateur courant
     * ne voit pas faute de droit, à leur place dans le menu de GLPI : avant le type suivant
     * déjà présent, sinon en fin de secteur. La clé est celle que GLPI leur donne dans le menu
     * des profils qui les voient (nom du type en minuscules).
     *
     * Les entrées qu'un type ajoute à côté de la sienne (ex. « Créer un ticket » pour les
     * tickets) ne sont connues que par son menu : sans le droit, elles restent absentes.
     *
     * @param string $sector
     * @param array<string, array{title: string, icon: string}> $entries Entrées du menu courant, dans l'ordre
     * @param array<int, mixed> $types Types du secteur, dans l'ordre du menu de GLPI
     *
     * @return array<string, array{title: string, icon: string}>
     */
    private static function addEntriesWithoutRight(string $sector, array $entries, array $types): array
    {
        $keys = [];
        foreach ($types as $type) {
            if (is_string($type) && $type !== '') {
                $keys[] = ['type' => $type, 'key' => strtolower($type)];
            }
        }

        foreach ($keys as $index => $item) {
            $key = $item['key'];
            if (isset($entries[$key]) || !self::isValidKey($key) || self::isProtected($sector, $key)) {
                continue;
            }
            $entry = self::describeTypeWithoutRight($item['type']);
            if ($entry === null) {
                continue;
            }

            $before = null;
            for ($next = $index + 1, $count = count($keys); $next < $count; $next++) {
                if (isset($entries[$keys[$next]['key']])) {
                    $before = $keys[$next]['key'];
                    break;
                }
            }
            $entries = self::insertBefore($entries, $before, $key, $entry);
        }
        return $entries;
    }

    /**
     * Intitulé et icône d'un type du menu que l'utilisateur courant ne peut pas voir faute
     * de droit dans son profil : droit de lecture du type absent, ou type non consultable.
     *
     * Un type sans droit de profil (« $rightname » vide), ou que l'utilisateur peut voir mais
     * qui manque à son menu pour une autre raison (catalogue de services désactivé dans
     * l'entité, type jamais affiché), n'est pas repris : il n'apparaît dans le menu de personne.
     *
     * @param string $type
     *
     * @return array{title: string, icon: string}|null
     */
    private static function describeTypeWithoutRight(string $type): ?array
    {
        try {
            if (
                !class_exists($type)
                || !is_subclass_of($type, CommonGLPI::class)
                || !property_exists($type, 'rightname')
                || (string) $type::$rightname === ''
                || ($type::canView() && Session::haveRight((string) $type::$rightname, READ))
            ) {
                return null;
            }
            $title = (string) $type::getMenuName();
            $icon  = method_exists($type, 'getIcon') ? (string) $type::getIcon() : '';
        } catch (Throwable $e) {
            return null;
        }
        return $title === '' ? null : ['title' => $title, 'icon' => $icon];
    }

    /**
     * @param array<string, array{title: string, icon: string}> $entries
     * @param string|null $before Clé avant laquelle insérer ; null ou absente : en fin de liste
     * @param string $key
     * @param array{title: string, icon: string} $entry
     *
     * @return array<string, array{title: string, icon: string}>
     */
    private static function insertBefore(array $entries, ?string $before, string $key, array $entry): array
    {
        if ($before === null || !isset($entries[$before])) {
            $entries[$key] = $entry;
            return $entries;
        }
        $result = [];
        foreach ($entries as $current => $value) {
            if ((string) $current === $before) {
                $result[$key] = $entry;
            }
            $result[$current] = $value;
        }
        return $result;
    }

    /**
     * Nouvelle configuration à partir du formulaire.
     *
     * Les entrées affichées dans le formulaire prennent l'état de leur case, de même que
     * « Masquer toute la section ». Les entrées masquées que le formulaire n'affichait pas
     * (plugin désactivé, entrée qu'un type ajoute à la sienne et que l'administrateur qui
     * enregistre ne voit pas…) restent masquées.
     *
     * @param mixed $posted     Valeur reçue pour « menu_hidden » : [secteur => [clé, …]]
     * @param bool  $is_glpi10  GLPI 10 transmet $_POST échappé pour SQL et encodé en HTML
     *
     * @return string valeur à stocker (JSON non échappé pour SQL), chaîne vide si rien n'est masqué
     */
    public static function buildFromPost($posted, bool $is_glpi10): string
    {
        $choices = self::getChoices();
        $hidden  = self::getHidden();

        foreach ($choices as $sector => $category) {
            foreach (array_keys($category['entries']) as $key) {
                unset($hidden[$sector][$key]);
            }
            if ($category['can_hide_sector']) {
                unset($hidden[$sector][self::SECTOR]);
            }
            if (isset($hidden[$sector]) && count($hidden[$sector]) === 0) {
                unset($hidden[$sector]);
            }
        }

        if (is_array($posted)) {
            foreach ($posted as $sector => $keys) {
                $sector = (string) $sector;
                if (!isset($choices[$sector]) || !is_array($keys)) {
                    continue;
                }
                foreach ($keys as $key) {
                    if (!is_string($key)) {
                        continue;
                    }
                    if ($is_glpi10) {
                        $key = html_entity_decode(stripslashes($key), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    $allowed = $key === self::SECTOR
                        ? $choices[$sector]['can_hide_sector']
                        : isset($choices[$sector]['entries'][$key]);
                    if ($allowed) {
                        $hidden[$sector][$key] = true;
                    }
                }
            }
        }

        return self::encode(self::normalize(self::toLists($hidden)));
    }

    /**
     * Carte « Menu » du formulaire de configuration (dans le formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $choices = self::getChoices();
        $hidden  = self::getHidden();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-menu-2 me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Menu', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        echo '<input type="hidden" name="menu_form" value="1">';

        foreach ($choices as $sector => $category) {
            $sector_hidden = $category['can_hide_sector'] && isset($hidden[$sector][self::SECTOR]);

            echo '<fieldset class="py-2 border-bottom custombranding-menu-sector">';
            // Taille du texte normale : Bootstrap agrandit celle de <legend>.
            echo '<legend class="d-flex flex-wrap align-items-center justify-content-between gap-2 float-none w-100 mb-2" style="font-size: inherit">';
            echo '<span class="form-label fw-bold mb-0">';
            if ($category['icon'] !== '') {
                echo '<i class="' . PluginCustombrandingToolbox::e($category['icon']) . ' me-1" aria-hidden="true"></i>';
            }
            echo PluginCustombrandingToolbox::e($category['title']) . '</span>';
            if ($category['can_hide_sector']) {
                echo '<label class="form-check form-switch mb-0 fw-normal">'
                    . '<input type="checkbox" class="form-check-input custombranding-menu-sector-toggle"'
                    . ' name="menu_hidden[' . PluginCustombrandingToolbox::e($sector) . '][]"'
                    . ' value="' . PluginCustombrandingToolbox::e(self::SECTOR) . '"'
                    . ($sector_hidden ? ' checked' : '') . '>'
                    . '<span class="form-check-label">'
                    . PluginCustombrandingToolbox::e(__('Hide the whole section', 'custombranding'))
                    . '</span></label>';
            }
            echo '</legend>';

            // Section masquée : ses cases sont repliées mais restent dans le formulaire (et sont
            // envoyées), pour retrouver ces choix le jour où l'on réaffiche la section.
            echo '<div class="row g-1 custombranding-menu-entries' . ($sector_hidden ? ' d-none' : '') . '">';
            foreach ($category['entries'] as $key => $entry) {
                $id = 'custombranding_menu_' . md5($sector . '|' . $key);
                echo '<div class="col-12 col-sm-6 col-lg-4 col-xl-3">';
                echo '<label class="form-check mb-1">'
                    . '<input type="checkbox" class="form-check-input" id="' . PluginCustombrandingToolbox::e($id) . '"'
                    . ' name="menu_hidden[' . PluginCustombrandingToolbox::e($sector) . '][]"'
                    . ' value="' . PluginCustombrandingToolbox::e($key) . '"'
                    . (isset($hidden[$sector][$key]) ? ' checked' : '') . '>'
                    . '<span class="form-check-label">';
                if ($entry['icon'] !== '') {
                    echo '<i class="' . PluginCustombrandingToolbox::e($entry['icon']) . ' me-1" aria-hidden="true"></i>';
                }
                echo PluginCustombrandingToolbox::e($entry['title']) . '</span></label>';
                echo '</div>';
            }
            echo '</div>';
            echo '</fieldset>';
        }

        echo '</div></div>';

        // « Masquer toute la section » replie la liste des entrées de la section.
        echo Html::scriptBlock(<<<'JS'
            (function () {
                document.querySelectorAll('.custombranding-menu-sector-toggle').forEach(function (toggle) {
                    var fieldset = toggle.closest('.custombranding-menu-sector');
                    var entries = fieldset.querySelector('.custombranding-menu-entries');
                    toggle.addEventListener('change', function () {
                        entries.classList.toggle('d-none', toggle.checked);
                    });
                });
            })();
            JS);
    }

    /**
     * Menu affiché : les entrées masquées perdent leur lien « page » (le menu latéral ne
     * les dessine plus) mais gardent leur titre et leurs liens d'action, utilisés par le fil
     * d'Ariane et les boutons « Ajouter »… quand on ouvre la page autrement. Un secteur
     * masqué en entier, ou sans entrée visible, n'est plus affiché du tout.
     *
     * @param array $menu
     * @param array<string, array<string, true>> $hidden
     *
     * @return array
     */
    private static function hideInMenu(array $menu, array $hidden): array
    {
        foreach ($menu as $sector => $category) {
            if (!is_array($category) || !isset($hidden[(string) $sector])) {
                continue;
            }
            $hide = $hidden[(string) $sector];
            $all  = isset($hide[self::SECTOR]);

            if ($all || isset($hide[self::DASHBOARD])) {
                unset($category['default_dashboard']);
            }

            if (isset($category['content']) && is_array($category['content'])) {
                $has_visible_entry = false;
                foreach ($category['content'] as $key => $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    if ($all || isset($hide[(string) $key])) {
                        unset($category['content'][$key]['page']);
                    } elseif (isset($entry['page'])) {
                        $has_visible_entry = true;
                    }
                }
                if (!$has_visible_entry) {
                    $category['display'] = false;
                }
            }
            if ($all) {
                // Aussi pour un secteur réduit à un lien (sans entrées).
                $category['display'] = false;
            }

            $menu[$sector] = $category;
        }
        return $menu;
    }

    /**
     * Menu de la session (lu par « Chercher dans le menu ») : les entrées masquées sont
     * vidées, et le lien du secteur ne mène plus à une page masquée. Les intitulés masqués
     * (sous-entrées de « Configuration > Intitulés ») sont vidés de la même façon.
     *
     * @param array $menu Menu de session déjà restauré
     * @param array<string, array<string, true>> $hidden
     * @param array<string, true> $dropdowns Intitulés masqués : [classe => true]
     *
     * @return array
     */
    private static function hideInSession(array $menu, array $hidden, array $dropdowns): array
    {
        foreach ($menu as $sector => $category) {
            if (!is_array($category)) {
                continue;
            }
            $hide             = $hidden[(string) $sector] ?? [];
            $all              = isset($hide[self::SECTOR]);
            $filter_dropdowns = (string) $sector === self::DROPDOWNS_SECTOR && count($dropdowns) > 0;
            if (count($hide) === 0 && !$filter_dropdowns) {
                continue;
            }

            $original = [];
            foreach (self::SESSION_FIELDS as $field) {
                if (array_key_exists($field, $category)) {
                    $original[$field] = $category[$field];
                }
            }

            $changed      = false;
            $hidden_pages = [];
            $first_page   = null;

            if (($all || isset($hide[self::DASHBOARD])) && isset($category['default_dashboard'])) {
                unset($category['default_dashboard']);
                $changed = true;
            }

            if (isset($category['content']) && is_array($category['content'])) {
                foreach ($category['content'] as $key => $entry) {
                    // Secteur entier : seulement les vraies entrées (un secteur de plugin
                    // « multi-entrées » mêle à son contenu des valeurs comme son titre).
                    if (isset($hide[(string) $key]) || ($all && is_array($entry))) {
                        if (is_array($entry) && isset($entry['page'])) {
                            $hidden_pages[] = $entry['page'];
                        }
                        // Entrée vidée mais gardée : sans titre ni page, la recherche et le menu
                        // l'ignorent, et le code qui teste sa présence (ex. plugin rapport,
                        // Menu::refreshSessionCache()) la voit toujours.
                        $category['content'][$key] = [];
                        $changed = true;
                        continue;
                    }
                    if (
                        $filter_dropdowns
                        && (string) $key === self::DROPDOWNS_ENTRY
                        && is_array($entry)
                        && isset($entry['options'])
                        && is_array($entry['options'])
                    ) {
                        foreach (array_keys($entry['options']) as $itemtype) {
                            if (isset($dropdowns[(string) $itemtype])) {
                                // Même principe : sans titre, la recherche l'ignore.
                                $category['content'][$key]['options'][$itemtype] = [];
                                $changed = true;
                            }
                        }
                    }
                    if ($first_page === null && is_array($entry) && isset($entry['page'])) {
                        $first_page = $entry['page'];
                    }
                }
            }

            if ($all && (isset($category['default']) || isset($category['default_dashboard']))) {
                // Secteur réduit à un lien : il disparaît aussi de la recherche.
                unset($category['default'], $category['default_dashboard']);
                $changed = true;
            }

            if (!$changed) {
                continue;
            }

            if (isset($category['default']) && in_array($category['default'], $hidden_pages, true)) {
                if ($first_page !== null) {
                    $category['default'] = $first_page;
                } else {
                    unset($category['default']);
                }
            }
            if ($first_page === null && isset($category['content'])) {
                // Plus aucune entrée visible : le secteur disparaît de la recherche.
                unset($category['default'], $category['default_dashboard']);
            }

            $category[self::ORIGINAL] = $original;
            $menu[$sector]            = $category;
        }
        return $menu;
    }

    /**
     * Rétablit les valeurs d'origine gardées dans les secteurs filtrés.
     *
     * @param array $menu
     *
     * @return array
     */
    private static function restore(array $menu): array
    {
        foreach ($menu as $sector => $category) {
            if (!is_array($category) || !array_key_exists(self::ORIGINAL, $category)) {
                continue;
            }
            $original = $category[self::ORIGINAL];
            unset($category[self::ORIGINAL]);
            if (is_array($original)) {
                foreach (self::SESSION_FIELDS as $field) {
                    if (array_key_exists($field, $original)) {
                        $category[$field] = $original[$field];
                    } else {
                        unset($category[$field]);
                    }
                }
            }
            $menu[$sector] = $category;
        }
        return $menu;
    }

    /**
     * Valide une configuration décodée : secteurs et clés valides, entrées protégées retirées.
     *
     * @param mixed $raw [secteur => [clé, …]]
     *
     * @return array<string, array<string, true>>
     */
    private static function normalize($raw): array
    {
        $hidden = [];
        $count  = 0;
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $sector => $keys) {
            $sector = (string) $sector;
            if (!self::isValidSector($sector) || !is_array($keys)) {
                continue;
            }
            foreach ($keys as $key) {
                if (!is_string($key) || !self::isValidKey($key) || self::isProtected($sector, $key)) {
                    continue;
                }
                if (++$count > self::MAX_ENTRIES) {
                    break 2;
                }
                $hidden[$sector][$key] = true;
            }
        }
        return $hidden;
    }

    /**
     * @param array<string, array<string, true>> $hidden
     *
     * @return array<string, string[]>
     */
    private static function toLists(array $hidden): array
    {
        $lists = [];
        foreach ($hidden as $sector => $keys) {
            $lists[(string) $sector] = array_map('strval', array_keys($keys));
        }
        return $lists;
    }

    /**
     * @param array<string, array<string, true>> $hidden
     *
     * @return string JSON, chaîne vide si rien n'est masqué
     */
    private static function encode(array $hidden): string
    {
        if (count($hidden) === 0) {
            return '';
        }
        // Objet forcé au premier niveau ; listes conservées au second.
        $json = json_encode((object) self::toLists($hidden), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }

    /**
     * Clé de secteur utilisable telle quelle dans un nom de champ de formulaire.
     *
     * @param string $sector
     *
     * @return bool
     */
    private static function isValidSector(string $sector): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $sector) === 1;
    }

    /**
     * Clé d'entrée : texte sur une ligne, longueur bornée (les noms de classes
     * avec espace de noms contiennent des « \ »).
     *
     * @param string $key
     *
     * @return bool
     */
    private static function isValidKey(string $key): bool
    {
        return $key !== ''
            && strlen($key) <= self::MAX_KEY_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $key) === 0;
    }

    /**
     * @param string $sector
     * @param string $key
     *
     * @return bool
     */
    private static function isProtected(string $sector, string $key): bool
    {
        if ($key === self::SECTOR) {
            return isset(self::PROTECTED_ENTRIES[$sector]);
        }
        return in_array($key, self::PROTECTED_ENTRIES[$sector] ?? [], true);
    }
}
