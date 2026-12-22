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

use CommonITILActor;
use DateTimeImmutable;
use DBConnection;
use DBmysql;
use DbUtils;
use Glpi\Dashboard\Provider as GlpiProvider;
use Glpi\DBAL\QueryExpression;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Rapport\Report;
use Plugin;
use Session;
use Ticket;
use Ticket_User;
use Toolbox;

/**
 * Fournisseurs de données des cartes (appelés par le moteur natif, voir Cards).
 *
 * Chaque fournisseur reçoit les paramètres du moteur : « label » (titre de la carte)
 * et « apply_filters » (valeurs des filtres du tableau de bord).
 */
final class Provider
{
    private const SEARCH_ASSIGNED_TECH = 5;
    private const SEARCH_STATUS        = 12;
    private const SEARCH_OPENING_DATE  = 15;
    private const SEARCH_SOLVE_DATE    = 17;
    private const SEARCH_ENTITY        = 80;

    /**
     * Filtres natifs applicables aux rapports. Les autres se fient au nom des colonnes
     * (« type », « users_id ») qui n'ont pas le même sens dans la table des rapports.
     */
    public const RAPPORT_FILTERS = ['dates', 'dates_mod', 'entity'];

    /**
     * Indicateur comparé à la période précédente (widgets « Indicateur avec tendance » et « Jauge »).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function kpi(string $metric, array $params = []): array
    {
        $params     = self::params($params);
        $definition = Metrics::getDefinitions()[$metric] ?? null;
        if ($definition === null) {
            return [];
        }

        $result = Metrics::compute($metric, $params['apply_filters']);
        $period = $result['period'];

        $target = $definition['target'] !== null ? Config::getTarget($definition['target']) : null;

        return [
            'label'          => $params['label'],
            'icon'           => $definition['icon'],
            'alt'            => $definition['description'],
            'kind'           => $definition['kind'],
            'better'         => $definition['better'],
            'value'          => $result['current'],
            'previous'       => $result['previous'],
            'spark'          => $result['spark'],
            'sample'         => $result['sample'],
            // Objectifs saisis en heures, durées calculées en secondes.
            'target'         => $target !== null && $definition['kind'] === Metrics::KIND_DURATION ? $target * HOUR_TIMESTAMP : $target,
            'period_label'   => $period->label(),
            'previous_label' => $period->previousLabel(),
            'url'            => self::kpiUrl($metric, $period, $params['apply_filters']),
        ];
    }

    /**
     * Tickets en cours par ancienneté (widgets natifs : secteurs, barres, nombres).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function backlogAge(array $params = []): array
    {
        $params = self::params($params);
        $t      = Ticket::getTable();
        $now    = new DateTimeImmutable();

        // Tranches : [libellé (court, pour les axes), créé avant, créé depuis] (null : pas de borne).
        $buckets = [
            [__('< 24 h', 'advanceddashboard'), null, '-1 day'],
            [__('1 à 3 j', 'advanceddashboard'), '-1 day', '-3 days'],
            [__('3 à 7 j', 'advanceddashboard'), '-3 days', '-7 days'],
            [__('7 à 30 j', 'advanceddashboard'), '-7 days', '-30 days'],
            [__('> 30 j', 'advanceddashboard'), '-30 days', null],
        ];

        $select = [];
        foreach ($buckets as $k => [, $newer, $older]) {
            $conditions = [];
            if ($newer !== null) {
                $conditions[] = "`$t`.`date` < " . DBmysql::quoteValue(Period::sql($now->modify($newer)));
            }
            if ($older !== null) {
                $conditions[] = "`$t`.`date` >= " . DBmysql::quoteValue(Period::sql($now->modify($older)));
            }
            $select[] = new QueryExpression('SUM(CASE WHEN ' . implode(' AND ', $conditions) . ' THEN 1 ELSE 0 END)', "b$k");
        }

        $row = DBConnection::getReadConnection()->request([
            'SELECT' => $select,
            'FROM'   => $t,
            'WHERE'  => [
                "$t.id"     => Metrics::visibleTicketsCriteria($params['apply_filters']),
                "$t.status" => Ticket::getNotSolvedStatusArray(),
            ],
        ])->current() ?? [];

        $data = [];
        foreach ($buckets as $k => [$label, $newer, $older]) {
            $criteria = [self::notOldCriteria()];
            if ($newer !== null) {
                $criteria[] = self::searchCriterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($now->modify($newer)));
            }
            if ($older !== null) {
                $criteria[] = self::searchCriterion(self::SEARCH_OPENING_DATE, 'morethan', Period::sql($now->modify($older)));
            }
            $data[] = [
                'label'  => $label,
                'number' => (int) ($row["b$k"] ?? 0),
                'url'    => self::ticketSearchUrl($criteria, $params['apply_filters']),
            ];
        }

        if (array_sum(array_column($data, 'number')) === 0) {
            $data = ['nodata' => true];
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-hourglass',
            'data'  => $data,
        ];
    }

    /**
     * Tickets créés par jour de la semaine et heure (widget « Carte de chaleur »).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function heatmap(array $params = []): array
    {
        $params = self::params($params);
        $period = Period::fromFilters($params['apply_filters']);
        $t      = Ticket::getTable();

        $iterator = DBConnection::getReadConnection()->request([
            'SELECT'  => [
                new QueryExpression("DAYOFWEEK(`$t`.`date`)", 'dow'),
                new QueryExpression("HOUR(`$t`.`date`)", 'hour'),
                new QueryExpression('COUNT(*)', 'nb'),
            ],
            'FROM'    => $t,
            'WHERE'   => [
                "$t.id" => Metrics::visibleTicketsCriteria($params['apply_filters']),
                ["$t.date" => ['>=', Period::sql($period->begin)]],
                ["$t.date" => ['<', Period::sql($period->end)]],
            ],
            'GROUPBY' => ['dow', 'hour'],
        ]);

        // DAYOFWEEK : 1 = dimanche … 7 = samedi ; affichage du lundi (0) au dimanche (6).
        $values = [];
        $total  = 0;
        foreach ($iterator as $row) {
            $day      = ((int) $row['dow'] + 5) % 7;
            $values[] = [(int) $row['hour'], $day, (int) $row['nb']];
            $total   += (int) $row['nb'];
        }

        $week = Toolbox::getDaysOfWeekArray();
        $days = [$week[1], $week[2], $week[3], $week[4], $week[5], $week[6], $week[0]];

        return [
            'label'        => $params['label'],
            'icon'         => 'ti ti-calendar-time',
            'period_label' => $period->label(),
            'data'         => [
                'days'   => $days,
                'values' => $values,
                'total'  => $total,
            ],
        ];
    }

    /**
     * Classement des techniciens (widget « Classement »).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function rankingTechnicians(array $params = []): array
    {
        $params = self::params($params);
        $period = Period::fromFilters($params['apply_filters']);
        $t      = Ticket::getTable();
        $tu     = Ticket_User::getTable();

        $iterator = DBConnection::getReadConnection()->request([
            'SELECT'     => array_merge(['adv_tu.users_id AS id'], self::rankingAggregates($period)),
            'FROM'       => $t,
            'INNER JOIN' => [
                "$tu AS adv_tu" => [
                    'ON' => [
                        'adv_tu' => 'tickets_id',
                        $t       => 'id',
                        ['AND' => ['adv_tu.type' => CommonITILActor::ASSIGN]],
                    ],
                ],
            ],
            'WHERE'      => [
                "$t.id" => Metrics::visibleTicketsCriteria($params['apply_filters']),
                self::rankingScope($period, false),
            ],
            'GROUPBY'    => ['adv_tu.users_id'],
        ]);

        $dbu  = new DbUtils();
        $rows = [];
        foreach ($iterator as $row) {
            $id     = (int) $row['id'];
            $rows[] = [
                'cells' => [
                    $dbu->getUserName($id),
                    (int) $row['open'],
                    (int) $row['solved'],
                    self::ratio((float) $row['solve_sum'], (float) $row['solved']),
                    self::percent((float) $row['sla_num'], (float) $row['sla_den']),
                ],
                'url'   => self::ticketSearchUrl([
                    self::notOldCriteria(),
                    self::searchCriterion(self::SEARCH_ASSIGNED_TECH, 'equals', $id),
                ], $params['apply_filters']),
                'sort'  => [(int) $row['open'], (int) $row['solved']],
            ];
        }

        return self::ranking($params, $period, 'ti ti-users', __('Technicien', 'advanceddashboard'), $rows, false);
    }

    /**
     * Classement des clients, c'est-à-dire des entités (widget « Classement »).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function rankingClients(array $params = []): array
    {
        $params = self::params($params);
        $period = Period::fromFilters($params['apply_filters']);
        $t      = Ticket::getTable();
        $db     = DBConnection::getReadConnection();

        $begin = DBmysql::quoteValue(Period::sql($period->begin));
        $end   = DBmysql::quoteValue(Period::sql($period->end));

        $iterator = $db->request([
            'SELECT'  => array_merge(
                ["$t.entities_id AS id"],
                [new QueryExpression("SUM(CASE WHEN `$t`.`date` >= $begin AND `$t`.`date` < $end THEN 1 ELSE 0 END)", 'created')],
                self::rankingAggregates($period)
            ),
            'FROM'    => $t,
            'WHERE'   => [
                "$t.id" => Metrics::visibleTicketsCriteria($params['apply_filters']),
                self::rankingScope($period, true),
            ],
            'GROUPBY' => ["$t.entities_id"],
        ]);

        $stats = iterator_to_array($iterator, false);
        $names = [];
        if ($stats !== []) {
            foreach ($db->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => array_column($stats, 'id')]]) as $entity) {
                $names[(int) $entity['id']] = (string) $entity['name'];
            }
        }

        $rows = [];
        foreach ($stats as $row) {
            $id     = (int) $row['id'];
            $rows[] = [
                'cells' => [
                    $names[$id] ?? (string) $id,
                    (int) $row['created'],
                    (int) $row['open'],
                    (int) $row['solved'],
                    self::ratio((float) $row['solve_sum'], (float) $row['solved']),
                    self::percent((float) $row['sla_num'], (float) $row['sla_den']),
                ],
                'url'   => self::ticketSearchUrl([
                    self::notOldCriteria(),
                    self::searchCriterion(self::SEARCH_ENTITY, 'equals', $id),
                ], $params['apply_filters']),
                'sort'  => [(int) $row['open'], (int) $row['created']],
                'id'    => $id,
            ];
        }

        return self::ranking($params, $period, 'ti ti-building', __('Client', 'advanceddashboard'), $rows, true);
    }

    /**
     * Respect des SLA mois par mois sur les 12 derniers mois de la période
     * (widgets natifs à plusieurs séries : lignes, barres, aires).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function slaTrend(array $params = []): array
    {
        $params  = self::params($params);
        $period  = Period::fromFilters($params['apply_filters']);
        $t       = Ticket::getTable();
        $db      = DBConnection::getReadConnection();
        $visible = Metrics::visibleTicketsCriteria($params['apply_filters']);

        $last  = $period->end->modify('-1 second');
        $first = $last->modify('first day of this month')->setTime(0, 0)->modify('-11 months');

        $months = [];
        for ($month = $first; $month <= $last; $month = $month->modify('+1 month')) {
            $months[$month->format('Y-m')] = ['ttr' => null, 'tto' => null];
        }

        $series = [
            'ttr' => [
                'date'  => "$t.solvedate",
                'where' => [['NOT' => ["$t.time_to_resolve" => null]]],
                'num'   => "SUM(CASE WHEN `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)",
            ],
            'tto' => [
                'date'  => "$t.date",
                'where' => [
                    ['NOT' => ["$t.time_to_own" => null]],
                    ['OR' => [
                        ['NOT' => ["$t.takeintoaccountdate" => null]],
                        ["$t.time_to_own" => ['<', Period::sql(new DateTimeImmutable())]],
                    ]],
                ],
                'num'   => "SUM(CASE WHEN `$t`.`takeintoaccountdate` IS NOT NULL AND `$t`.`takeintoaccountdate` <= `$t`.`time_to_own` THEN 1 ELSE 0 END)",
            ],
        ];

        foreach ($series as $key => $serie) {
            [$table, $field] = explode('.', $serie['date'], 2);
            $iterator = $db->request([
                'SELECT'  => [
                    new QueryExpression("DATE_FORMAT(`$table`.`$field`, '%Y-%m')", 'month'),
                    new QueryExpression($serie['num'], 'num'),
                    new QueryExpression('COUNT(*)', 'den'),
                ],
                'FROM'    => $t,
                'WHERE'   => array_merge(
                    ["$t.id" => $visible],
                    $serie['where'],
                    [
                        [$serie['date'] => ['>=', Period::sql($first)]],
                        [$serie['date'] => ['<', Period::sql($period->end)]],
                    ]
                ),
                'GROUPBY' => ['month'],
            ]);
            foreach ($iterator as $row) {
                if (isset($months[$row['month']])) {
                    $months[$row['month']][$key] = self::percent((float) $row['num'], (float) $row['den']);
                }
            }
        }

        $month_names = Toolbox::getMonthsOfYearArray();
        $labels      = [];
        foreach (array_keys($months) as $month) {
            [$year, $number] = explode('-', (string) $month);
            $labels[] = sprintf('%s %s', $month_names[(int) $number] ?? $number, $year);
        }

        $has_data = false;
        foreach ($months as $values) {
            if ($values['ttr'] !== null || $values['tto'] !== null) {
                $has_data = true;
                break;
            }
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-chart-line',
            'data'  => $has_data ? [
                'labels' => $labels,
                'series' => [
                    ['name' => __('SLA de résolution (%)', 'advanceddashboard'), 'data' => array_column($months, 'ttr')],
                    ['name' => __('SLA de prise en charge (%)', 'advanceddashboard'), 'data' => array_column($months, 'tto')],
                ],
            ] : ['nodata' => true],
        ];
    }

    /**
     * Rapports d'intervention par statut (plugin Rapport).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function rapportStatus(array $params = []): array
    {
        $params  = self::params($params);
        $table   = self::checkRapportAccess();
        $filters = array_intersect_key($params['apply_filters'], array_flip(self::RAPPORT_FILTERS));

        $iterator = DBConnection::getReadConnection()->request(array_merge_recursive(
            [
                'SELECT'  => ["$table.status", new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $table,
                'WHERE'   => self::rapportVisibility($table),
                'GROUPBY' => ["$table.status"],
            ],
            GlpiProvider::getFiltersCriteria($table, $filters)
        ));
        $counts = [];
        foreach ($iterator as $row) {
            $counts[(int) $row['status']] = (int) $row['nb'];
        }

        $colors = [
            Report::STATUS_DRAFT     => '#9ba7b7',
            Report::STATUS_SUBMITTED => '#f59f00',
            Report::STATUS_TO_FIX    => '#d63939',
            Report::STATUS_VALIDATED => '#4299e1',
            Report::STATUS_SENT      => '#2fb344',
        ];
        $statuses = Report::getStatuses();
        if (!Report::isTeamMember()) {
            $statuses = array_intersect_key($statuses, array_flip(Report::CLIENT_VISIBLE_STATUSES));
        }

        $search = GlpiProvider::getSearchFiltersCriteria($table, $filters)['criteria'] ?? [];
        $data   = [];
        foreach ($statuses as $status => $label) {
            $data[] = [
                'label'  => $label,
                'number' => $counts[$status] ?? 0,
                'color'  => $colors[$status] ?? '#9ba7b7',
                'url'    => Report::getSearchURL() . '?' . Toolbox::append_params([
                    'criteria' => array_merge($search, [['link' => 'AND', 'field' => 4, 'searchtype' => 'equals', 'value' => $status]]),
                    'reset'    => 'reset',
                ]),
            ];
        }

        return [
            'label' => $params['label'],
            'icon'  => Report::getIcon(),
            'data'  => $data,
        ];
    }

    /**
     * Causes des incidents relevées dans les rapports curatifs validés ou envoyés (plugin Rapport).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function rapportCauses(array $params = []): array
    {
        $params  = self::params($params);
        $table   = self::checkRapportAccess();
        $filters = array_intersect_key($params['apply_filters'], array_flip(self::RAPPORT_FILTERS));

        // JSON_VALID d'abord : un `data` vide ou abîmé ne doit pas faire échouer la requête.
        $cause = "CASE WHEN JSON_VALID(`$table`.`data`) THEN JSON_UNQUOTE(JSON_EXTRACT(`$table`.`data`, '$.cause_category')) END";

        $iterator = DBConnection::getReadConnection()->request(array_merge_recursive(
            [
                'SELECT'  => [new QueryExpression($cause, 'cause'), new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $table,
                'WHERE'   => self::rapportVisibility($table) + [
                    "$table.type"   => Report::TYPE_CURATIF,
                    "$table.status" => [Report::STATUS_VALIDATED, Report::STATUS_SENT],
                ],
                'GROUPBY' => ['cause'],
                'ORDER'   => ['nb DESC'],
            ],
            GlpiProvider::getFiltersCriteria($table, $filters)
        ));

        $data = [];
        foreach ($iterator as $row) {
            $label  = trim((string) ($row['cause'] ?? ''));
            $data[] = [
                'label'  => $label !== '' && $label !== 'null' ? $label : __('Non renseignée', 'advanceddashboard'),
                'number' => (int) $row['nb'],
                'url'    => '',
            ];
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-zoom-question',
            'data'  => $data !== [] ? $data : ['nodata' => true],
        ];
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     *
     * @return array{label: string, apply_filters: array<string, mixed>}
     */
    private static function params(array $params): array
    {
        return [
            'label'         => (string) ($params['label'] ?? ''),
            'apply_filters' => is_array($params['apply_filters'] ?? null) ? $params['apply_filters'] : [],
        ];
    }

    /**
     * Colonnes communes aux classements : en cours, résolus sur la période, durée cumulée, SLA.
     *
     * @internal partagé avec OverviewProvider
     *
     * @return list<QueryExpression>
     */
    public static function rankingAggregates(Period $period): array
    {
        $t      = Ticket::getTable();
        $begin  = DBmysql::quoteValue(Period::sql($period->begin));
        $end    = DBmysql::quoteValue(Period::sql($period->end));
        $open   = implode(', ', array_map('intval', Ticket::getNotSolvedStatusArray()));
        $solved = "`$t`.`solvedate` >= $begin AND `$t`.`solvedate` < $end";

        return [
            new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($open) THEN 1 ELSE 0 END)", 'open'),
            new QueryExpression("SUM(CASE WHEN $solved THEN 1 ELSE 0 END)", 'solved'),
            new QueryExpression("SUM(CASE WHEN $solved THEN `$t`.`solve_delay_stat` ELSE 0 END)", 'solve_sum'),
            new QueryExpression("SUM(CASE WHEN $solved AND `$t`.`time_to_resolve` IS NOT NULL THEN 1 ELSE 0 END)", 'sla_den'),
            new QueryExpression("SUM(CASE WHEN $solved AND `$t`.`time_to_resolve` IS NOT NULL AND `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)", 'sla_num'),
        ];
    }

    /**
     * Tickets utiles aux classements : en cours, résolus sur la période et (clients) créés sur la période.
     *
     * @internal partagé avec OverviewProvider
     *
     * @return array<string, mixed>
     */
    public static function rankingScope(Period $period, bool $with_created): array
    {
        $t     = Ticket::getTable();
        $begin = Period::sql($period->begin);
        $end   = Period::sql($period->end);

        $scope = [
            ["$t.status" => Ticket::getNotSolvedStatusArray()],
            ['AND' => [["$t.solvedate" => ['>=', $begin]], ["$t.solvedate" => ['<', $end]]]],
        ];
        if ($with_created) {
            $scope[] = ['AND' => [["$t.date" => ['>=', $begin]], ["$t.date" => ['<', $end]]]];
        }
        return ['OR' => $scope];
    }

    /**
     * @param array{label: string, apply_filters: array<string, mixed>} $params
     * @param list<array{cells: list<mixed>, url: string, sort: list<int>, id?: int}> $rows
     *
     * @return array<string, mixed>
     */
    private static function ranking(array $params, Period $period, string $icon, string $first_column, array $rows, bool $with_created): array
    {
        usort($rows, static fn(array $a, array $b) => $b['sort'] <=> $a['sort']);

        $columns = [['label' => $first_column, 'type' => 'text']];
        if ($with_created) {
            $columns[] = ['label' => __('Créés', 'advanceddashboard'), 'type' => 'count'];
        }
        $columns[] = ['label' => __('En cours', 'advanceddashboard'), 'type' => 'count'];
        $columns[] = ['label' => __('Résolus', 'advanceddashboard'), 'type' => 'count'];
        $columns[] = [
            'label'  => __('Délai moyen de résolution', 'advanceddashboard'),
            'type'   => Metrics::KIND_DURATION,
            'better' => 'down',
            'target' => Config::getTarget('target_mttr') * HOUR_TIMESTAMP,
        ];
        $columns[] = [
            'label'  => __('SLA de résolution', 'advanceddashboard'),
            'type'   => Metrics::KIND_PERCENT,
            'better' => 'up',
            'target' => Config::getTarget('target_sla_ttr'),
        ];

        return [
            'label'        => $params['label'],
            'icon'         => $icon,
            'period_label' => $period->label(),
            'data'         => [
                'columns' => $columns,
                'rows'    => array_map(static fn(array $row) => ['cells' => $row['cells'], 'url' => $row['url'], 'id' => $row['id'] ?? null], $rows),
            ],
        ];
    }

    private static function ratio(float $num, float $den): ?float
    {
        return $den > 0 ? $num / $den : null;
    }

    private static function percent(float $num, float $den): ?float
    {
        return $den > 0 ? round(100 * $num / $den, 1) : null;
    }

    /**
     * @param array<string, mixed> $apply_filters
     */
    private static function kpiUrl(string $metric, Period $period, array $apply_filters): string
    {
        $begin = Period::sql($period->begin);
        $end   = Period::sql($period->end);

        $criteria = match ($metric) {
            'backlog'                         => [self::notOldCriteria()],
            'created', 'sla_tto', 'mtta'      => [
                self::searchCriterion(self::SEARCH_OPENING_DATE, 'morethan', $begin),
                self::searchCriterion(self::SEARCH_OPENING_DATE, 'lessthan', $end),
            ],
            'solved', 'sla_ttr', 'mttr', 'direct' => [
                self::searchCriterion(self::SEARCH_SOLVE_DATE, 'morethan', $begin),
                self::searchCriterion(self::SEARCH_SOLVE_DATE, 'lessthan', $end),
            ],
            default => null,
        };

        return $criteria === null ? '' : self::ticketSearchUrl($criteria, $apply_filters);
    }

    /** @return array<string, mixed> */
    private static function notOldCriteria(): array
    {
        return self::searchCriterion(self::SEARCH_STATUS, 'equals', 'notold');
    }

    /** @return array<string, mixed> */
    private static function searchCriterion(int $field, string $searchtype, int|string $value): array
    {
        return ['link' => 'AND', 'field' => $field, 'searchtype' => $searchtype, 'value' => $value];
    }

    /**
     * Lien vers la recherche des tickets, filtres du tableau de bord compris
     * (sauf la date de création, remplacée par la période de l'indicateur).
     *
     * @param list<array<string, mixed>> $criteria
     * @param array<string, mixed>       $apply_filters
     */
    private static function ticketSearchUrl(array $criteria, array $apply_filters): string
    {
        unset($apply_filters['dates']);
        $filters = GlpiProvider::getSearchFiltersCriteria(Ticket::getTable(), $apply_filters)['criteria'] ?? [];

        return Ticket::getSearchURL() . '?' . Toolbox::append_params([
            'criteria' => array_merge($filters, $criteria),
            'reset'    => 'reset',
        ]);
    }

    /** @return string table des rapports */
    private static function checkRapportAccess(): string
    {
        if (!Plugin::isPluginActive('rapport') || !class_exists(Report::class)) {
            throw new AccessDeniedHttpException();
        }
        if (!Session::haveRight(Report::$rightname, READ)) {
            throw new AccessDeniedHttpException();
        }
        return Report::getTable();
    }

    /**
     * Mêmes règles que la liste des rapports : entités actives, et seulement les
     * rapports envoyés pour qui n'est pas de l'équipe (clients).
     *
     * @return array<mixed>
     */
    private static function rapportVisibility(string $table): array
    {
        $where = getEntitiesRestrictCriteria($table, '', '', true);
        if (!Report::isTeamMember()) {
            $where["$table.status"] = Report::CLIENT_VISIBLE_STATUSES;
        }
        return $where;
    }
}
