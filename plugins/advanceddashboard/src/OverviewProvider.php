<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Advanceddashboard;

use Agent;
use Computer;
use DateTimeImmutable;
use DBConnection;
use DBmysql;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Item_Ticket;
use NetworkEquipment;
use Plugin;
use PluginCustombrandingEntitylogo;
use Session;
use Ticket;

/**
 * Fournisseurs du tableau « Vue générale » : chiffres clés, tendances, performances
 * par client, état du parc (« À traiter » vient de GeneralProvider::todo()).
 *
 * Mêmes règles que les autres cartes : tickets visibles par l'utilisateur, entités
 * actives, droits de lecture par type d'équipement, filtres du tableau de bord.
 */
final class OverviewProvider
{
    private const SEARCH_OPENING_DATE = 15;
    private const SEARCH_SOLVE_DATE   = 17;

    /** Un équipement est « connecté » si l'inventaire l'a vu depuis moins de 48 h. */
    private const CONNECTED_DELAY = '-48 hours';

    /** Au-delà, les tendances passent d'un point par jour à un point par semaine, puis par mois. */
    private const MAX_DAYS_DAILY  = 62;
    private const MAX_DAYS_WEEKLY = 370;

    /**
     * Quatre chiffres de la période : en cours, créés, délai moyen de résolution, SLA.
     * Mêmes calculs que « Performances par client » : les totaux concordent.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function stats(array $params = []): array
    {
        $params  = GeneralProvider::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();

        $begin = DBmysql::quoteValue(Period::sql($period->begin));
        $end   = DBmysql::quoteValue(Period::sql($period->end));

        $row = DBConnection::getReadConnection()->request([
            'SELECT' => array_merge(
                [new QueryExpression("SUM(CASE WHEN `$t`.`date` >= $begin AND `$t`.`date` < $end THEN 1 ELSE 0 END)", 'created')],
                Provider::rankingAggregates($period)
            ),
            'FROM'   => $t,
            'WHERE'  => [
                "$t.id" => Metrics::visibleTicketsCriteria($filters),
                Provider::rankingScope($period, true),
            ],
        ])->current() ?? [];

        $solved  = (int) ($row['solved'] ?? 0);
        $sla_den = (int) ($row['sla_den'] ?? 0);

        $solved_url = GeneralProvider::ticketUrl([
            GeneralProvider::criterion(self::SEARCH_SOLVE_DATE, 'morethan', Period::sql($period->begin)),
            GeneralProvider::criterion(self::SEARCH_SOLVE_DATE, 'lessthan', Period::sql($period->end)),
        ], $filters);

        return [
            'label'        => $params['label'],
            'period_label' => $period->label(),
            'stats'        => [
                'open' => [
                    'value' => (int) ($row['open'] ?? 0),
                    'url'   => GeneralProvider::ticketUrl([GeneralProvider::notOld()], $filters),
                ],
                'created' => [
                    'value' => (int) ($row['created'] ?? 0),
                    'url'   => GeneralProvider::ticketUrl([
                        GeneralProvider::criterion(self::SEARCH_OPENING_DATE, 'morethan', Period::sql($period->begin)),
                        GeneralProvider::criterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($period->end)),
                    ], $filters),
                ],
                'delay' => [
                    'value'  => $solved > 0 ? (float) $row['solve_sum'] / $solved : null,
                    'target' => (float) Config::getTarget('target_mttr') * HOUR_TIMESTAMP,
                    'url'    => $solved_url,
                ],
                'sla' => [
                    'value'  => $sla_den > 0 ? round(100 * (int) $row['sla_num'] / $sla_den, 1) : null,
                    'target' => Config::getTarget('target_sla_ttr'),
                    'url'    => $solved_url,
                ],
            ],
        ];
    }

    /**
     * Tickets créés et résolus au fil de la période : un point par jour, par semaine
     * (à partir du lundi) ou par mois selon sa longueur.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function trend(array $params = []): array
    {
        $params  = GeneralProvider::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();
        $db      = DBConnection::getReadConnection();

        $step = $period->days <= self::MAX_DAYS_DAILY ? 'day' : ($period->days <= self::MAX_DAYS_WEEKLY ? 'week' : 'month');

        // Tous les points de la période, y compris ceux sans ticket.
        $points = [];
        for ($day = $period->begin; $day < $period->end; $day = $day->modify('+1 day')) {
            $points[self::bucket($day, $step)] = 0;
        }
        $series = ['created' => $points, 'solved' => $points];

        foreach (['created' => 'date', 'solved' => 'solvedate'] as $name => $field) {
            $iterator = $db->request([
                'SELECT'  => [
                    new QueryExpression("DATE(`$t`.`$field`)", 'day'),
                    new QueryExpression('COUNT(*)', 'nb'),
                ],
                'FROM'    => $t,
                'WHERE'   => [
                    "$t.id" => Metrics::visibleTicketsCriteria($filters),
                    ["$t.$field" => ['>=', Period::sql($period->begin)]],
                    ["$t.$field" => ['<', Period::sql($period->end)]],
                ],
                'GROUPBY' => ['day'],
            ]);
            foreach ($iterator as $row) {
                $bucket = self::bucket(new DateTimeImmutable((string) $row['day']), $step);
                if (isset($series[$name][$bucket])) {
                    $series[$name][$bucket] += (int) $row['nb'];
                }
            }
        }

        return [
            'label'        => $params['label'],
            'period_label' => $period->label(),
            'step'         => $step,
            'dates'        => array_keys($points),
            'created'      => array_values($series['created']),
            'solved'       => array_values($series['solved']),
        ];
    }

    /**
     * Activité par client (entité), avec le logo de l'entité s'il y en a un.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function clients(array $params = []): array
    {
        $ranking = Provider::rankingClients($params);
        foreach ($ranking['data']['rows'] as &$row) {
            $row['logo'] = self::entityLogo((int) $row['id']);
        }
        return $ranking;
    }

    /**
     * État du parc : par type d'équipement (GeneralProvider::assetFamilies), nombre, équipements connectés et part opérationnelle.
     * « Opérationnel » : aucun incident en cours n'est lié à l'équipement.
     *
     * Les ordinateurs et le matériel réseau sont toujours affichés, les autres types
     * seulement s'il y en a.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function assets(array $params = []): array
    {
        $params = GeneralProvider::params($params);
        $db     = DBConnection::getReadConnection();
        $recent = DBmysql::quoteValue(Period::sql(new DateTimeImmutable(self::CONNECTED_DELAY)));
        $agents = Agent::getTable();

        $types = [];
        foreach (GeneralProvider::assetFamilies() as $family) {
            $itemtype = $family['itemtype'];
            $table    = $itemtype::getTable();
            $where    = $family['where'];
            $q_type   = DBmysql::quoteValue($itemtype);
            $followed = $db->fieldExists($table, 'is_dynamic') && $db->fieldExists($table, 'last_inventory_update');

            $total = $family['count'];
            if ($total === 0 && !in_array($itemtype, [Computer::class, NetworkEquipment::class], true)) {
                continue;
            }

            $row = [];
            if ($followed && $total > 0) {
                $select   = [];
                $select[] = new QueryExpression("SUM(CASE WHEN `$table`.`is_dynamic` = 1 THEN 1 ELSE 0 END)", 'followed');
                $select[] = new QueryExpression(
                    "SUM(CASE WHEN `$table`.`last_inventory_update` >= $recent"
                    . " OR EXISTS (SELECT 1 FROM `$agents` AS `adv_a` WHERE `adv_a`.`itemtype` = $q_type"
                    . " AND `adv_a`.`items_id` = `$table`.`id` AND `adv_a`.`last_contact` >= $recent)"
                    . ' THEN 1 ELSE 0 END)',
                    'connected'
                );
                $row = $db->request(['SELECT' => $select, 'FROM' => $table, 'WHERE' => $where])->current() ?? [];
            }

            $types[] = [
                'icon'        => $family['icon'],
                'label'       => $itemtype === Computer::class
                    ? _n('Poste de travail', 'Postes de travail', $total === 0 ? Session::getPluralNumber() : $total, 'advanceddashboard')
                    : $family['label'],
                'type_name'   => $family['named'] ? $family['label'] : $itemtype::getTypeName(Session::getPluralNumber()),
                'named'       => $family['named'],
                'total'       => $total,
                // Sans équipement suivi par l'inventaire (saisie manuelle), on ne sait pas s'il est connecté.
                'connected'   => (int) ($row['followed'] ?? 0) > 0 ? (int) $row['connected'] : null,
                'operational' => $total > 0 ? self::operationalShare($itemtype, $where, $total) : null,
                'url'         => $family['url'],
            ];
        }

        return [
            'label' => $params['label'],
            'types' => $types,
        ];
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /** Date (AAAA-MM-JJ) du point auquel appartient un jour. */
    private static function bucket(DateTimeImmutable $day, string $step): string
    {
        return match ($step) {
            'week'  => $day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d'),
            'month' => $day->format('Y-m-01'),
            default => $day->format('Y-m-d'),
        };
    }

    /**
     * Part (%) des équipements d'un type sans incident en cours, ou null si
     * l'utilisateur ne peut pas voir les tickets.
     *
     * @param class-string $itemtype
     * @param array<mixed> $where    équipements comptés dans $total
     */
    private static function operationalShare(string $itemtype, array $where, int $total): ?float
    {
        if (!Ticket::canView()) {
            return null;
        }
        $t     = Ticket::getTable();
        $link  = Item_Ticket::getTable();
        $table = $itemtype::getTable();

        $down = (int) (DBConnection::getReadConnection()->request([
            'SELECT'     => [new QueryExpression("COUNT(DISTINCT `$link`.`items_id`)", 'nb')],
            'FROM'       => $link,
            'INNER JOIN' => [
                $t => ['ON' => [$link => 'tickets_id', $t => 'id']],
            ],
            'WHERE'      => [
                "$link.itemtype" => $itemtype,
                "$link.items_id" => new QuerySubQuery(['SELECT' => "$table.id", 'FROM' => $table, 'WHERE' => $where]),
                "$t.id"          => Metrics::visibleTicketsCriteria([]),
                "$t.type"        => Ticket::INCIDENT_TYPE,
                "$t.status"      => Ticket::getNotSolvedStatusArray(),
            ],
        ])->current()['nb'] ?? 0);

        // Un seul équipement en panne ne doit jamais s'arrondir à 100 %.
        $share = 100 * ($total - $down) / $total;
        return $down > 0 ? min(99.9, round($share, 1)) : 100.0;
    }

    /**
     * Logo réduit déposé sur l'entité elle-même (plugin custombranding), ou '' :
     * le logo d'une entité parente ne distinguerait pas les clients entre eux.
     */
    private static function entityLogo(int $entities_id): string
    {
        if (!Plugin::isPluginActive('custombranding') || !class_exists(PluginCustombrandingEntitylogo::class)) {
            return '';
        }
        if (PluginCustombrandingEntitylogo::getOwner($entities_id) !== $entities_id) {
            return '';
        }
        return (string) PluginCustombrandingEntitylogo::getImageUrl('logo_reduced', $entities_id);
    }
}
