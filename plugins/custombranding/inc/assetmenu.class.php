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
 * Menu « Parc » en deux entrées (GLPI 12, interface standard), pour tous les profils :
 *
 *  - « Hardware » remplace les entrées des types de matériel (ordinateurs, matériels réseau,
 *    imprimantes…) : c'est la liste « Global » de GLPI, limitée au matériel. Une barre de filtres,
 *    en haut, mène à la liste native de chaque famille ; le matériel réseau y est détaillé par type
 *    (AP, routeur, switch…) ;
 *  - « Software » : les applications du client à protéger. Ce sont les « Applicatifs » de GLPI, que
 *    GLPI range dans « Gestion ». Leur barre filtre par statut.
 *
 * Rien ne change dans les droits : une famille masquée du menu (carte « Menu »), ou masquée à un
 * client (PluginCustombrandingClienttypes), n'est ni dans la barre ni dans la liste.
 */
class PluginCustombrandingAssetmenu
{
    /** Type de GLPI affiché sous « Software ». */
    public const SOFTWARE = 'Appliance';

    /** Statuts créés pour les applications : {"<id du statut>": "<couleur>"}, vide tant que rien n'est créé. */
    public const STATES_KEY = 'software_states';

    /** Liste de GLPI affichée sous « Hardware ». */
    private const HARDWARE = 'AllAssets';

    /** Types de la liste « Global » qui ne sont pas du matériel. */
    private const NOT_HARDWARE = ['SoftwareLicense', 'Certificate', 'Unmanaged', self::SOFTWARE];

    /** Statuts d'une application, dans l'ordre de la barre => couleur de la pastille. */
    private const STATES = ['Protégé' => 'green', 'En cours' => 'azure', 'À protéger' => 'orange'];

    /** Colonnes des deux listes dans GLPI (« native »), et celles qui les remplacent. */
    private const COLUMNS = [
        // Statut, fabricant, numéro de série. La liste « Global » n'a ni modèle ni lieu.
        self::HARDWARE => ['native' => [31], 'new' => [31, 23, 5]],
        // Type, statut, éléments rattachés, environnement, contrat.
        self::SOFTWARE => ['native' => [2, 3, 4, 5], 'new' => [11, 32, 5, 10, 29]],
    ];

    /**
     * @return bool
     */
    public static function isActive(): bool
    {
        return PluginCustombrandingToolbox::isGlpi12OrLater();
    }

    /**
     * Hook « item_empty » sur Appliance : « Associable à un ticket » cochée sur une nouvelle
     * application. GLPI l'affiche décochée, alors que la base la veut cochée et qu'un matériel l'est
     * toujours : sans elle, le client ne peut pas ouvrir de ticket sur l'application.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function onEmptySoftware($item): void
    {
        if ($item instanceof Appliance && ($item->fields['is_helpdesk_visible'] ?? null) === '') {
            $item->fields['is_helpdesk_visible'] = 1;
        }
    }

    /**
     * @return string
     */
    private static function getHardwareLabel(): string
    {
        return __('Hardware', 'custombranding');
    }

    /**
     * Nom d'un type du menu « Parc » : « Software » pour les applications, sinon celui de GLPI.
     *
     * @param string $type
     *
     * @return string
     */
    public static function getTypeLabel(string $type): string
    {
        return $type === self::SOFTWARE
            ? __('Software', 'custombranding')
            : (string) $type::getTypeName(Session::getPluralNumber());
    }

    // ---------------------------------------------------------------------------------------
    // Menu
    // ---------------------------------------------------------------------------------------

    /**
     * Les applications passent de « Gestion » à « Parc ».
     *
     * @param array $menu menu de GLPI, avant le retrait des entrées masquées
     *
     * @return array
     */
    public static function moveSoftware(array $menu): array
    {
        $key   = strtolower(self::SOFTWARE);
        $entry = $menu['management']['content'][$key] ?? null;
        if (!self::isActive() || !is_array($entry) || !is_array($menu['assets'] ?? null)) {
            return $menu;
        }

        unset($menu['management']['content'][$key]);
        $menu['management'] = self::fixSector($menu['management']);

        $menu['assets']['content'][$key] = array_merge($entry, [
            'title'    => self::getTypeLabel(self::SOFTWARE),
            'icon'     => 'ti ti-shield-check',
            'shortcut' => '',
        ]);
        $menu['assets'] = self::fixSector($menu['assets']);
        return $menu;
    }

    /**
     * Même déplacement pour les types que GLPI range dans chaque secteur.
     *
     * @param array<string, array<int, mixed>> $types secteur => [type, …]
     *
     * @return array<string, array<int, mixed>>
     */
    public static function moveSoftwareType(array $types): array
    {
        $index = array_search(self::SOFTWARE, $types['management'] ?? [], true);
        if (self::isActive() && $index !== false && isset($types['assets'])) {
            array_splice($types['management'], $index, 1);
            $types['assets'][] = self::SOFTWARE;
        }
        return $types;
    }

    /**
     * Entrées masquées, aux places de GLPI : le menu de la session (« Chercher dans le menu ») garde
     * les applications dans « Gestion ».
     *
     * @param array<string, array<string, true>> $hidden
     *
     * @return array<string, array<string, true>>
     */
    public static function toNativePlaces(array $hidden): array
    {
        if (self::isActive()) {
            $key = strtolower(self::SOFTWARE);
            unset($hidden['management'][$key]);
            if (isset($hidden['assets'][$key])) {
                $hidden['management'][$key] = true;
            }
        }
        return $hidden;
    }

    /**
     * Hook « redefine_menus », après tous les autres changements du menu : « Hardware » à la place
     * des types de matériel, puis « Software », puis le reste.
     *
     * @param mixed $menu
     *
     * @return mixed
     */
    public static function adaptMenu($menu)
    {
        if (
            !self::isActive()
            || Session::getCurrentInterface() !== 'central'
            || !is_array($menu)
            || !is_array($menu['assets']['content'] ?? null)
        ) {
            return $menu;
        }

        $content  = $menu['assets']['content'];
        $global   = strtolower(self::HARDWARE);
        $software = strtolower(self::SOFTWARE);
        $current  = $global;
        $visible  = false;
        foreach (self::getHardwareTypes() as $type) {
            $key = strtolower($type);
            if (!is_array($content[$key] ?? null)) {
                continue;
            }
            $visible = $visible || isset($content[$key]['page']);
            // Sans « page », l'entrée n'est plus dessinée ; ses boutons (« Ajouter »…) restent. Son
            // titre est celui de l'entrée que GLPI doit surligner.
            unset($content[$key]['page']);
            $content[$key]['title'] = self::getHardwareLabel();
            if (self::isCurrentPage($type::getSearchURL(false)) || self::isCurrentPage($type::getFormURL(false))) {
                $current = $key;
            }
        }

        // Sur la page d'un type, c'est son entrée qui porte le lien : le fil d'Ariane de GLPI suit
        // l'entrée du type affiché.
        $first = [];
        if ($visible) {
            $first[$current] = array_merge($content[$current] ?? [], [
                'title'    => self::getHardwareLabel(),
                'page'     => AllAssets::getSearchURL(false),
                'icon'     => 'ti ti-devices',
                'shortcut' => '',
            ]);
        }
        unset($content[$global]);
        if (isset($content[$software])) {
            $first[$software] = $content[$software];
        }
        $menu['assets']['content'] = $first + $content;
        $menu['assets']            = self::fixSector($menu['assets']);

        return self::isSoftwarePage() && isset($content[$software]) ? self::swapSectors($menu) : $menu;
    }

    /**
     * Lien et affichage d'un secteur dont les entrées ont changé.
     *
     * @param array $sector
     *
     * @return array
     */
    private static function fixSector(array $sector): array
    {
        $pages = [];
        foreach (is_array($sector['content'] ?? null) ? $sector['content'] : [] as $entry) {
            if (is_array($entry) && isset($entry['page'])) {
                $pages[] = $entry['page'];
            }
        }
        if ($pages === []) {
            $sector['display'] = false;
        } elseif (!in_array($sector['default'] ?? null, $pages, true)) {
            $sector['default'] = $pages[0];
        }
        return $sector;
    }

    /**
     * Sur la page d'une application, GLPI surligne le secteur « management » et y cherche le fil
     * d'Ariane. Le menu est dessiné dans l'ordre du tableau, sans regarder ses clés : « Parc » et
     * « Gestion » échangent les leurs, le temps de cette page.
     *
     * @param array $menu
     *
     * @return array
     */
    private static function swapSectors(array $menu): array
    {
        // Le plugin formule range « Gestion » par le même hook, parfois après celui-ci : il ne la
        // trouverait plus sous sa clé.
        if (Plugin::isPluginActive('formule')) {
            Plugin::includeHook('formule');
            if (function_exists('plugin_formule_redefine_menus')) {
                $menu = plugin_formule_redefine_menus($menu);
            }
        }

        $keys    = ['assets' => 'management', 'management' => 'assets'];
        $swapped = [];
        foreach ($menu as $sector => $category) {
            $swapped[$keys[$sector] ?? $sector] = $category;
        }
        return $swapped;
    }

    // ---------------------------------------------------------------------------------------
    // Page demandée
    // ---------------------------------------------------------------------------------------

    /**
     * @param string $url adresse d'une page de GLPI, sans la racine de l'application
     *
     * @return bool c'est la page demandée (les types ajoutés à GLPI partagent la leur, avec « class »)
     */
    private static function isCurrentPage(string $url): bool
    {
        $path    = (string) parse_url($url, PHP_URL_PATH);
        $request = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if ($path === '' || substr($request, -strlen($path)) !== $path) {
            return false;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        foreach ($params as $name => $value) {
            if (($_GET[$name] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return bool liste ou fiche d'une application
     */
    private static function isSoftwarePage(): bool
    {
        return self::isCurrentPage(Appliance::getSearchURL(false)) || self::isCurrentPage(Appliance::getFormURL(false));
    }

    // ---------------------------------------------------------------------------------------
    // Liste « Hardware »
    // ---------------------------------------------------------------------------------------

    /**
     * @return string[] types de matériel du menu « Parc », dans l'ordre du menu, sans ceux masqués
     */
    private static function getHardwareTypes(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return array_values(array_diff(
            array_intersect(array_unique(PluginCustombrandingMenu::getAssetTypes()), $CFG_GLPI['asset_types']),
            self::NOT_HARDWARE
        ));
    }

    /**
     * La liste « Global » de GLPI réunit tous les types de « asset_types », licences et certificats
     * compris : elle ne garde que le matériel, le temps de la page.
     *
     * @return void
     */
    private static function restrictToHardware(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $types = self::getHardwareTypes();
        if ($types !== []) {
            $CFG_GLPI['asset_types'] = $types;
        }
    }

    /**
     * Hook « add_default_where » : les listes qui réunissent plusieurs types (« Global », réservations)
     * ont toujours une condition de base, à laquelle GLPI ajoute celles de chaque type.
     *
     * @param mixed $params [type, critères]
     *
     * @return mixed
     */
    public static function addDefaultWhere($params)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $table = is_array($params) && is_string($params[0] ?? null) ? ($CFG_GLPI['union_search_type'][$params[0]] ?? null) : null;
        if (self::isActive() && $table !== null && is_array($params[1] ?? null)) {
            // Sans valeur liée : GLPI remplace le nom de la table par celui de chaque type.
            $params[1][] = ['NOT' => [$table . '.id' => null]];
        }
        return $params;
    }

    /**
     * Hook « post_init » : rechargement de la liste (tri, page suivante, filtre) et exports.
     *
     * @return void
     */
    public static function postInit(): void
    {
        if (
            self::isActive()
            && Session::getLoginUserID() !== false
            && in_array(self::HARDWARE, PluginCustombrandingSearchoptions::getListedTypes() ?? [], true)
        ) {
            self::restrictToHardware();
        }
    }

    /**
     * Hook « pre_item_list » : barre de filtres au-dessus de la liste.
     *
     * @param mixed $params ['itemtype' => type listé]
     *
     * @return void
     */
    public static function preItemList($params): void
    {
        $itemtype = is_array($params) ? ($params['itemtype'] ?? null) : null;
        if (!self::isActive() || !is_string($itemtype) || Session::getCurrentInterface() !== 'central') {
            return;
        }

        if ($itemtype === self::HARDWARE) {
            self::restrictToHardware();
        }
        // La même liste peut être affichée ailleurs : la barre est réservée à sa page.
        if (!is_a($itemtype, CommonGLPI::class, true) || !self::isCurrentPage($itemtype::getSearchURL(false))) {
            return;
        }

        try {
            if ($itemtype === self::SOFTWARE) {
                echo self::renderSoftwareBar();
            } elseif ($itemtype === self::HARDWARE || in_array($itemtype, self::getHardwareTypes(), true)) {
                echo self::renderHardwareBar($itemtype);
            }
        } catch (\Throwable $e) {
            // La liste doit toujours s'afficher.
            trigger_error(sprintf('Custom Branding : barre de filtres non affichée : %s', $e->getMessage()), E_USER_WARNING);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Barres de filtres
    // ---------------------------------------------------------------------------------------

    /**
     * @param string $itemtype liste affichée
     *
     * @return string
     */
    private static function renderHardwareBar(string $itemtype): string
    {
        $filters = [];
        $total   = 0;
        $create  = [];
        foreach (self::getHardwareTypes() as $type) {
            if (!$type::canView()) {
                continue;
            }
            foreach (self::getFamilies($type) as $family) {
                $total    += $family['count'];
                $filters[] = $family + ['active' => $type === $itemtype && self::isFiltered($type, $family['criteria'])];
            }
            $add = $itemtype === self::HARDWARE ? ($type::getMenuContent()['links']['add'] ?? null) : null;
            if (is_string($add)) {
                $create[] = ['label' => (string) $type::getTypeName(1), 'icon' => (string) $type::getIcon(), 'url' => Html::getPrefixedUrl($add)];
            }
        }

        array_unshift($filters, [
            'label'  => __('All'),
            'count'  => $total,
            'url'    => self::getListUrl(self::HARDWARE, []),
            'active' => $itemtype === self::HARDWARE,
        ]);
        // Lu par public/js/assetmenu.js : type précis du matériel réseau dans la liste « Tous ».
        $kinds = $itemtype === self::HARDWARE ? self::getNetworkKinds() : [];
        return self::renderBar($filters, $create, $kinds === [] ? '' : ' data-kinds="'
            . PluginCustombrandingToolbox::e((string) json_encode($kinds)) . '"');
    }

    /**
     * Un type de matériel est une famille, sauf les ordinateurs (postes de travail et serveurs) et le
     * matériel réseau (une famille par type).
     *
     * @param string $type
     *
     * @return array<int, array{label: string, count: int, url: string, criteria: array}>
     */
    private static function getFamilies(string $type): array
    {
        if ($type === NetworkEquipment::class) {
            return self::getNetworkFamilies();
        }
        $servers = $type === Computer::class ? self::getServerTypes() : [];
        if ($servers === []) {
            return [self::getFamily($type, self::getTypeLabel($type), [], [])];
        }

        $table   = Computer::getTable();
        $field   = PluginCustombrandingClientassets::getSearchOption(new Computer(), ComputerType::getTable());
        $is      = [];
        $is_not  = [];
        foreach ($servers as $id) {
            $is[]     = ['link' => $is === [] ? 'AND' : 'OR', 'field' => $field, 'searchtype' => 'equals', 'value' => $id];
            $is_not[] = ['link' => 'AND', 'field' => $field, 'searchtype' => 'notequals', 'value' => $id];
        }
        return [
            self::getFamily($type, __('Workstations', 'custombranding'), $is_not, [['NOT' => [$table . '.computertypes_id' => $servers]]]),
            self::getFamily($type, __('Servers', 'custombranding'), $is, [[$table . '.computertypes_id' => $servers]]),
        ];
    }

    /**
     * Matériel réseau : une famille par type utilisé (« Configuration > Intitulés > Types de matériel
     * réseau »), puis les fiches sans type. Une seule famille tant qu'aucune fiche n'a de type.
     *
     * @return array<int, array{label: string, count: int, url: string, criteria: array}>
     */
    private static function getNetworkFamilies(): array
    {
        $type   = NetworkEquipment::class;
        $table  = NetworkEquipmentType::getTable();
        $counts = self::countItems($type, [], $type::getTable() . '.networkequipmenttypes_id');
        $names  = self::getNames($table, array_keys($counts));
        if ($names === []) {
            return [self::getFamily($type, self::getTypeLabel($type), [], [])];
        }

        $untyped = array_sum(array_diff_key($counts, $names));
        if ($untyped > 0) {
            $names[0]  = __('Network without type', 'custombranding');
            $counts[0] = $untyped;
        }
        $field    = PluginCustombrandingClientassets::getSearchOption(new $type(), $table);
        $families = [];
        foreach ($names as $id => $name) {
            $criteria   = [['link' => 'AND', 'field' => $field, 'searchtype' => 'equals', 'value' => $id]];
            $families[] = [
                'label'    => $name,
                'count'    => $counts[$id],
                'url'      => self::getListUrl($type, $criteria),
                'criteria' => $criteria,
            ];
        }
        return $families;
    }

    /**
     * Type précis de chaque matériel réseau que le compte peut voir.
     *
     * @return array<string, int[]> nom du type => identifiants des fiches
     */
    private static function getNetworkKinds(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $type = NetworkEquipment::class;
        if (!in_array($type, self::getHardwareTypes(), true) || !$type::canView()) {
            return [];
        }
        $table = $type::getTable();
        $ids   = [];
        foreach ($DB->request([
            'SELECT' => [$table . '.id', $table . '.networkequipmenttypes_id'],
            'FROM'   => $table,
            'WHERE'  => self::getVisibleCriteria($type),
        ]) as $row) {
            $ids[(int) $row['networkequipmenttypes_id']][] = (int) $row['id'];
        }
        $kinds = [];
        foreach (self::getNames(NetworkEquipmentType::getTable(), array_keys($ids)) as $id => $name) {
            $kinds[$name] = array_merge($kinds[$name] ?? [], $ids[$id]);
        }
        return $kinds;
    }

    /**
     * Noms d'intitulés, dans l'ordre alphabétique.
     *
     * @param string $table
     * @param int[]  $ids
     *
     * @return array<int, string> sans ceux qui n'existent plus
     */
    private static function getNames(string $table, array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $name = $id > 0 ? trim((string) Dropdown::getDropdownName($table, $id, false, true, false, '')) : '';
            if ($name !== '' && $name !== '&nbsp;') {
                $names[$id] = $name;
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /**
     * @param string $type
     * @param string $label
     * @param array  $criteria critères de la liste native
     * @param array  $where    les mêmes, en SQL
     *
     * @return array{label: string, count: int, url: string, criteria: array}
     */
    private static function getFamily(string $type, string $label, array $criteria, array $where): array
    {
        return [
            'label'    => $label,
            'count'    => array_sum(self::countItems($type, $where)),
            'url'      => self::getListUrl($type, $criteria),
            'criteria' => $criteria,
        ];
    }

    /**
     * Types d'ordinateur qui sont des serveurs : ceux réglés dans le plugin perimetre, sinon d'après
     * leur nom (même règle que l'import d'un parc).
     *
     * @return int[]
     */
    public static function getServerTypes(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (Plugin::isPluginActive('perimetre') && is_callable(['GlpiPlugin\\Perimetre\\Family', 'getServerTypeIds'])) {
            return \GlpiPlugin\Perimetre\Family::getServerTypeIds();
        }
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => ComputerType::getTable()]) as $row) {
            if (preg_match(PluginCustombrandingAssetsheet::SERVER_PATTERN, (string) $row['name']) === 1) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    }

    /**
     * @return string
     */
    private static function renderSoftwareBar(): string
    {
        $item   = new Appliance();
        $table  = Appliance::getTable();
        $counts = self::countItems(self::SOFTWARE, [], $table . '.states_id');
        $colors = self::getStateColors();
        $field  = PluginCustombrandingClientassets::getSearchOption($item, State::getTable(), 'completename');

        $states = self::getNames(State::getTable(), array_keys($counts));
        // Les statuts des applications d'abord, dans leur ordre.
        $states = array_intersect_key(array_replace(array_intersect_key($colors, $states), $states), $states);

        $filters = [];
        $badges  = [];
        $any     = false;
        foreach ($states as $id => $name) {
            $criteria  = [['link' => 'AND', 'field' => $field, 'searchtype' => 'equals', 'value' => $id]];
            $active    = self::isFiltered(self::SOFTWARE, $criteria);
            $any       = $any || $active;
            $filters[] = [
                'label'  => $name,
                'count'  => $counts[$id],
                'url'    => self::getListUrl(self::SOFTWARE, $criteria),
                'active' => $active,
            ];
            if (isset($colors[$id])) {
                $badges[$name] = $colors[$id];
            }
        }
        array_unshift($filters, [
            'label'  => __('All'),
            'count'  => array_sum($counts),
            'url'    => self::getListUrl(self::SOFTWARE, []),
            'active' => !$any,
        ]);

        // Lus par public/js/assetmenu.js, qui colore les statuts de la liste.
        return self::renderBar($filters, [], $badges === [] ? '' : ' data-column="' . $field . '" data-states="'
            . PluginCustombrandingToolbox::e((string) json_encode($badges)) . '"');
    }

    /**
     * @param array<int, array{label: string, count: int, url: string, active: bool}> $filters « Tous » d'abord
     * @param array<int, array{label: string, icon: string, url: string}>             $create  bouton « Ajouter »
     * @param string $attributes attributs HTML de la barre, déjà échappés
     *
     * @return string chaîne vide s'il n'y a rien à filtrer ni à ajouter
     */
    private static function renderBar(array $filters, array $create, string $attributes = ''): string
    {
        $e       = [PluginCustombrandingToolbox::class, 'e'];
        $filters = array_values(array_filter($filters, static function (array $filter): bool {
            return $filter['count'] > 0 || $filter['active'];
        }));

        $html = '';
        if (count($filters) > 1) {
            $html .= '<nav class="cb-assetbar__filters" aria-label="' . $e(__('Filter the list', 'custombranding')) . '">';
            foreach ($filters as $filter) {
                $html .= '<a class="cb-assetbar__filter" href="' . $e($filter['url']) . '"' . ($filter['active'] ? ' aria-current="true"' : '') . '>'
                    . $e($filter['label']) . ' <span class="cb-assetbar__count">' . $filter['count'] . '</span></a>';
            }
            $html .= '</nav>';
        }
        if ($create !== []) {
            $html .= '<div class="dropdown cb-assetbar__add"><button type="button" class="btn btn-sm btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">'
                . '<i class="ti ti-plus me-1" aria-hidden="true"></i>' . $e(__('Add')) . '</button><div class="dropdown-menu dropdown-menu-end">';
            foreach ($create as $link) {
                $html .= '<a class="dropdown-item" href="' . $e($link['url']) . '"><i class="' . $e($link['icon']) . ' me-2" aria-hidden="true"></i>'
                    . $e($link['label']) . '</a>';
            }
            $html .= '</div></div>';
        }
        return $html === '' ? '' : '<div class="cb-assetbar"' . $attributes . '>' . $html . '</div>';
    }

    /**
     * @param string $type
     * @param array  $criteria
     *
     * @return string adresse de la liste, avec ces seuls critères
     */
    private static function getListUrl(string $type, array $criteria): string
    {
        $url = $type::getSearchURL();
        return $url . (strpos($url, '?') === false ? '?' : '&')
            . http_build_query(($criteria === [] ? [] : ['criteria' => $criteria]) + ['reset' => 'reset']);
    }

    /**
     * La liste affichée commence-t-elle par ces critères ? D'autres peuvent suivre.
     *
     * @param string $type
     * @param array  $criteria
     *
     * @return bool
     */
    private static function isFiltered(string $type, array $criteria): bool
    {
        // Sans critère dans l'adresse, GLPI reprend ceux de la dernière visite.
        $current = $_GET['criteria'] ?? (isset($_GET['reset']) ? [] : ($_SESSION['glpisearch'][$type]['criteria'] ?? []));
        $current = is_array($current) ? array_values($current) : [];
        foreach ($criteria as $index => $expected) {
            foreach (['field', 'searchtype', 'value'] as $key) {
                $value = is_array($current[$index] ?? null) ? ($current[$index][$key] ?? null) : null;
                if (!is_scalar($value) || (string) $value !== (string) $expected[$key]) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Fiches que la liste de GLPI montre au compte connecté.
     *
     * @param string     $type
     * @param int[]|null $entities entités à la place des entités actives
     *
     * @return array critères SQL
     */
    public static function getVisibleCriteria(string $type, ?array $entities = null): array
    {
        return array_merge(
            PluginCustombrandingClientassets::getListCriteria($type, $entities),
            method_exists($type, 'getAssignableVisiblityCriteria') ? $type::getAssignableVisiblityCriteria() : []
        );
    }

    /**
     * Nombre de ces fiches.
     *
     * @param string $type
     * @param array  $where
     * @param string $group champ de regroupement
     *
     * @return array<int, int> valeur du champ (0 sans regroupement) => nombre
     */
    private static function countItems(string $type, array $where, string $group = ''): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $criteria = ['COUNT' => 'total', 'FROM' => $type::getTable(), 'WHERE' => array_merge(self::getVisibleCriteria($type), $where)];
        if ($group !== '') {
            $criteria['SELECT']  = [$group . ' AS value'];
            $criteria['GROUPBY'] = [$group];
        }
        $counts = [];
        foreach ($DB->request($criteria) as $row) {
            $counts[(int) ($row['value'] ?? 0)] = (int) $row['total'];
        }
        return $counts;
    }

    // ---------------------------------------------------------------------------------------
    // Statuts et colonnes des applications
    // ---------------------------------------------------------------------------------------

    /**
     * @return array<int, string> statut => couleur
     */
    private static function getStateColors(): array
    {
        $colors = json_decode(PluginCustombrandingConfig::get(self::STATES_KEY), true);
        return is_array($colors) ? array_intersect($colors, self::STATES) : [];
    }

    /**
     * Installation et mise à jour, une seule fois : statuts proposés aux seules applications, et
     * colonnes des deux listes si elles sont encore celles de GLPI. Tout se change ensuite dans GLPI
     * (« Configuration > Intitulés > Statuts des éléments », bouton des colonnes de la liste).
     *
     * @return void
     */
    public static function install(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $stored = Config::getConfigurationValues(PluginCustombrandingConfig::CONTEXT, [self::STATES_KEY]);
        if (!empty($stored[self::STATES_KEY])) {
            return;
        }

        $colors = [];
        foreach (self::STATES as $name => $color) {
            $state = new State();
            if ($state->getFromDBByCrit(['name' => $name, 'states_id' => 0])) {
                // Statut déjà utilisé pour autre chose : gardé tel quel, et proposé aussi ici.
                $id         = (int) $state->getID();
                $visibility = new DropdownVisibility();
                $key        = ['itemtype' => State::class, 'items_id' => $id, 'visible_itemtype' => self::SOFTWARE];
                $visibility->getFromDBByCrit($key)
                    ? $visibility->update(['id' => $visibility->getID(), 'is_visible' => 1])
                    : $visibility->add($key + ['is_visible' => 1]);
            } else {
                $input = ['name' => $name, 'states_id' => 0, 'entities_id' => 0, 'is_recursive' => 1];
                foreach ($CFG_GLPI['state_types'] as $type) {
                    $input['is_visible_' . strtolower($type)] = (int) ($type === self::SOFTWARE);
                }
                $id = (int) $state->add($input);
            }
            if ($id > 0) {
                $colors[$id] = $color;
            }
        }
        if (count($colors) !== count(self::STATES)) {
            trigger_error('Custom Branding : statuts des applications non créés.', E_USER_WARNING);
            return; // nouvel essai à la prochaine mise à jour
        }
        Config::setConfigurationValues(PluginCustombrandingConfig::CONTEXT, [self::STATES_KEY => (string) json_encode($colors)]);

        foreach (self::COLUMNS as $type => $columns) {
            $general    = ['itemtype' => $type, 'users_id' => 0, 'interface' => 'central'];
            $preference = new DisplayPreference();
            $current    = array_map('intval', array_column($preference->find($general), 'num'));
            if (array_diff($current, $columns['native']) === []) {
                $preference->deleteByCriteria($general);
                foreach ($columns['new'] as $column) {
                    (new DisplayPreference())->add($general + ['num' => $column]);
                }
            }
        }
    }
}
