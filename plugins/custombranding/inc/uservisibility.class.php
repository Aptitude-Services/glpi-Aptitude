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
 *  - intervenants d'un ticket, d'un problème, d'un changement (hook « filter_actors »).
 *
 * Les autres listes déroulantes d'utilisateurs (responsable, utilisateur d'un matériel…)
 * n'ont pas de point d'accroche dans GLPI 12 : elles ne sont pas filtrées.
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
