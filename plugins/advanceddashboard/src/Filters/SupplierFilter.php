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
use CommonITILActor;
use Glpi\Dashboard\Filters\AbstractFilter;
use Glpi\DBAL\QuerySubQuery;
use Problem;
use Supplier;
use Ticket;

/**
 * Filtre « Fournisseur » : tickets, changements et problèmes attribués au fournisseur choisi.
 * S'applique aussi aux cartes natives de ces objets.
 */
class SupplierFilter extends AbstractFilter
{
    /** Option de recherche « Attribué à – Fournisseur » des objets ITIL. */
    private const SEARCH_OPTION = 6;

    public static function getName(): string
    {
        return Supplier::getTypeName(1);
    }

    public static function getId(): string
    {
        return 'advdash_supplier';
    }

    public static function canBeApplied(string $table): bool
    {
        return self::getItem($table) !== null;
    }

    public static function getCriteria(string $table, $value): array
    {
        $id   = is_scalar($value) ? (int) $value : 0;
        $item = self::getItem($table);
        if ($id <= 0 || $item === null) {
            return [];
        }

        $link = $item->supplierlinkclass;

        return [
            'WHERE' => [
                [
                    "$table.id" => new QuerySubQuery([
                        'SELECT' => $item::getForeignKeyField(),
                        'FROM'   => $link::getTable(),
                        'WHERE'  => [
                            'suppliers_id' => $id,
                            'type'         => CommonITILActor::ASSIGN,
                        ],
                    ]),
                ],
            ],
        ];
    }

    public static function getSearchCriteria(string $table, $value): array
    {
        $id = is_scalar($value) ? (int) $value : 0;
        if ($id <= 0 || !self::canBeApplied($table)) {
            return [];
        }

        return [[
            'link'       => 'AND',
            'field'      => self::SEARCH_OPTION,
            'searchtype' => 'equals',
            'value'      => $id,
        ]];
    }

    public static function getHtml($value): string
    {
        return self::displayList(
            self::getName(),
            is_scalar($value) ? (string) $value : '',
            self::getId(),
            Supplier::class
        );
    }

    private static function getItem(string $table): Ticket|Change|Problem|null
    {
        return match ($table) {
            Ticket::getTable()  => new Ticket(),
            Change::getTable()  => new Change(),
            Problem::getTable() => new Problem(),
            default             => null,
        };
    }
}
