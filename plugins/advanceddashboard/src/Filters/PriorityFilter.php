<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Advanceddashboard\Filters;

use Change;
use CommonITILObject;
use Dropdown;
use Glpi\Dashboard\Filters\AbstractFilter;
use Html;
use Problem;
use Ticket;

/**
 * Filtre « Priorité » (choix multiple) : tickets, changements et problèmes.
 * S'applique aussi aux cartes natives de ces objets.
 */
class PriorityFilter extends AbstractFilter
{
    /** Option de recherche « Priorité » des objets ITIL. */
    private const SEARCH_OPTION = 3;

    public static function getName(): string
    {
        return __('Priority');
    }

    public static function getId(): string
    {
        return 'advdash_priority';
    }

    public static function canBeApplied(string $table): bool
    {
        return in_array($table, [Ticket::getTable(), Change::getTable(), Problem::getTable()], true);
    }

    public static function getCriteria(string $table, $value): array
    {
        $priorities = self::getValues($value);
        if ($priorities === [] || !self::canBeApplied($table)) {
            return [];
        }

        return ['WHERE' => [["$table.priority" => $priorities]]];
    }

    public static function getSearchCriteria(string $table, $value): array
    {
        $priorities = self::getValues($value);
        if ($priorities === [] || !self::canBeApplied($table)) {
            return [];
        }

        // Une priorité : critère simple ; plusieurs : groupe « ou ».
        $criteria = [];
        foreach ($priorities as $index => $priority) {
            $criteria[] = [
                'link'       => $index === 0 ? 'AND' : 'OR',
                'field'      => self::SEARCH_OPTION,
                'searchtype' => 'equals',
                'value'      => $priority,
            ];
        }

        return count($criteria) === 1 ? $criteria : [['link' => 'AND', 'criteria' => $criteria]];
    }

    public static function getHtml($value): string
    {
        $id     = self::getId();
        $values = self::getValues($value);
        $rand   = mt_rand();

        $choices = [];
        foreach (range(6, 1) as $priority) {
            $choices[$priority] = CommonITILObject::getPriorityName($priority);
        }

        $field = Dropdown::showFromArray($id, $choices, [
            'values'      => $values,
            'multiple'    => true,
            'display'     => false,
            'rand'        => $rand,
            'width'       => '',
            'placeholder' => self::getName(),
            'on_change'   => "advdash_priority_{$rand}()",
        ]);

        $dom_id = Html::cleanId("dropdown_{$id}{$rand}");
        $field .= Html::scriptBlock("
            var advdash_priority_{$rand} = function() {
                var select   = $('#" . jsescape($dom_id) . "');
                var selected = (select.val() || []).filter(function (v) { return v !== ''; });
                GLPI.Dashboard.getActiveDashboard().saveFilter('" . jsescape($id) . "', selected);
                select.closest('fieldset').toggleClass('filled', selected.length > 0);
            };
        ");

        return self::field($id, $field, self::getName(), $values !== []);
    }

    /**
     * Priorités valides (1 à 6) contenues dans la valeur du filtre.
     *
     * @return list<int>
     */
    private static function getValues(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $ids    = [];
        foreach ($values as $v) {
            if (is_scalar($v) && (int) $v >= 1 && (int) $v <= 6) {
                $ids[] = (int) $v;
            }
        }
        return array_values(array_unique($ids));
    }
}
