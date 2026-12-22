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
 * L'admin d'une entité crée des fonctions pour son entité, et ne voit que celles-là (GLPI 12).
 *
 * La liste « Fonction » d'un utilisateur (UserTitle) est commune à toutes les entités : une table
 * du plugin note l'entité de celles qu'un compte client a créées. Pour un compte client :
 *  - une fonction créée (bouton « + » de la fiche utilisateur) appartient à son entité active ;
 *  - listes, recherches et API ne proposent que les fonctions de ses entités actives ;
 *  - un utilisateur ou un contact ne reçoit pas une autre fonction ; celle qu'il porte déjà
 *    reste affichée, et gardée tant qu'elle n'est pas changée.
 *
 * Créer une fonction demande le droit « Intitulés » du profil (Admin l'a). Notre équipe voit
 * toutes les fonctions, avec leur entité.
 */
class PluginCustombrandingEntitytitles
{
    public const TABLE = 'glpi_plugin_custombranding_titleentities';

    /** Option de recherche « Entité » de la liste des fonctions, pour notre équipe. */
    public const ENTITY_OPTION = 7323;

    /** @var array<int, int>|null identifiant de la fonction => entité */
    private static $map = null;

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
            `usertitles_id` int unsigned NOT NULL,
            `entities_id` int unsigned NOT NULL DEFAULT \'0\',
            PRIMARY KEY (`id`),
            UNIQUE KEY `usertitles_id` (`usertitles_id`),
            KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=' . DBConnection::getDefaultCharset()
            . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC');

        if ($is_new) {
            self::attachExisting();
            self::addColumn();
        }
        self::$map = null;
    }

    /**
     * Fonctions déjà en place : celles qui ne servent que dans une seule entité lui reviennent,
     * pour que son admin les retrouve. Les autres restent communes, visibles de notre équipe.
     *
     * @return void
     */
    private static function attachExisting(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('INSERT INTO `' . self::TABLE . '` (`usertitles_id`, `entities_id`)
            SELECT `glpi_usertitles`.`id`, MIN(`glpi_profiles_users`.`entities_id`)
            FROM `glpi_usertitles`
            INNER JOIN `glpi_users` ON `glpi_users`.`usertitles_id` = `glpi_usertitles`.`id`
            INNER JOIN `glpi_profiles_users` ON `glpi_profiles_users`.`users_id` = `glpi_users`.`id`
            GROUP BY `glpi_usertitles`.`id`
            HAVING COUNT(DISTINCT `glpi_profiles_users`.`entities_id`) = 1
                AND MIN(`glpi_profiles_users`.`entities_id`) > 0');
    }

    /**
     * Colonne « Entité » dans la liste des fonctions, pour notre équipe.
     *
     * @return void
     */
    private static function addColumn(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $column = ['itemtype' => UserTitle::class, 'num' => self::ENTITY_OPTION, 'users_id' => 0];
        if (countElementsInTable('glpi_displaypreferences', $column) > 0) {
            return;
        }
        $last = $DB->request([
            'SELECT' => ['MAX' => 'rank AS last_rank'],
            'FROM'   => 'glpi_displaypreferences',
            'WHERE'  => ['itemtype' => UserTitle::class, 'users_id' => 0, 'interface' => 'central'],
        ])->current();
        $DB->insert('glpi_displaypreferences', $column + [
            'rank'      => (int) ($last['last_rank'] ?? 0) + 1,
            'interface' => 'central',
        ]);
    }

    /**
     * Les fonctions elles-mêmes sont gardées : des utilisateurs les portent.
     *
     * @return void
     */
    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        $DB->delete('glpi_displaypreferences', ['itemtype' => UserTitle::class, 'num' => self::ENTITY_OPTION]);
        self::$map = null;
    }

    /**
     * @return array<int, int> identifiant de la fonction => entité
     */
    private static function map(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$map === null) {
            self::$map = [];
            foreach ($DB->request(['SELECT' => ['usertitles_id', 'entities_id'], 'FROM' => self::TABLE]) as $row) {
                self::$map[(int) $row['usertitles_id']] = (int) $row['entities_id'];
            }
        }
        return self::$map;
    }

    /**
     * @return int[] fonctions des entités actives du compte
     */
    public static function own(): array
    {
        return array_keys(array_intersect(self::map(), PluginCustombrandingClientaccount::activeEntities()));
    }

    // ---------------------------------------------------------------------------------------
    // Fonctions : droits et enregistrement
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « item_can » sur UserTitle : un compte client n'a de droits que sur ses fonctions.
     *
     * @param mixed $title
     *
     * @return void
     */
    public static function itemCan($title): void
    {
        if (
            $title instanceof UserTitle
            && PluginCustombrandingClientaccount::isClient()
            && !in_array((int) ($title->fields['id'] ?? 0), self::own(), true)
        ) {
            // Valeur différente du droit demandé : GLPI refuse.
            $title->right = 0;
        }
    }

    /**
     * Hooks « pre_item_add » et « pre_item_update » sur UserTitle : nom donné, et pas déjà pris
     * dans les entités du compte. Un nom pris ailleurs n'est pas signalé : ce serait en révéler
     * l'existence.
     *
     * @param mixed $title
     *
     * @return void
     */
    public static function checkName($title): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$title instanceof UserTitle || !is_array($title->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }
        if (!$title->isNewItem() && !isset($title->input['name'])) {
            return;
        }

        $name = mb_strtolower(trim((string) ($title->input['name'] ?? '')));
        if ($name === '') {
            self::refuse($title, __('Give the title a name.', 'custombranding'));
            return;
        }

        $others = array_diff(self::own(), [(int) ($title->fields['id'] ?? 0)]);
        if ($others === []) {
            return;
        }
        foreach ($DB->request(['SELECT' => 'name', 'FROM' => UserTitle::getTable(), 'WHERE' => ['id' => array_values($others)]]) as $row) {
            if (mb_strtolower(trim((string) $row['name'])) === $name) {
                self::refuse($title, __('This title already exists: choose it in the list.', 'custombranding'));
                return;
            }
        }
    }

    /**
     * Hook « item_add » sur UserTitle : la fonction appartient à l'entité active du compte client.
     *
     * @param mixed $title
     *
     * @return void
     */
    public static function onAdd($title): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($title instanceof UserTitle && PluginCustombrandingClientaccount::isClient()) {
            $DB->insert(self::TABLE, [
                'usertitles_id' => $title->getID(),
                'entities_id'   => (int) $_SESSION['glpiactive_entity'],
            ]);
            self::$map = null;
        }
    }

    /**
     * Hook « item_purge » sur UserTitle et sur Entity, quel que soit le compte.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function onPurge($item): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($item instanceof UserTitle || $item instanceof Entity) {
            $DB->delete(self::TABLE, [$item instanceof UserTitle ? 'usertitles_id' : 'entities_id' => $item->getID()]);
            self::$map = null;
        }
    }

    /**
     * Hooks « pre_item_add » et « pre_item_update » sur User et Contact : la fonction choisie est
     * une de celles du compte. Une fonction déjà enregistrée et non modifiée est gardée.
     *
     * @param mixed $person
     *
     * @return void
     */
    public static function checkAssigned($person): void
    {
        if (
            !$person instanceof CommonDBTM
            || !is_array($person->input)
            || !isset($person->input['usertitles_id'])
            || !PluginCustombrandingClientaccount::isClient()
        ) {
            return;
        }

        $titles_id = (int) $person->input['usertitles_id'];
        if (
            $titles_id <= 0
            || $titles_id === (int) ($person->fields['usertitles_id'] ?? 0)
            || in_array($titles_id, self::own(), true)
        ) {
            return;
        }

        unset($person->input['usertitles_id']);
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e(__('The title was not saved: choose one from your organization.', 'custombranding')),
            false,
            ERROR
        );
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
     * Hook « add_default_where » : recherche des fonctions par un compte client (API comprise).
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;

        if ($itemtype === UserTitle::class && PluginCustombrandingClientaccount::isClient()) {
            $criteria[] = ['glpi_usertitles.id' => self::own() ?: [0]];
        }
        return [$itemtype, $criteria];
    }

    /**
     * Hook « redefine_api_schemas » (API v2) : même règle que pour les listes.
     *
     * @param array $data ['controller' => …, 'schemas' => …]
     *
     * @return array
     */
    public static function redefineApiSchemas(array $data): array
    {
        if (isset($data['schemas']['UserTitle'])) {
            $data['schemas']['UserTitle']['x-rights-conditions'] = [
                'read' => static function () {
                    return PluginCustombrandingClientaccount::isClient() ? ['WHERE' => ['_.id' => self::own() ?: [0]]] : true;
                },
            ];
        }
        return $data;
    }

    /**
     * Option « Entité » de la liste des fonctions, pour notre équipe.
     *
     * @param mixed $itemtype
     *
     * @return array
     */
    public static function addedOptions($itemtype): array
    {
        if ($itemtype !== UserTitle::class || PluginCustombrandingClientaccount::isClient()) {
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
     * Hook « post_init » : liste déroulante des fonctions.
     *  - compte client : les fonctions qui ne sont pas les siennes sont ajoutées à celles que GLPI
     *    doit exclure (recherche et pagination comprises), et leur commentaire n'est pas donné ;
     *  - notre équipe : l'entité suit le nom, deux clients pouvant avoir la même fonction.
     *
     * @return void
     */
    public static function postInit(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (
            preg_match('#/ajax/(getDropdownValue|comments)\.php$#', $path, $match) !== 1
            || ($_POST['itemtype'] ?? null) !== UserTitle::class
            || Session::getLoginUserID() === false
        ) {
            return;
        }

        $is_client = PluginCustombrandingClientaccount::isClient();
        if ($match[1] === 'comments') {
            if ($is_client && !in_array((int) ($_POST['value'] ?? 0), self::own(), true)) {
                $_POST['value'] = 0;
            }
        } elseif ($is_client) {
            $_POST['used'] = array_merge(is_array($_POST['used'] ?? null) ? $_POST['used'] : [], self::hidden());
        } elseif (self::map() !== []) {
            ob_start([self::class, 'addEntityNames']);
        }
    }

    /**
     * @return int[] fonctions qui ne sont pas celles du compte client
     */
    private static function hidden(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $own   = self::own();
        $where = $own === [] ? [] : ['NOT' => ['id' => $own]];
        $ids   = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => UserTitle::getTable(), 'WHERE' => $where]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * @param string $json réponse de ajax/getDropdownValue.php
     *
     * @return string la même, avec l'entité après le nom des fonctions d'un client
     */
    public static function addEntityNames(string $json): string
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['results'] ?? null)) {
            return $json;
        }

        $map = self::map();
        foreach ($data['results'] as &$result) {
            $entities_id = $map[(int) ($result['id'] ?? 0)] ?? null;
            if ($entities_id === null) {
                continue;
            }
            $entity = Entity::getById($entities_id);
            $suffix = $entity instanceof Entity ? ' (' . $entity->fields['name'] . ')' : '';
            foreach (['text', 'selection_text'] as $key) {
                if (isset($result[$key])) {
                    $result[$key] .= $suffix;
                }
            }
        }
        unset($result);

        $encoded = json_encode($data);
        return $encoded === false ? $json : $encoded;
    }
}
