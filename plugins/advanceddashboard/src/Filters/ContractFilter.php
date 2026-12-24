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

use Contract;
use DBConnection;
use Glpi\Dashboard\Filters\AbstractFilter;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Search\Provider\SQLProvider;
use Ticket;
use Ticket_Contract;

/**
 * Filtre « Contrat » : tickets liés au contrat choisi (onglet Contrats du ticket).
 * S'applique aussi aux cartes natives des tickets.
 */
class ContractFilter extends AbstractFilter
{
    /** Option de recherche « Contrat » des tickets. */
    private const SEARCH_OPTION = 193;

    public static function getName(): string
    {
        return Contract::getTypeName(1);
    }

    public static function getId(): string
    {
        return 'advdash_contract';
    }

    public static function canBeApplied(string $table): bool
    {
        return $table === Ticket::getTable();
    }

    public static function getCriteria(string $table, $value): array
    {
        $id = is_scalar($value) ? (int) $value : 0;
        if ($id <= 0 || !self::canBeApplied($table)) {
            return [];
        }

        // Sous-requête plutôt que jointure : pas de doublons dans les comptages,
        // clé numérique pour ne pas écraser les conditions d'un autre filtre.
        return [
            'WHERE' => [
                [
                    "$table.id" => new QuerySubQuery([
                        'SELECT' => 'tickets_id',
                        'FROM'   => Ticket_Contract::getTable(),
                        'WHERE'  => ['contracts_id' => $id],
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
            Contract::class,
            ['used' => self::getUnreachable()]
        );
    }

    /**
     * Contrats que la liste des contrats ne montre pas à l'utilisateur (restrictions posées par
     * les autres plugins) : pas proposés non plus dans le filtre.
     *
     * @return list<int>
     */
    private static function getUnreachable(): array
    {
        $criteria = SQLProvider::getDefaultWhereCriteria(Contract::class);
        if ($criteria === []) {
            return [];
        }
        $rows = DBConnection::getReadConnection()->request([
            'SELECT' => 'id',
            'FROM'   => Contract::getTable(),
            'WHERE'  => ['NOT' => $criteria],
        ]);
        return array_map('intval', array_column(iterator_to_array($rows, false), 'id'));
    }
}
