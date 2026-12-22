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
 * L'admin d'une entité crée des profils pour son entité, avec l'écran « Profils » de GLPI (GLPI 12).
 *
 * Un profil GLPI est commun à toutes les entités : une table du plugin note l'entité de ceux
 * qu'un admin client a créés. Pour un compte client :
 *  - il voit User, Admin (en lecture) et les profils de ses entités ; il ne modifie et ne
 *    supprime que ces derniers ;
 *  - un profil n'a jamais plus de droits que lui, ni aucun droit sur les pages qui lui sont
 *    fermées (profils, entités, configuration, règles…) ;
 *  - il ne peut ni copier un profil, ni changer le profil par défaut de GLPI, ni reprendre le
 *    nom d'un profil commun ; un profil encore attribué ne se supprime pas ;
 *  - un profil ne s'attribue que dans son entité et ses sous-entités (PluginCustombrandingUserscope).
 *
 * L'écran de GLPI demande le droit « Profils », que l'admin client n'a pas : il lui est donné le
 * temps de la requête, sur les seules pages de cet écran, puis repris (open(), restore()).
 */
class PluginCustombrandingEntityprofiles
{
    public const TABLE = 'glpi_plugin_custombranding_profileentities';

    /** Option de recherche « Entité » de la liste des profils, pour notre équipe. */
    public const ENTITY_OPTION = 7322;

    /** Droit « Profils » d'origine, gardé en session le temps d'une requête de l'écran. */
    private const SESSION_KEY = 'custombranding_profile_right';

    /** Droits jamais donnés à un profil d'entité : leurs pages sont fermées aux comptes clients. */
    private const CLOSED_RIGHTS = '#^(?:profile|config|entity|transfer|backup|system_logs|queuednotification'
        . '|notification|oauth_client|inventory|slm|link|rule_\w+)$#';

    /** @var array<int, array{entity: int, name: string}>|null profils d'entité : identifiant => entité et nom */
    private static $map = null;

    /** @var int */
    private static $capturing = 0;

    // ---------------------------------------------------------------------------------------
    // Table
    // ---------------------------------------------------------------------------------------

    /**
     * @return void
     */
    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $is_new = !$DB->tableExists(self::TABLE);
        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `profiles_id` int unsigned NOT NULL,
            `entities_id` int unsigned NOT NULL DEFAULT \'0\',
            PRIMARY KEY (`id`),
            UNIQUE KEY `profiles_id` (`profiles_id`),
            KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=' . DBConnection::getDefaultCharset()
            . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC');

        // Colonne « Entité » dans la liste des profils, pour notre équipe.
        $column = ['itemtype' => Profile::class, 'num' => self::ENTITY_OPTION, 'users_id' => 0];
        if ($is_new && countElementsInTable('glpi_displaypreferences', $column) === 0) {
            $last = $DB->request([
                'SELECT' => ['MAX' => 'rank AS last_rank'],
                'FROM'   => 'glpi_displaypreferences',
                'WHERE'  => ['itemtype' => Profile::class, 'users_id' => 0, 'interface' => 'central'],
            ])->current();
            $DB->insert('glpi_displaypreferences', $column + [
                'rank'      => (int) ($last['last_rank'] ?? 0) + 1,
                'interface' => 'central',
            ]);
        }
        self::$map = null;
    }

    /**
     * Les profils eux-mêmes sont gardés : des utilisateurs les portent.
     *
     * @return void
     */
    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        $DB->delete('glpi_displaypreferences', ['itemtype' => Profile::class, 'num' => self::ENTITY_OPTION]);
        self::$map = null;
    }

    /**
     * @return array<int, array{entity: int, name: string}>
     */
    private static function map(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$map === null) {
            self::$map = [];
            foreach (
                $DB->request([
                    'SELECT'     => ['link.profiles_id', 'link.entities_id', 'glpi_profiles.name'],
                    'FROM'       => self::TABLE . ' AS link',
                    'INNER JOIN' => ['glpi_profiles' => ['ON' => ['glpi_profiles' => 'id', 'link' => 'profiles_id']]],
                    'ORDER'      => 'glpi_profiles.name',
                ]) as $row
            ) {
                self::$map[(int) $row['profiles_id']] = ['entity' => (int) $row['entities_id'], 'name' => (string) $row['name']];
            }
        }
        return self::$map;
    }

    // ---------------------------------------------------------------------------------------
    // Qui, quoi
    // ---------------------------------------------------------------------------------------

    /**
     * @return bool admin d'une entité : compte client sur l'interface standard, qui crée des
     *              utilisateurs, et dont le profil n'est pas lui-même un profil d'entité
     */
    public static function canManage(): bool
    {
        return PluginCustombrandingClientpages::isActive()
            && User::canCreate()
            && !self::isEntityProfile((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0));
    }

    /**
     * @param int $profiles_id
     *
     * @return bool profil créé par l'admin d'une entité (n'importe laquelle)
     */
    public static function isEntityProfile(int $profiles_id): bool
    {
        return isset(self::map()[$profiles_id]);
    }

    /**
     * @return array<int, string> profils des entités actives du compte : identifiant => nom
     */
    public static function own(): array
    {
        $entities = PluginCustombrandingClientaccount::activeEntities();
        $own      = [];
        foreach (self::map() as $id => $profile) {
            if (in_array($profile['entity'], $entities, true)) {
                $own[$id] = $profile['name'];
            }
        }
        return $own;
    }

    /**
     * @param int $profiles_id
     * @param int $entities_id
     *
     * @return bool profil d'entité utilisable dans cette entité (la sienne ou une sous-entité)
     */
    public static function isUsableIn(int $profiles_id, int $entities_id): bool
    {
        return isset(self::own()[$profiles_id])
            && in_array($entities_id, array_map('intval', getSonsOf('glpi_entities', self::map()[$profiles_id]['entity'])), true);
    }

    /**
     * Droits que l'admin peut donner : les siens, sans ceux des pages fermées aux clients.
     *
     * @param string $right nom du droit
     *
     * @return int
     */
    private static function grantable(string $right): int
    {
        $own = $_SESSION['glpiactiveprofile'][$right] ?? 0;
        if (!is_numeric($own) || preg_match(self::CLOSED_RIGHTS, $right) === 1) {
            return 0;
        }
        // Contrats : en lecture seule pour tout compte client.
        return $right === 'contract' ? (int) $own & PluginCustombrandingContractscope::CLIENT_RIGHTS : (int) $own;
    }

    // ---------------------------------------------------------------------------------------
    // Écran « Profils »
    // ---------------------------------------------------------------------------------------

    /**
     * Droit « Profils » donné le temps de la requête, si la page est celle de l'écran. Appelée une
     * fois la page trouvée et la session vérifiée par GLPI (PluginCustombrandingClientpages).
     *
     * @param string $path   adresse sans la racine de l'application
     * @param array  $query  paramètres de l'adresse
     * @param array  $body   paramètres du formulaire
     *
     * @return void
     */
    public static function open(string $path, array $query, array $body): void
    {
        $right = self::rightFor($path, $query, $body);
        if ($right === 0 || !self::canManage()) {
            return;
        }

        $_SESSION[self::SESSION_KEY] = [
            'profile' => (int) $_SESSION['glpiactiveprofile']['id'],
            'right'   => $_SESSION['glpiactiveprofile']['profile'] ?? null,
        ];
        $_SESSION['glpiactiveprofile']['profile'] = $right;
        // PHP enregistre la session après ces fonctions : le droit n'y reste jamais.
        register_shutdown_function([self::class, 'restore']);
    }

    /**
     * @param string $path
     * @param array  $query
     * @param array  $body
     *
     * @return int droit « Profils » nécessaire à cette page, 0 hors de l'écran
     */
    private static function rightFor(string $path, array $query, array $body): int
    {
        switch ($path) {
            case '/front/profile.php':
                return READ | CREATE;

            case '/ajax/search.php':
                return ($query['itemtype'] ?? $body['itemtype'] ?? null) === Profile::class ? READ : 0;

            case '/ajax/common.tabs.php':
                if (
                    ($query['_itemtype'] ?? null) !== Profile::class
                    || strpos((string) ($query['_glpi_tab'] ?? ''), 'Profile$') !== 0
                ) {
                    return 0;
                }
                break;

            case '/front/profile.form.php':
                break;

            default:
                return 0;
        }

        $id = (int) ($body['id'] ?? $query['id'] ?? 0);
        if ($id <= 0) {
            return READ | CREATE | UPDATE;
        }
        // User et Admin : en lecture.
        return isset(self::own()[$id]) ? READ | CREATE | UPDATE | PURGE : READ;
    }

    /**
     * Rend le droit « Profils » d'origine : en fin de requête et, par sûreté, au début de la suivante.
     *
     * @return void
     */
    public static function restore(): void
    {
        $saved = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);

        if (!is_array($saved) || (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) !== ($saved['profile'] ?? null)) {
            return;
        }
        if ($saved['right'] === null) {
            unset($_SESSION['glpiactiveprofile']['profile']);
        } else {
            $_SESSION['glpiactiveprofile']['profile'] = $saved['right'];
        }
    }

    /**
     * Hook « change_profile » : GLPI vient de recharger les droits, rien à rendre.
     *
     * @return void
     */
    public static function forget(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * Hook « redefine_menus » : entrée « Profils » et son bouton « Ajouter ».
     *
     * @param mixed $menu
     *
     * @return mixed
     */
    public static function adaptMenu($menu)
    {
        if (is_array($menu) && isset($menu['admin']['content']) && self::canManage()) {
            $entry = $menu['admin']['content']['profile'] ?? [
                'title' => Profile::getTypeName(Session::getPluralNumber()),
                'page'  => Profile::getSearchURL(false),
                'icon'  => Profile::getIcon(),
            ];
            $entry['links']['search'] = Profile::getSearchURL(false);
            $entry['links']['add']    = Profile::getFormURL(false);
            $menu['admin']['content']['profile'] = $entry;
        }

        return $menu;
    }

    // ---------------------------------------------------------------------------------------
    // Droits et enregistrement
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « item_can » sur Profile, pour un compte client.
     *
     * @param mixed $profile
     *
     * @return void
     */
    public static function itemCan($profile): void
    {
        if (!$profile instanceof Profile || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        $id      = (int) ($profile->fields['id'] ?? 0);
        $allowed = $profile->right === READ
            ? PluginCustombrandingProfilechoice::isAllowed($id) || $id === (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0)
            : isset(self::own()[$id]) && self::canManage();
        if (!$allowed) {
            // Valeur différente du droit demandé : GLPI refuse.
            $profile->right = 0;
        }
    }

    /**
     * Hook « pre_item_add » sur Profile.
     *
     * @param mixed $profile
     *
     * @return void
     */
    public static function preAdd($profile): void
    {
        if (!$profile instanceof Profile || !is_array($profile->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        if (!self::canManage()) {
            $profile->input = false;
        } elseif (isset($profile->input['clone'])) {
            // Un profil d'entité part toujours sans aucun droit.
            self::refuse($profile, __('A profile cannot be copied: create a new one.', 'custombranding'));
        } elseif (self::checkName($profile, (string) ($profile->input['name'] ?? ''))) {
            $profile->input = self::limit($profile->input);
        }
    }

    /**
     * Hook « item_add » sur Profile : le profil appartient à l'entité active de l'admin.
     *
     * @param mixed $profile
     *
     * @return void
     */
    public static function onAdd($profile): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($profile instanceof Profile && PluginCustombrandingClientaccount::isClient()) {
            $DB->insert(self::TABLE, [
                'profiles_id' => $profile->getID(),
                'entities_id' => (int) $_SESSION['glpiactive_entity'],
            ]);
            self::$map = null;
        }
    }

    /**
     * Hook « pre_item_update » sur Profile.
     *
     * @param mixed $profile
     *
     * @return void
     */
    public static function preUpdate($profile): void
    {
        if (!$profile instanceof Profile || !is_array($profile->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        if (isset($profile->input['name']) && !self::checkName($profile, (string) $profile->input['name'])) {
            return;
        }
        $profile->input = self::limit($profile->input);
        self::$map      = null;
    }

    /**
     * Hook « pre_item_purge » sur Profile : GLPI retirerait le profil à ses utilisateurs, qui ne
     * pourraient plus se connecter.
     *
     * @param mixed $profile
     *
     * @return void
     */
    public static function prePurge($profile): void
    {
        if (
            $profile instanceof Profile
            && PluginCustombrandingClientaccount::isClient()
            && countElementsInTable('glpi_profiles_users', ['profiles_id' => $profile->getID()]) > 0
        ) {
            self::refuse($profile, __('This profile is still assigned to users. Give them another profile before deleting it.', 'custombranding'));
        }
    }

    /**
     * Hook « item_purge » sur Profile et sur Entity, quel que soit le compte.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function onPurge($item): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($item instanceof Profile || $item instanceof Entity) {
            $DB->delete(self::TABLE, [$item instanceof Profile ? 'profiles_id' : 'entities_id' => $item->getID()]);
            self::$map = null;
        }
    }

    /**
     * Nom donné, et libre : ni celui d'un profil commun (User et Admin sont reconnus à leur nom),
     * ni celui d'un autre profil des entités du compte. Un nom pris dans une autre entité n'est
     * pas signalé : ce serait en révéler l'existence.
     *
     * @param Profile $profile
     * @param string  $name
     *
     * @return bool
     */
    private static function checkName(Profile $profile, string $name): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $normalize = static function (string $value): string {
            return mb_strtolower(trim($value));
        };

        if ($normalize($name) === '') {
            self::refuse($profile, __('Give the profile a name.', 'custombranding'));
            return false;
        }

        $own = self::own();
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Profile::getTable()]) as $row) {
            $id = (int) $row['id'];
            if (
                $id !== (int) ($profile->fields['id'] ?? 0)
                && (isset($own[$id]) || !self::isEntityProfile($id))
                && $normalize((string) $row['name']) === $normalize($name)
            ) {
                self::refuse($profile, __('This profile name is already used. Choose another one.', 'custombranding'));
                return false;
            }
        }
        return true;
    }

    /**
     * Droits ramenés à ceux que l'admin peut donner (cases cochées : « _ticket[1024_0] »).
     *
     * @param array $input
     *
     * @return array
     */
    private static function limit(array $input): array
    {
        // Profil par défaut : réglage commun à toutes les entités.
        unset($input['is_default']);

        foreach (array_keys(ProfileRight::getAllPossibleRights()) as $right) {
            $grantable = self::grantable((string) $right);
            if (isset($input[$right])) {
                $input[$right] = is_numeric($input[$right]) ? (int) $input[$right] & $grantable : 0;
            }
            if (!isset($input['_' . $right])) {
                continue;
            }
            $rights = 0;
            foreach (is_array($input['_' . $right]) ? $input['_' . $right] : [1 => $input['_' . $right]] as $value => $checked) {
                if ($checked) {
                    $rights |= (int) $value;
                }
            }
            $rights &= $grantable;

            $input['_' . $right] = [];
            for ($bit = 1; $bit <= $rights; $bit <<= 1) {
                if (($rights & $bit) !== 0) {
                    $input['_' . $right][$bit] = 1;
                }
            }
        }
        return $input;
    }

    /**
     * @param CommonDBTM $item
     * @param string     $message
     *
     * @return void
     */
    private static function refuse(CommonDBTM $item, string $message): void
    {
        $item->input = false;
        Session::addMessageAfterRedirect(PluginCustombrandingToolbox::e($message), false, ERROR);
    }

    // ---------------------------------------------------------------------------------------
    // Listes
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « add_default_where » : liste des profils d'un compte client.
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;

        if ($itemtype === Profile::class && PluginCustombrandingClientaccount::isClient()) {
            $criteria[] = ['glpi_profiles.id' => array_keys(PluginCustombrandingProfilechoice::allowed()) ?: [0]];
        }
        return [$itemtype, $criteria];
    }

    /**
     * Option « Entité » de la liste des profils, pour notre équipe.
     *
     * @param mixed $itemtype
     *
     * @return array
     */
    public static function addedOptions($itemtype): array
    {
        if ($itemtype !== Profile::class || PluginCustombrandingClientaccount::isClient()) {
            return [];
        }
        return [
            [
                'id'            => self::ENTITY_OPTION,
                'table'         => 'glpi_entities',
                'field'         => 'completename',
                'name'          => Entity::getTypeName(1),
                'datatype'      => 'dropdown',
                'massiveaction' => false,
                'joinparams'    => [
                    'beforejoin' => [
                        'table'      => self::TABLE,
                        'joinparams' => ['jointype' => 'child'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Hook « post_init » : les profils des autres entités n'arrivent jamais jusqu'au navigateur
     * d'un compte client, ni dans les listes déroulantes, ni dans l'action de masse « Associer à
     * un profil » (sa liste, écrite dans la page, est réduite aux profils attribuables).
     *
     * @return void
     */
    public static function postInit(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (
            preg_match('#/ajax/(getDropdownValue|dropdownMassiveAction)\.php$#', $path, $match) !== 1
            || !PluginCustombrandingClientaccount::isClient()
        ) {
            return;
        }

        if ($match[1] === 'dropdownMassiveAction') {
            ob_start([self::class, 'filterProfileSelects']);
        } elseif (($_POST['itemtype'] ?? null) === Profile::class) {
            $hidden        = array_values(array_diff(array_keys(self::map()), array_keys(self::own())));
            $_POST['used'] = array_merge(is_array($_POST['used'] ?? null) ? $_POST['used'] : [], $hidden);
        }
    }

    /**
     * @param string $html
     *
     * @return string listes de profils réduites aux profils attribuables
     */
    public static function filterProfileSelects(string $html): string
    {
        return preg_replace_callback('#<select\b[^>]*profiles_id[^>]*>.*?</select>#s', static function (array $select): string {
            return preg_replace_callback('#<option\b[^>]*\bvalue=(["\'])(\d+)\1[^>]*>[^<]*</option>#', static function (array $option): string {
                return (int) $option[2] === 0 || PluginCustombrandingProfilechoice::isAllowed((int) $option[2]) ? $option[0] : '';
            }, $select[0]) ?? $select[0];
        }, $html) ?? $html;
    }

    // ---------------------------------------------------------------------------------------
    // Fiche
    // ---------------------------------------------------------------------------------------

    /**
     * Onglets retirés à un compte client : utilisateurs du profil et historique (toutes entités
     * confondues), onglets des autres plugins, « Configuration » (interface standard) et
     * « Accueil » du portail (interface simplifiée), dont les pages lui sont fermées.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …, 'tabnum' => …]]
     *
     * @return bool
     */
    private static function isClosedTab($params): bool
    {
        if (!self::isClientForm($params)) {
            return false;
        }
        return ($params['options']['itemtype'] ?? null) !== Profile::class
            || (string) ($params['options']['tabnum'] ?? '') === self::closedTabNumber($params['item']);
    }

    /**
     * @param Profile $profile
     *
     * @return string numéro de l'onglet de GLPI retiré, selon l'interface du profil
     */
    private static function closedTabNumber(Profile $profile): string
    {
        return ($profile->fields['interface'] ?? '') === 'helpdesk' ? '4' : '8';
    }

    /**
     * @param mixed $params
     *
     * @return bool fiche d'un profil, ouverte par un compte client
     */
    private static function isClientForm($params): bool
    {
        return is_array($params) && ($params['item'] ?? null) instanceof Profile && PluginCustombrandingClientaccount::isClient();
    }

    /**
     * Hook « pre_show_tab ».
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::isClosedTab($params)) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab » : contenu d'un onglet retiré jeté ; sinon, script de l'onglet.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        if (self::$capturing > 0 && self::isClosedTab($params)) {
            self::$capturing--;
            ob_end_clean();
            return;
        }
        self::postShowForm($params);
    }

    /**
     * Hook « post_show_item » (onglet principal) : un profil de l'admin est affiché sans les cases
     * des droits qu'il n'a pas. Affichage seulement : limit() contrôle l'enregistrement.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function postShowForm($params): void
    {
        if (!self::isClientForm($params) || !isset(self::own()[$params['item']->getID()])) {
            return;
        }

        $grantable = [];
        foreach (array_keys(ProfileRight::getAllPossibleRights()) as $right) {
            $grantable[$right] = self::grantable((string) $right);
        }
        $json = json_encode($grantable, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo "<script>window.customBrandingProfileRights && window.customBrandingProfileRights({$json});</script>";
    }
}
