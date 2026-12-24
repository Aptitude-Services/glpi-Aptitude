<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/**
 * Liste des tickets (GLPI 12).
 *
 *  - titres, pour tous : « Demandeur » au lieu de « Demandeur - Demandeur », « Ingénieur » au lieu
 *    de « Attribué à - Technicien » ;
 *  - colonnes de « Mes tickets », pour les comptes clients : référence, titre, date d'ouverture,
 *    demandeur, ingénieur, priorité, dernière modification, statut. Ni catégorie, ni temps de
 *    résolution. Un compte qui a choisi ses propres colonnes les garde ; notre équipe garde celles
 *    réglées dans GLPI.
 */
class PluginCustombrandingTicketlist
{
    /** Options de recherche de GLPI. */
    private const REQUESTER  = 4;
    private const TECHNICIAN = 5;

    /**
     * Colonnes de « Mes tickets », après la référence et le titre, que GLPI place toujours en tête :
     * date d'ouverture, demandeur, ingénieur, priorité, dernière modification, statut.
     */
    private const CLIENT_COLUMNS = [15, self::REQUESTER, self::TECHNICIAN, 3, 19, 12];

    /**
     * Hook « pre_item_list » : page de la liste.
     *
     * @param mixed $params ['itemtype' => type listé]
     *
     * @return void
     */
    public static function preItemList($params): void
    {
        if (is_array($params) && ($params['itemtype'] ?? null) === Ticket::class) {
            self::adapt();
        }
    }

    /**
     * Hook « post_init » : rechargement de la liste (tri, page suivante, filtre), exports, critères
     * ajoutés à la recherche.
     *
     * @return void
     */
    public static function postInit(): void
    {
        $types = Session::getLoginUserID() !== false ? PluginCustombrandingSearchoptions::getListedTypes() : null;
        if ($types !== null && in_array(Ticket::class, $types, true)) {
            self::adapt();
        }
    }

    /**
     * @return void
     */
    private static function adapt(): void
    {
        PluginCustombrandingSearchoptions::edit(Ticket::class, [self::class, 'renameOptions']);

        $columns = self::getClientColumns();
        if ($columns !== null) {
            // Paramètre de GLPI : colonnes d'une recherche. La page de liste le lit dans $_GET, le
            // rechargement et les exports dans $_REQUEST ou $_GET.
            $_GET['forcetoview']     = $columns;
            $_REQUEST['forcetoview'] = $columns;
        }
    }

    /**
     * Colonnes imposées à un compte client.
     *
     * @return int[]|null null : colonnes de GLPI
     */
    private static function getClientColumns(): ?array
    {
        if (!PluginCustombrandingClientaccount::seesClientView()) {
            return null;
        }
        $personal = countElementsInTable('glpi_displaypreferences', [
            'itemtype'  => Ticket::class,
            'users_id'  => (int) Session::getLoginUserID(),
            'interface' => Session::getCurrentInterface(),
        ]);
        return $personal > 0 ? null : self::CLIENT_COLUMNS;
    }

    /**
     * Le titre d'une colonne est « groupe - option » : les deux options passent dans le premier
     * groupe, « Caractéristiques », que GLPI n'affiche pas.
     *
     * @param array $options identifiant => définition, noms de groupes compris
     *
     * @return array
     */
    public static function renameOptions(array $options): array
    {
        $moved = array_intersect_key($options, [self::REQUESTER => true, self::TECHNICIAN => true]);
        if (count($moved) !== 2 || !isset($options['common'])) {
            return $options;
        }
        $moved[self::TECHNICIAN]['name'] = __('Engineer', 'custombranding');

        $result = [];
        $in_common = false;
        foreach ($options as $key => $option) {
            if (isset($moved[$key])) {
                continue;
            }
            if ($in_common && !is_numeric($key)) {
                $result   += $moved;
                $in_common = false;
            }
            $result[$key] = $option;
            $in_common    = $in_common || $key === 'common';
        }
        return $result + $moved;
    }
}
