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
 * Carte « Équipements » de l'accueil du portail : nombre total, puis par type de matériel
 * (Imprimantes, Téléphones…) et, dans chacun, par type renseigné sur les fiches. Le matériel réseau
 * n'a pas de titre commun : ses types (Switch, Pare-feu…) sont au premier niveau, comme les filtres de
 * « Hardware » (PluginCustombrandingAssetmenu).
 *
 * Types comptés : ceux du menu « Parc », sans les masqués de l'onglet « Types » de l'entité
 * (PluginCustombrandingClienttypes). L'admin client et l'utilisateur d'un même client lisent donc
 * les mêmes chiffres. Il faut en plus :
 *  - interface standard : le droit de lire ce type ; la carte renvoie alors vers les listes, qui
 *    affichent le même nombre ;
 *  - interface simplifiée : que le profil puisse lier ce type à un ticket. Ce compte n'a pas accès
 *    aux listes : pas de lien.
 *
 * Ce fichier reste lisible par PHP 7.4, comme le portail.
 */
class PluginCustombrandingClientassets
{
    /** Types du menu « Parc » qui ne sont pas des équipements. */
    private const NOT_EQUIPMENT = ['Software', 'CartridgeItem', 'ConsumableItem', 'Unmanaged', 'Cable', PluginCustombrandingAssetmenu::SOFTWARE];

    /**
     * @return string[] types comptés pour le compte connecté, dans l'ordre du menu
     */
    private static function getTypes(): array
    {
        $hidden = PluginCustombrandingToolbox::isGlpi12OrLater()
            ? PluginCustombrandingClienttypes::getHidden((int) ($_SESSION['glpiactive_entity'] ?? 0))
            : [];
        $central = Session::getCurrentInterface() === 'central';
        $linked  = $_SESSION['glpiactiveprofile']['helpdesk_item_type'] ?? [];
        $linked  = is_array($linked) ? $linked : [];

        $types = [];
        foreach (array_unique(PluginCustombrandingMenu::getAssetTypes()) as $type) {
            if (
                !in_array($type, self::NOT_EQUIPMENT, true)
                && !in_array($type, $hidden, true)
                && !is_subclass_of($type, Item_Devices::class)
                && ($central ? $type::canView() : in_array($type, $linked, true))
            ) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Équipements des entités actives, hors corbeille et gabarits : les mêmes que dans les listes.
     *
     * @return array<int, array{label: string, icon: string, url: string, count: int,
     *                          kinds: array<int, array{label: string, url: string, count: int}>}>|null
     *         types qui ont au moins un équipement ; null si le compte ne peut en voir aucun
     */
    public static function getGroups(): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $types = self::getTypes();
        if ($types === []) {
            return null;
        }
        $with_links = Session::getCurrentInterface() === 'central';

        $groups = [];
        foreach ($types as $type) {
            $item  = new $type();
            $table = $type::getTable();
            $field = method_exists($item, 'getTypeForeignKeyField') ? $item->getTypeForeignKeyField() : null;

            $criteria = ['COUNT' => 'total', 'FROM' => $table, 'WHERE' => self::getListCriteria($type)];
            if ($field !== null) {
                $criteria['SELECT']  = [$table . '.' . $field];
                $criteria['GROUPBY'] = [$table . '.' . $field];
            }
            $counts = [];
            foreach ($DB->request($criteria) as $row) {
                $counts[$field !== null ? (int) $row[$field] : 0] = (int) $row['total'];
            }
            $total = array_sum($counts);
            if ($total === 0) {
                continue;
            }

            $icon  = (string) $type::getIcon();
            $kinds = $field !== null ? self::getKinds($item, $counts, $with_links) : [];
            if ($type === NetworkEquipment::class && $kinds !== []) {
                foreach ($kinds as $kind) {
                    $groups[] = $kind + ['icon' => $icon, 'kinds' => []];
                }
                continue;
            }
            $groups[] = [
                'label' => (string) $type::getTypeName($total),
                'icon'  => $icon,
                'url'   => $with_links ? (string) $type::getSearchURL() : '',
                'count' => $total,
                'kinds' => $kinds,
            ];
        }
        return $groups;
    }

    /**
     * Fiches des entités actives, hors corbeille et gabarits.
     *
     * @param string     $type
     * @param int[]|null $entities entités à la place des entités actives
     *
     * @return array critères SQL
     */
    public static function getListCriteria(string $type, ?array $entities = null): array
    {
        $item  = new $type();
        $table = $type::getTable();
        $where = getEntitiesRestrictCriteria($table, '', $entities ?? '', $item->maybeRecursive());
        if ($item->maybeDeleted()) {
            $where[$table . '.is_deleted'] = 0;
        }
        if ($item->maybeTemplate()) {
            $where[$table . '.is_template'] = 0;
        }
        if (method_exists($type, 'getSystemSQLCriteria')) {
            // Les types ajoutés à GLPI partagent une même table.
            $where = array_merge($where, $type::getSystemSQLCriteria($table));
        }
        return $where;
    }

    /**
     * Détail d'un type de matériel, le plus nombreux d'abord ; les fiches sans type à la fin.
     *
     * @param CommonDBTM      $item
     * @param array<int, int> $counts     type renseigné sur la fiche (0 : aucun) => nombre
     * @param bool            $with_links
     *
     * @return array<int, array{label: string, url: string, count: int}> vide si aucune fiche n'a de type
     */
    private static function getKinds(CommonDBTM $item, array $counts, bool $with_links): array
    {
        $table  = $item->getTypeClass()::getTable();
        $option = $with_links ? self::getSearchOption($item, $table) : 0;

        $untyped = $counts[0] ?? 0;
        unset($counts[0]);
        $kinds = [];
        foreach ($counts as $id => $count) {
            $name = trim((string) Dropdown::getDropdownName($table, $id, false, true, false, ''));
            if ($name === '' || $name === '&nbsp;') {
                $untyped += $count; // type supprimé depuis
                continue;
            }
            $url = '';
            if ($option > 0) {
                $list = $item::getSearchURL();
                $url  = $list . (strpos($list, '?') === false ? '?' : '&') . http_build_query([
                    'criteria' => [['link' => 'AND', 'field' => $option, 'searchtype' => 'equals', 'value' => $id]],
                    'reset'    => 'reset',
                ]);
            }
            $kinds[] = ['label' => $name, 'url' => $url, 'count' => $count];
        }
        usort($kinds, static function (array $a, array $b): int {
            return ($b['count'] <=> $a['count']) ?: strnatcasecmp($a['label'], $b['label']);
        });
        if ($kinds !== [] && $untyped > 0) {
            $label   = $item instanceof NetworkEquipment
                ? __('Network without type', 'custombranding')
                : __('Type not specified', 'custombranding');
            $kinds[] = ['label' => $label, 'url' => '', 'count' => $untyped];
        }
        return $kinds;
    }

    /**
     * Critère de recherche d'un matériel qui porte sur un intitulé (son type, son statut…).
     *
     * @param CommonDBTM $item
     * @param string     $table table de l'intitulé
     * @param string     $field
     *
     * @return int 0 s'il n'y en a pas
     */
    public static function getSearchOption(CommonDBTM $item, string $table, string $field = 'name'): int
    {
        foreach ($item->searchOptions() as $id => $option) {
            if (is_array($option) && ($option['table'] ?? '') === $table && ($option['field'] ?? '') === $field) {
                return (int) $id;
            }
        }
        return 0;
    }

    /**
     * @return string carte, ou chaîne vide si le compte ne peut voir aucun équipement
     */
    public static function render(): string
    {
        $groups = self::getGroups();
        if ($groups === null) {
            return '';
        }

        $html = '<div class="cb-card cb-assets">'
            . '<div class="cb-assets-total"><i class="ti ti-devices" aria-hidden="true"></i>'
            . '<h2 class="cb-kpi-label">' . self::e(__('Your equipment', 'custombranding')) . '</h2>'
            . '<span class="cb-kpi-value">' . array_sum(array_column($groups, 'count')) . '</span></div>';

        if ($groups === []) {
            return $html . '<p class="cb-assets-none">' . self::e(__('No equipment registered yet.', 'custombranding')) . '</p></div>';
        }

        $html .= '<ul class="cb-assets-groups">';
        foreach ($groups as $group) {
            $html .= '<li class="cb-assets-group"><div class="cb-assets-head">'
                . '<i class="' . self::e($group['icon']) . '" aria-hidden="true"></i>'
                . self::link($group['url'], 'cb-assets-name', self::e($group['label']))
                . '<span class="cb-assets-count">' . $group['count'] . '</span></div>';
            if ($group['kinds'] !== []) {
                $html .= '<ul class="cb-assets-kinds">';
                foreach ($group['kinds'] as $kind) {
                    $html .= '<li>' . self::link(
                        $kind['url'],
                        'cb-assets-kind',
                        self::e($kind['label']) . ' <strong>' . $kind['count'] . '</strong>'
                    ) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</li>';
        }
        return $html . '</ul></div>';
    }

    /**
     * @param string $url   vide : texte sans lien
     * @param string $class
     * @param string $inner HTML déjà échappé
     *
     * @return string
     */
    private static function link(string $url, string $class, string $inner): string
    {
        return $url !== ''
            ? '<a class="' . $class . '" href="' . self::e($url) . '">' . $inner . '</a>'
            : '<span class="' . $class . '">' . $inner . '</span>';
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function e(string $text): string
    {
        return PluginCustombrandingToolbox::e($text);
    }
}
