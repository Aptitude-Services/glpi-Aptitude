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
 * Types de matériel que l'admin d'un client voit (GLPI 12) : onglet « Types » de la fiche d'une
 * entité, réservé à notre équipe.
 *
 * Une entité a son propre réglage ou suit celui de l'entité parente la plus proche qui en a un.
 * L'entité racine porte ainsi le réglage de tous les clients qui n'ont pas le leur. Sans aucun
 * réglage enregistré, les ordinateurs sont masqués (DEFAULT_HIDDEN).
 *
 * Pour un compte client de l'interface standard, selon son entité active, un type masqué :
 *  - disparaît du menu « Parc » (PluginCustombrandingClientpages::getHiddenMenu()), et ses pages
 *    sont refusées (PluginCustombrandingClientpages::isClosed()) ;
 *  - n'a plus de droit dans la session : la recherche, « Global » et les tableaux de bord du
 *    plugin advanceddashboard ne le montrent plus. Le profil enregistré ne change pas.
 *
 * GLPI compare les droits de la session à ceux d'un profil pour savoir si on peut l'attribuer : sur
 * les requêtes qui portent sur des utilisateurs ou des profils, la session garde les droits du
 * profil. Sinon, l'admin d'un client ne pourrait plus créer un autre admin.
 *
 * Rien n'est supprimé, et notre équipe voit toujours tout. Le formulaire de ticket n'est pas
 * concerné : il ne dépend pas de ces droits.
 *
 *  - stockage : clé « client_types » de la configuration, JSON {"<id de l'entité>": ["Computer", …]}
 *    (types masqués : un type ajouté plus tard à GLPI est visible).
 *
 * Ajouter ou supprimer un type, en bas de l'onglet : PluginCustombrandingAssettypes.
 */
class PluginCustombrandingClienttypes extends CommonGLPI
{
    public const CONFIG_KEY = 'client_types';

    /** Types masqués tant qu'aucun réglage n'a été enregistré. */
    private const DEFAULT_HIDDEN = ['Computer'];

    /** Droits communs à plusieurs objets : gardés, sinon les autres disparaîtraient aussi. */
    private const SHARED_RIGHTS = ['datacenter', 'device'];

    /** Droits d'origine du profil, gardés en session tant qu'ils sont retirés. */
    private const SESSION_RIGHTS = 'custombranding_type_rights';

    /** Types masqués quand GLPI a construit le menu de la session. */
    private const SESSION_MENU = 'custombranding_type_menu';

    /**
     * @param int $nb
     *
     * @return string
     */
    public static function getTypeName($nb = 0)
    {
        return __('Types', 'custombranding');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-devices';
    }

    // ---------------------------------------------------------------------------------------
    // Réglages
    // ---------------------------------------------------------------------------------------

    /**
     * @return array<int, string[]> entité => types masqués
     */
    private static function getAll(): array
    {
        $stored = json_decode(PluginCustombrandingConfig::get(self::CONFIG_KEY), true);
        $all    = [];
        foreach (is_array($stored) ? $stored : [] as $entities_id => $types) {
            if (is_array($types)) {
                $all[(int) $entities_id] = array_values(array_filter($types, 'is_string'));
            }
        }
        return $all;
    }

    /**
     * @param array<int, string[]> $all
     *
     * @return void
     */
    private static function save(array $all): void
    {
        PluginCustombrandingConfig::setValues([self::CONFIG_KEY => (string) json_encode((object) $all)]);
    }

    /**
     * Entité dont le réglage s'applique : elle-même, ou l'entité parente la plus proche.
     *
     * @param int $entities_id
     *
     * @return int|null null si aucune n'a de réglage
     */
    private static function getSource(int $entities_id): ?int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $all = self::getAll();
        if (!isset($all[$entities_id]) && array_diff(array_keys($all), [0]) === []) {
            return isset($all[0]) ? 0 : null; // cas courant : pas de requête
        }

        while (!isset($all[$entities_id])) {
            $row = $entities_id > 0
                ? $DB->request(['SELECT' => 'entities_id', 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $entities_id]])->current()
                : null;
            if ($row === null) {
                return null;
            }
            $entities_id = (int) $row['entities_id'];
        }
        return $entities_id;
    }

    /**
     * @param int $entities_id
     *
     * @return string[] types masqués à l'admin de cette entité
     */
    public static function getHidden(int $entities_id): array
    {
        $source = self::getSource($entities_id);
        return $source === null ? self::DEFAULT_HIDDEN : self::getAll()[$source];
    }

    /**
     * @return string[] types masqués au compte connecté ; aucun pour notre équipe
     */
    public static function forSession(): array
    {
        return PluginCustombrandingClientpages::isActive() && isset($_SESSION['glpiactive_entity'])
            ? self::getHidden((int) $_SESSION['glpiactive_entity'])
            : [];
    }

    /**
     * @param string $name classe d'un objet, ou page sans « .form.php » ni « .php »
     *
     * @return bool
     */
    public static function isHidden(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', self::forSession()), true);
    }

    /**
     * Une entité supprimée définitivement emporte son réglage.
     *
     * @param int $entities_id
     *
     * @return void
     */
    public static function forget(int $entities_id): void
    {
        $all = self::getAll();
        if (isset($all[$entities_id])) {
            unset($all[$entities_id]);
            self::save($all);
        }
    }

    /**
     * Type ajouté depuis la fiche d'un client : visible de cette entité et de ses sous-entités,
     * masqué aux autres. L'entité a dès lors son propre réglage. Depuis l'entité racine, le type est
     * visible de tous.
     *
     * @param string $type
     * @param int    $entities_id
     *
     * @return void
     */
    public static function showOnlyFor(string $type, int $entities_id): void
    {
        if ($entities_id <= 0) {
            return;
        }
        $all    = self::getAll();
        $all   += [0 => self::DEFAULT_HIDDEN, $entities_id => self::getHidden($entities_id)];
        $family = array_map('intval', array_values(getSonsOf('glpi_entities', $entities_id)));
        foreach ($all as $id => $types) {
            if (!in_array($id, $family, true)) {
                $all[$id] = array_values(array_unique(array_merge($types, [$type])));
            }
        }
        self::save($all);
    }

    /**
     * Un type supprimé quitte tous les réglages.
     *
     * @param string $type
     *
     * @return void
     */
    public static function forgetType(string $type): void
    {
        $all = self::getAll();
        foreach ($all as $id => $types) {
            $all[$id] = array_values(array_diff($types, [$type]));
        }
        if ($all !== self::getAll()) {
            self::save($all);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Droits de la session
    // ---------------------------------------------------------------------------------------

    /**
     * À chaque page, et au changement de profil ou d'entité : droits du profil rétablis, puis ceux
     * des types masqués retirés.
     *
     * @return void
     */
    public static function applyToSession(): void
    {
        $saved = $_SESSION[self::SESSION_RIGHTS] ?? null;
        unset($_SESSION[self::SESSION_RIGHTS]);
        if (!is_array($_SESSION['glpiactiveprofile'] ?? null)) {
            return;
        }

        $profile = &$_SESSION['glpiactiveprofile'];
        // La date change quand GLPI recharge les droits d'un profil modifié.
        $stamp = ($profile['id'] ?? 0) . '|' . ($profile['last_rights_update'] ?? '');
        if (is_array($saved) && $saved['stamp'] === $stamp) {
            foreach ($saved['rights'] as $right => $value) {
                if (($profile[$right] ?? null) === 0) {
                    $profile[$right] = $value;
                }
            }
        }

        $hidden = self::forSession();

        // GLPI garde le menu en session, sans les entrées dont le droit manquait : à refaire.
        $menu = implode(',', $hidden);
        if (($_SESSION[self::SESSION_MENU] ?? '') !== $menu) {
            $_SESSION[self::SESSION_MENU] = $menu;
            unset($_SESSION['glpimenu']);
        }

        if ($hidden === [] || self::needsProfileRights()) {
            return;
        }

        $rights = [];
        foreach ($hidden as $type) {
            $right = is_subclass_of($type, CommonDBTM::class) ? (string) $type::$rightname : '';
            if ($right !== '' && !in_array($right, self::SHARED_RIGHTS, true) && !empty($profile[$right])) {
                $rights[$right]  = $profile[$right];
                $profile[$right] = 0;
            }
        }
        if ($rights !== []) {
            $_SESSION[self::SESSION_RIGHTS] = ['stamp' => $stamp, 'rights' => $rights];
        }
    }

    /**
     * Requête sur des utilisateurs ou des profils, où GLPI compare les droits de la session à ceux
     * d'un profil. Les onglets « Éléments utilisés » et « Éléments gérés » d'un utilisateur, qui
     * listent du matériel, n'en font pas partie.
     *
     * @return bool
     */
    private static function needsProfileRights(): bool
    {
        if (($_REQUEST['_itemtype'] ?? null) === 'User' && in_array($_REQUEST['_glpi_tab'] ?? null, ['User$1', 'User$2'], true)) {
            return false;
        }

        $names = [(string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)];
        foreach (['itemtype', '_itemtype', 'item_type'] as $key) {
            $names[] = is_string($_REQUEST[$key] ?? null) ? $_REQUEST[$key] : '';
        }
        // Actions groupées : [type => [identifiant => …]].
        foreach (['item', 'items', 'initial_items'] as $key) {
            $names = array_merge($names, is_array($_REQUEST[$key] ?? null) ? array_keys($_REQUEST[$key]) : []);
        }
        return preg_match('#user|profile#i', implode(' ', $names)) === 1;
    }

    /**
     * Hook « post_init » : GLPI recharge les droits d'un profil modifié après l'initialisation des
     * plugins ; le réglage est appliqué de nouveau juste avant la page.
     *
     * @return void
     */
    public static function postInit(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        if (PHP_SAPI !== 'cli' && is_object($kernel) && self::forSession() !== []) {
            $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.controller', [self::class, 'applyToSession'], -10);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Onglet de la fiche entité
    // ---------------------------------------------------------------------------------------

    /**
     * @param int $entities_id
     *
     * @return bool notre équipe, avec le droit de modifier cette entité
     */
    private static function canEdit(int $entities_id): bool
    {
        return !PluginCustombrandingClientaccount::isClient()
            && PluginCustombrandingEntitylogo::canEditEntity($entities_id);
    }

    /**
     * @param CommonGLPI $item
     * @param int        $withtemplate
     *
     * @return string
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            !($item instanceof Entity)
            || $item->isNewItem()
            || !Session::haveRight('entity', READ)
            || PluginCustombrandingClientaccount::isClient()
        ) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(), 0, Entity::class, self::getIcon());
    }

    /**
     * @param CommonGLPI $item
     * @param int        $tabnum
     * @param int        $withtemplate
     *
     * @return bool
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Entity) || PluginCustombrandingClientaccount::isClient()) {
            return false;
        }
        self::showForEntity($item);
        return true;
    }

    /**
     * Même disposition que l'onglet « Logo » : libellé à gauche, réglage à droite.
     *
     * @param Entity $entity
     *
     * @return void
     */
    private static function showForEntity(Entity $entity): void
    {
        $e = static function ($value): string {
            return PluginCustombrandingToolbox::e($value);
        };

        $entities_id = (int) $entity->getID();
        $is_root     = $entities_id === 0;
        $canedit     = self::canEdit($entities_id);
        $inherits    = !$is_root && !isset(self::getAll()[$entities_id]);
        $hidden      = self::getHidden($entities_id);
        $scope       = array_map('intval', array_values(getSonsOf('glpi_entities', $entities_id)));

        echo '<div class="custombranding-clienttypes p-3">';
        if ($canedit) {
            echo '<form method="post" action="' . $e(PluginCustombrandingToolbox::getFrontUrl('clienttypes.form.php')) . '">';
            echo '<input type="hidden" name="entities_id" value="' . $entities_id . '">';
        }

        if (!$is_root) {
            $parent = new Entity();
            $name   = $parent->getFromDB((int) $entity->fields['entities_id']) ? (string) $parent->fields['name'] : '';
            echo '<div class="row g-3 align-items-center py-3 border-bottom">';
            echo '<div class="col-12 col-lg-3"><label class="form-label fw-bold mb-0" for="custombranding_types_inherit">'
                . $e(__('Same setting as the parent entity', 'custombranding')) . '</label></div>';
            echo '<div class="col-12 col-lg-9"><label class="form-check form-switch mb-0">'
                . '<input type="checkbox" class="form-check-input" id="custombranding_types_inherit" name="inherit" value="1"'
                . ($inherits ? ' checked' : '') . ($canedit ? '' : ' disabled') . '>'
                . '<span class="form-check-label">' . $e($name) . '</span></label></div>';
            echo '</div>';
        }

        echo '<div class="row g-3 py-3 border-bottom">';
        echo '<div class="col-12 col-lg-3">';
        echo '<div class="form-label fw-bold mb-1" id="custombranding_types_label">' . $e(__('Types visible to the client', 'custombranding')) . '</div>';
        echo '<div class="small text-muted">' . $e(
            $is_root
                ? __('"Assets" menu of the administrators of the clients that do not have their own setting.', 'custombranding')
                : __('"Assets" menu of the administrators of this client.', 'custombranding')
        ) . '</div>';
        echo '</div>';
        echo '<div class="col-12 col-lg-9"><div class="row g-1" role="group" aria-labelledby="custombranding_types_label">';
        foreach (PluginCustombrandingMenu::getAssetTypes() as $type) {
            $count = self::countItems($type, $scope);
            echo '<div class="col-12 col-sm-6 col-xl-4"><label class="form-check mb-1">'
                . '<input type="checkbox" class="form-check-input custombranding-type" name="types[]" value="' . $e($type) . '"'
                . (in_array($type, $hidden, true) ? '' : ' checked') . ($canedit && !$inherits ? '' : ' disabled') . '>'
                . '<span class="form-check-label"><i class="' . $e($type::getIcon()) . ' me-1" aria-hidden="true"></i>'
                . $e(PluginCustombrandingAssetmenu::getTypeLabel($type))
                . ($count > 0 ? ' <span class="badge bg-secondary-lt ms-1">' . $count . '</span>' : '')
                . '</span></label></div>';
        }
        echo '</div></div>';
        echo '</div>';

        if ($canedit) {
            echo '<div class="pt-3"><button type="submit" name="update" value="1" class="btn btn-primary">'
                . '<i class="ti ti-device-floppy me-1"></i>' . $e(_sx('button', 'Save')) . '</button></div>';
            Html::closeForm();
            echo Html::scriptBlock(<<<'JS'
                (function () {
                    var inherit = document.getElementById('custombranding_types_inherit');
                    if (inherit) {
                        inherit.addEventListener('change', function () {
                            inherit.form.querySelectorAll('.custombranding-type').forEach(function (box) {
                                box.disabled = inherit.checked;
                            });
                        });
                    }
                })();
                JS);
            if (PluginCustombrandingAssettypes::canManage()) {
                PluginCustombrandingAssettypes::showSection($entities_id);
            }
        }
        echo '</div>';
    }

    /**
     * @param string $type
     * @param int[]  $entities
     *
     * @return int matériels de ce type dans ces entités
     */
    private static function countItems(string $type, array $entities): int
    {
        $item  = new $type();
        $where = $type::getSystemSQLCriteria();
        if ($item->isEntityAssign()) {
            $where['entities_id'] = $entities;
        }
        if ($item->maybeDeleted()) {
            $where['is_deleted'] = 0;
        }
        if ($item->maybeTemplate()) {
            $where['is_template'] = 0;
        }
        return countElementsInTable($type::getTable(), $where);
    }

    /**
     * Enregistrement de l'onglet, ajout ou suppression d'un type (front/clienttypes.form.php).
     *
     * @param array $post
     *
     * @return int entité concernée (-1 si la demande est refusée)
     */
    public static function handlePost(array $post): int
    {
        $entities_id = ctype_digit((string) ($post['entities_id'] ?? '')) ? (int) $post['entities_id'] : -1;
        $entity      = new Entity();
        if (!self::canEdit($entities_id) || !$entity->getFromDB($entities_id)) {
            Session::addMessageAfterRedirect(__("You don't have permission to perform this action."), false, ERROR);
            return -1;
        }

        if (isset($post['add_type']) || isset($post['delete_type'])) {
            if (!PluginCustombrandingAssettypes::canManage()) {
                Session::addMessageAfterRedirect(__("You don't have permission to perform this action."), false, ERROR);
                return -1;
            }
            isset($post['add_type'])
                ? PluginCustombrandingAssettypes::create($post, $entities_id)
                : PluginCustombrandingAssettypes::delete((int) $post['delete_type']);
            return $entities_id;
        }

        $all = self::getAll();
        if ($entities_id > 0 && !empty($post['inherit'])) {
            unset($all[$entities_id]);
        } else {
            $offered = PluginCustombrandingMenu::getAssetTypes();
            $visible = is_array($post['types'] ?? null) ? $post['types'] : [];
            // Un type masqué que le formulaire ne propose pas (menu masqué pour tous, plugin
            // désactivé) reste masqué.
            $all[$entities_id] = array_values(array_unique(array_merge(
                array_diff(self::getHidden($entities_id), $offered),
                array_diff($offered, $visible)
            )));
        }
        self::save($all);

        Session::addMessageAfterRedirect(__('Types saved.', 'custombranding'), false, INFO);
        return $entities_id;
    }
}
