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
 * Un compte client ne voit que les utilisateurs de ses entités (GLPI 12) : ceux qui ont
 * une habilitation dans une de ses entités actives. Lui-même reste toujours visible.
 *
 * Les utilisateurs habilités récursivement sur une entité parente (l'équipe Aptitude,
 * habilitée sur la racine avec les sous-entités) sont retirés, pour les comptes clients :
 *  - liste des utilisateurs et recherches (hook « add_default_where ») ;
 *  - fiche utilisateur et carte d'information (hook « item_can », droit lecture) ;
 *  - intervenants d'un ticket, d'un problème, d'un changement (hook « filter_actors ») ;
 *  - autres listes déroulantes d'utilisateurs, recherche comprise (hook « post_init ») :
 *    supérieur d'un utilisateur, utilisateur d'un matériel…
 *
 * Le supérieur choisi est aussi contrôlé à l'enregistrement (checkSupervisor).
 */
class PluginCustombrandingUservisibility
{
    /**
     * Hook « add_default_where » : critère ajouté à la recherche des utilisateurs.
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;

        if ($itemtype === 'User' && PluginCustombrandingClientaccount::isClient()) {
            $entities = PluginCustombrandingClientaccount::activeEntities();
            $me       = (int) Session::getLoginUserID();
            // La recherche des utilisateurs joint toujours glpi_profiles_users.
            $criteria[] = $entities === []
                ? ['glpi_users.id' => $me]
                : ['OR' => [
                    'glpi_profiles_users.entities_id' => $entities,
                    'glpi_users.id'                   => $me,
                ],
                ];
        }

        return [$itemtype, $criteria];
    }

    /**
     * Hook « post_init » : liste déroulante d'utilisateurs demandée par un compte client.
     *
     * GLPI y propose les utilisateurs habilités sur l'entité, et ceux habilités récursivement sur
     * une entité parente. Ces derniers sont ajoutés à la liste des utilisateurs exclus, que GLPI
     * applique à la recherche et à la pagination.
     *
     * @return void
     */
    public static function postInit(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/ajax/getDropdownUsers\.php$#', $path) !== 1 || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        $used                   = is_array($_POST['used'] ?? null) ? $_POST['used'] : [];
        $_POST['used']          = array_merge($used, self::hiddenUsers());
        $_POST['with_no_right'] = 0;
        if ((int) ($_POST['_one_id'] ?? 0) > 0 && !self::canSee((int) $_POST['_one_id'])) {
            unset($_POST['_one_id']);
        }
    }

    /**
     * @return int[] utilisateurs habilités sur une entité parente, et sur aucune entité active
     */
    private static function hiddenUsers(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $parents = [];
        foreach (PluginCustombrandingClientaccount::activeEntities() as $entities_id) {
            $parents += getAncestorsOf('glpi_entities', $entities_id);
        }
        $parents = array_diff(array_map('intval', array_values($parents)), PluginCustombrandingClientaccount::activeEntities());
        if ($parents === []) {
            return [];
        }

        $ids = [];
        foreach (
            $DB->request([
                'SELECT'   => ['users_id'],
                'DISTINCT' => true,
                'FROM'     => 'glpi_profiles_users',
                'WHERE'    => ['entities_id' => array_values($parents), 'is_recursive' => 1],
            ]) as $row
        ) {
            $ids[] = (int) $row['users_id'];
        }
        return array_values(array_diff($ids, self::visibleAmong($ids), [(int) Session::getLoginUserID()]));
    }

    /**
     * Hooks « pre_item_add » et « pre_item_update » sur User : le supérieur est une personne des
     * entités du compte. Un supérieur déjà enregistré et non modifié est gardé.
     *
     * @param mixed $user
     *
     * @return void
     */
    public static function checkSupervisor($user): void
    {
        if (
            !$user instanceof User
            || !is_array($user->input)
            || !isset($user->input['users_id_supervisor'])
            || !PluginCustombrandingClientaccount::isClient()
        ) {
            return;
        }

        $supervisor = (int) $user->input['users_id_supervisor'];
        if (
            $supervisor <= 0
            || $supervisor === (int) ($user->fields['users_id_supervisor'] ?? 0)
            || self::canSee($supervisor)
        ) {
            return;
        }

        unset($user->input['users_id_supervisor']);
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e(__('The supervisor was not saved: choose a person from your organization.', 'custombranding')),
            false,
            ERROR
        );
    }

    /**
     * @param int $users_id
     *
     * @return bool l'utilisateur est visible du compte client courant
     */
    public static function canSee(int $users_id): bool
    {
        if ($users_id === (int) Session::getLoginUserID()) {
            return true;
        }

        return self::visibleAmong([$users_id]) !== [];
    }

    /**
     * Hook « filter_actors » : intervenants proposés dans un ticket, un problème, un changement.
     *
     * @param mixed $params ['actors' => [...], 'params' => [...]]
     *
     * @return mixed
     */
    public static function filterActors($params)
    {
        if (!is_array($params) || !PluginCustombrandingClientaccount::isClient() || !is_array($params['actors'] ?? null)) {
            return $params;
        }

        $ids = [];
        array_walk_recursive($params['actors'], static function ($value, $key) use (&$ids) {
            // Repérage large : on ne garde ensuite que les entrées de type User.
            if ($key === 'items_id') {
                $ids[] = (int) $value;
            }
        });
        $visible = array_flip(self::visibleAmong($ids));
        $visible[(int) Session::getLoginUserID()] = true;

        $params['actors'] = self::keepVisible($params['actors'], $visible);

        return $params;
    }

    /**
     * @param array            $actors
     * @param array<int, true> $visible
     *
     * @return array
     */
    private static function keepVisible(array $actors, array $visible): array
    {
        $kept = [];
        foreach ($actors as $actor) {
            if (($actor['itemtype'] ?? null) === 'User' && !isset($visible[(int) ($actor['items_id'] ?? 0)])) {
                continue;
            }
            if (isset($actor['children']) && is_array($actor['children'])) {
                $actor['children'] = self::keepVisible($actor['children'], $visible);
            }
            $kept[] = $actor;
        }

        return $kept;
    }

    /**
     * @param int[] $users_ids
     *
     * @return int[] ceux qui ont une habilitation dans une entité active
     */
    private static function visibleAmong(array $users_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $users_ids = array_values(array_unique(array_filter($users_ids, static function (int $id): bool {
            return $id > 0;
        })));
        $entities = PluginCustombrandingClientaccount::activeEntities();
        if ($users_ids === [] || $entities === []) {
            return [];
        }

        $visible = [];
        foreach (
            $DB->request([
                'SELECT'   => ['users_id'],
                'DISTINCT' => true,
                'FROM'     => 'glpi_profiles_users',
                'WHERE'    => [
                    'users_id'    => $users_ids,
                    'entities_id' => $entities,
                ],
            ]) as $row
        ) {
            $visible[] = (int) $row['users_id'];
        }

        return $visible;
    }
}
