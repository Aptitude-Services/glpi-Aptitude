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
use CommonITILValidation;
use DBConnection;
use DBmysql;
use Glpi\Dashboard\Provider as GlpiProvider;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Exception\Http\AccessDeniedHttpException;
use ITILSolution;
use Session;
use Ticket;
use Ticket_User;

/**
 * Calcul des indicateurs de pilotage.
 *
 * Chaque indicateur est calculé en une requête sur la période et la période
 * précédente, découpées chacune en 6 tranches (courbe de tendance de 12 points).
 * Le périmètre des tickets est celui que l'utilisateur voit : entités actives,
 * droits de son profil sur les tickets et filtres du tableau de bord.
 */
final class Metrics
{
    public const KIND_PERCENT  = 'percent';
    public const KIND_DURATION = 'duration';
    public const KIND_COUNT    = 'count';

    /** Nombre de tranches par période (la courbe en affiche le double). */
    public const SLICES = 6;

    /**
     * Indicateurs disponibles.
     *
     * @return array<string, array{label: string, description: string, kind: string, better: ?string, target: ?string, icon: string}>
     */
    public static function getDefinitions(): array
    {
        return [
            'created' => [
                'label'       => __('Tickets créés', 'advanceddashboard'),
                'description' => __('Tickets ouverts sur la période.', 'advanceddashboard'),
                'kind'        => self::KIND_COUNT,
                'better'      => null,
                'target'      => null,
                'icon'        => 'ti ti-circle-plus',
            ],
            'solved' => [
                'label'       => __('Tickets résolus', 'advanceddashboard'),
                'description' => __('Tickets dont la date de résolution tombe dans la période.', 'advanceddashboard'),
                'kind'        => self::KIND_COUNT,
                'better'      => 'up',
                'target'      => null,
                'icon'        => 'ti ti-circle-check',
            ],
            'backlog' => [
                'label'       => __('Tickets en cours (backlog)', 'advanceddashboard'),
                'description' => __('Tickets ni résolus ni clos à la fin de la période, comparés à la fin de la période précédente.', 'advanceddashboard'),
                'kind'        => self::KIND_COUNT,
                'better'      => 'down',
                'target'      => null,
                'icon'        => 'ti ti-stack-2',
            ],
            'sla_ttr' => [
                'label'       => __('Respect du SLA de résolution', 'advanceddashboard'),
                'description' => __('Part des tickets résolus sur la période, avec une échéance de résolution, résolus avant cette échéance.', 'advanceddashboard'),
                'kind'        => self::KIND_PERCENT,
                'better'      => 'up',
                'target'      => 'target_sla_ttr',
                'icon'        => 'ti ti-clock-check',
            ],
            'sla_tto' => [
                'label'       => __('Respect du SLA de prise en charge', 'advanceddashboard'),
                'description' => __('Part des tickets créés sur la période, avec une échéance de prise en charge, pris en charge avant cette échéance (les tickets dont l\'échéance n\'est pas encore passée sont ignorés).', 'advanceddashboard'),
                'kind'        => self::KIND_PERCENT,
                'better'      => 'up',
                'target'      => 'target_sla_tto',
                'icon'        => 'ti ti-user-check',
            ],
            'mtta' => [
                'label'       => __('Délai moyen de prise en charge', 'advanceddashboard'),
                'description' => __('Moyenne du délai de prise en charge des tickets créés sur la période et déjà pris en charge (heures ouvrées si un calendrier est défini).', 'advanceddashboard'),
                'kind'        => self::KIND_DURATION,
                'better'      => 'down',
                'target'      => 'target_mtta',
                'icon'        => 'ti ti-hourglass-low',
            ],
            'mttr' => [
                'label'       => __('Délai moyen de résolution', 'advanceddashboard'),
                'description' => __('Moyenne du délai de résolution des tickets résolus sur la période, hors temps en attente (heures ouvrées si un calendrier est défini).', 'advanceddashboard'),
                'kind'        => self::KIND_DURATION,
                'better'      => 'down',
                'target'      => 'target_mttr',
                'icon'        => 'ti ti-hourglass-high',
            ],
            'reopen' => [
                'label'       => __('Taux de réouverture', 'advanceddashboard'),
                'description' => __('Part des solutions proposées sur la période qui ont été refusées (ticket rouvert).', 'advanceddashboard'),
                'kind'        => self::KIND_PERCENT,
                'better'      => 'down',
                'target'      => 'target_reopen',
                'icon'        => 'ti ti-refresh-alert',
            ],
            'direct' => [
                'label'       => __('Résolution directe', 'advanceddashboard'),
                'description' => __('Part des tickets résolus sur la période par un seul technicien, sans mise en attente et sans solution refusée.', 'advanceddashboard'),
                'kind'        => self::KIND_PERCENT,
                'better'      => 'up',
                'target'      => 'target_direct',
                'icon'        => 'ti ti-target-arrow',
            ],
        ];
    }

    /**
     * Calcule un indicateur.
     *
     * @param array<string, mixed> $apply_filters valeurs des filtres du tableau de bord
     *
     * @return array{current: ?float, previous: ?float, spark: list<?float>, sample: int, period: Period}
     */
    public static function compute(string $metric, array $apply_filters): array
    {
        $period = Period::fromFilters($apply_filters);

        if ($metric === 'backlog') {
            return self::computeBacklog($period, $apply_filters);
        }

        $t   = Ticket::getTable();
        $ref = self::visibleTicketsCriteria($apply_filters);

        $done     = CommonITILValidation::REFUSED;
        $assign   = CommonITILActor::ASSIGN;
        $s_table  = ITILSolution::getTable();
        $tu_table = Ticket_User::getTable();

        $from      = $t;
        $where     = ["$t.id" => $ref];
        $percent   = false;
        $den       = 'COUNT(*)';
        switch ($metric) {
            case 'created':
                $date = "$t.date";
                $num  = 'COUNT(*)';
                $den  = null;
                break;

            case 'solved':
                $date = "$t.solvedate";
                $num  = 'COUNT(*)';
                $den  = null;
                break;

            case 'sla_ttr':
                $date    = "$t.solvedate";
                $where[] = ['NOT' => ["$t.time_to_resolve" => null]];
                $num     = "SUM(CASE WHEN `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)";
                $percent = true;
                break;

            case 'sla_tto':
                $date    = "$t.date";
                $where[] = ['NOT' => ["$t.time_to_own" => null]];
                // Échéance pas encore passée et pas encore pris en charge : on ne sait pas encore.
                $where[] = [
                    'OR' => [
                        ['NOT' => ["$t.takeintoaccountdate" => null]],
                        ["$t.time_to_own" => ['<', Period::sql(new \DateTimeImmutable())]],
                    ],
                ];
                $num     = "SUM(CASE WHEN `$t`.`takeintoaccountdate` IS NOT NULL AND `$t`.`takeintoaccountdate` <= `$t`.`time_to_own` THEN 1 ELSE 0 END)";
                $percent = true;
                break;

            case 'mtta':
                $date    = "$t.date";
                $where[] = ['NOT' => ["$t.takeintoaccountdate" => null]];
                $num     = "SUM(`$t`.`takeintoaccount_delay_stat`)";
                break;

            case 'mttr':
                $date = "$t.solvedate";
                $num  = "SUM(`$t`.`solve_delay_stat`)";
                break;

            case 'reopen':
                $from    = $s_table;
                $date    = "$s_table.date_creation";
                $where   = [
                    "$s_table.itemtype" => Ticket::class,
                    "$s_table.items_id" => $ref,
                ];
                $num     = "SUM(CASE WHEN `$s_table`.`status` = $done THEN 1 ELSE 0 END)";
                $percent = true;
                break;

            case 'direct':
                $date    = "$t.solvedate";
                $num     = "SUM(CASE WHEN `$t`.`waiting_duration` = 0"
                    . " AND (SELECT COUNT(*) FROM `$tu_table` AS `adv_tu` WHERE `adv_tu`.`tickets_id` = `$t`.`id` AND `adv_tu`.`type` = $assign) = 1"
                    . " AND NOT EXISTS (SELECT 1 FROM `$s_table` AS `adv_s` WHERE `adv_s`.`itemtype` = " . DBmysql::quoteValue(Ticket::class)
                    . " AND `adv_s`.`items_id` = `$t`.`id` AND `adv_s`.`status` = $done)"
                    . " THEN 1 ELSE 0 END)";
                $percent = true;
                break;

            default:
                throw new \InvalidArgumentException("Unknown metric $metric");
        }

        $rows = self::bucketed($from, $date, $num, $den, $where, $period);

        $value = static function (array $buckets) use ($den, $percent): ?float {
            $n = 0.0;
            $d = 0.0;
            foreach ($buckets as $bucket) {
                $n += $bucket['num'];
                $d += $bucket['den'];
            }
            if ($den === null) {
                return $n;
            }
            if ($d <= 0) {
                return null;
            }
            return $percent ? round(100 * $n / $d, 1) : $n / $d;
        };

        $spark = [];
        for ($i = 0; $i < 2 * self::SLICES; $i++) {
            $spark[] = $value(isset($rows[$i]) ? [$rows[$i]] : [['num' => 0, 'den' => 0]]);
        }
        $previous = array_filter($rows, static fn($k) => $k < self::SLICES, ARRAY_FILTER_USE_KEY);
        $current  = array_filter($rows, static fn($k) => $k >= self::SLICES, ARRAY_FILTER_USE_KEY);

        return [
            'current'  => $value($current),
            'previous' => $value($previous),
            'spark'    => $spark,
            'sample'   => (int) array_sum(array_column($current, $den === null ? 'num' : 'den')),
            'period'   => $period,
        ];
    }

    /**
     * Tickets en cours à 12 instants : la fin de chaque tranche, la dernière étant
     * la fin de la période (ou maintenant si elle n'est pas terminée).
     *
     * Un ticket est « en cours » à l'instant T s'il a été créé avant T et n'était
     * ni résolu ni clos à T. Un ticket rouvert perd sa date de résolution : il est
     * alors compté comme en cours depuis sa création (approximation documentée).
     *
     * @param array<string, mixed> $apply_filters
     *
     * @return array{current: ?float, previous: ?float, spark: list<?float>, sample: int, period: Period}
     */
    private static function computeBacklog(Period $period, array $apply_filters): array
    {
        $t   = Ticket::getTable();
        $now = new \DateTimeImmutable();

        $checkpoints = [];
        for ($i = 1; $i <= self::SLICES; $i++) {
            $checkpoints[] = $period->previousBegin->modify('+' . (int) round($i * $period->previousLengthSeconds() / self::SLICES) . ' seconds');
        }
        for ($i = 1; $i <= self::SLICES; $i++) {
            $checkpoints[] = $period->begin->modify('+' . (int) round($i * $period->lengthSeconds() / self::SLICES) . ' seconds');
        }
        // Instants à venir : l'état ne peut pas encore être connu.
        $select = [];
        foreach ($checkpoints as $k => $checkpoint) {
            if ($checkpoint > $now) {
                $checkpoint = $now;
            }
            $q = DBmysql::quoteValue(Period::sql($checkpoint));
            $select[] = new QueryExpression(
                "SUM(CASE WHEN `$t`.`date` < $q"
                . " AND (`$t`.`solvedate` IS NULL OR `$t`.`solvedate` >= $q)"
                . " AND (`$t`.`closedate` IS NULL OR `$t`.`closedate` >= $q)"
                . " THEN 1 ELSE 0 END)",
                "c$k"
            );
        }

        $end = Period::sql($period->snapshotEnd());
        $row = DBConnection::getReadConnection()->request([
            'SELECT' => $select,
            'FROM'   => $t,
            'WHERE'  => [
                "$t.id"   => self::visibleTicketsCriteria($apply_filters),
                "$t.date" => ['<', $end],
                ['OR' => [
                    ["$t.solvedate" => null],
                    ["$t.solvedate" => ['>=', Period::sql($period->previousBegin)]],
                ]],
                ['OR' => [
                    ["$t.closedate" => null],
                    ["$t.closedate" => ['>=', Period::sql($period->previousBegin)]],
                ]],
            ],
        ])->current() ?? [];

        $spark = [];
        foreach (array_keys($checkpoints) as $k) {
            $spark[] = (float) ($row["c$k"] ?? 0);
        }

        return [
            'current'  => $spark[2 * self::SLICES - 1],
            'previous' => $spark[self::SLICES - 1],
            'spark'    => $spark,
            'sample'   => (int) $spark[2 * self::SLICES - 1],
            'period'   => $period,
        ];
    }

    /**
     * Agrège numérateur et dénominateur par tranche sur [début précédent ; fin[.
     * Tranches 0 à 5 : période précédente ; 6 à 11 : période analysée.
     *
     * @param array<mixed> $where
     *
     * @return array<int, array{num: float, den: float}>
     */
    private static function bucketed(string $from, string $date, string $num, ?string $den, array $where, Period $period): array
    {
        [$table, $field] = explode('.', $date, 2);
        $col   = "`$table`.`$field`";
        $begin = DBmysql::quoteValue(Period::sql($period->begin));
        $prev  = DBmysql::quoteValue(Period::sql($period->previousBegin));
        $slices = self::SLICES;
        $bucket = "CASE WHEN $col >= $begin"
            . " THEN $slices + LEAST($slices - 1, FLOOR(TIMESTAMPDIFF(SECOND, $begin, $col) * $slices / {$period->lengthSeconds()}))"
            . " ELSE LEAST($slices - 1, FLOOR(TIMESTAMPDIFF(SECOND, $prev, $col) * $slices / {$period->previousLengthSeconds()}))"
            . " END";

        $where[] = [$date => ['>=', Period::sql($period->previousBegin)]];
        $where[] = [$date => ['<', Period::sql($period->end)]];

        $iterator = DBConnection::getReadConnection()->request([
            'SELECT'  => [
                new QueryExpression($bucket, 'bucket'),
                new QueryExpression($num, 'num'),
                new QueryExpression($den ?? '0', 'den'),
            ],
            'FROM'    => $from,
            'WHERE'   => $where,
            'GROUPBY' => ['bucket'],
        ]);

        $rows = [];
        foreach ($iterator as $row) {
            $rows[(int) $row['bucket']] = [
                'num' => (float) $row['num'],
                'den' => (float) $row['den'],
            ];
        }
        return $rows;
    }

    /**
     * Sous-requête des tickets visibles par l'utilisateur, filtres du tableau de bord appliqués
     * (sauf la date de création, qui définit la période de chaque indicateur).
     *
     * Utilisée en « id IN (...) » : les jointures des droits et des filtres ne
     * dupliquent pas les lignes des agrégats.
     *
     * @param array<string, mixed> $apply_filters
     */
    public static function visibleTicketsCriteria(array $apply_filters): QuerySubQuery
    {
        self::checkTicketAccess();

        $t = Ticket::getTable();
        unset($apply_filters['dates']);

        return new QuerySubQuery(array_merge_recursive(
            [
                'SELECT' => ["$t.id"],
                'FROM'   => $t,
                'WHERE'  => ["$t.is_deleted" => 0] + getEntitiesRestrictCriteria($t),
            ],
            Ticket::getCriteriaFromProfile(),
            GlpiProvider::getFiltersCriteria($t, $apply_filters)
        ));
    }

    /**
     * Les droits du profil ne restreignent rien s'il n'a aucun droit de lecture
     * ciblé : sans « Voir tous », on refuse plutôt que de tout montrer.
     */
    public static function checkTicketAccess(): void
    {
        if (!Ticket::canView()) {
            throw new AccessDeniedHttpException();
        }
        if (Ticket::getCriteriaFromProfile() === [] && !Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
            throw new AccessDeniedHttpException();
        }
    }
}
