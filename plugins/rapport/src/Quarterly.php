<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonITILObject;
use ITILCategory;
use Ticket;

/**
 * Calculs du rapport trimestriel.
 *
 * Base : les rapports curatifs et préventifs VALIDÉS ou ENVOYÉS du contrat (et du
 * client final s'il y en a un) dont la date tombe dans le trimestre — date
 * d'ouverture du ticket pour un curatif, date de début de visite pour un préventif.
 * Seuls les tickets des rapports curatifs sont comptés.
 *
 * Règle de fusion : une valeur saisie par le rédacteur (non vide) remplace la
 * valeur calculée (appréciation, disponibilité, objectifs).
 */
class Quarterly
{
    public const DEFAULT_AVAILABILITY_TARGET = 99.9;
    public const DEFAULT_ONTIME_TARGET       = 95.0;

    private const TOP_EQUIPMENTS = 6;

    /**
     * Indicateurs calculés + saisies du rédacteur.
     *
     * @param array<string, mixed> $input données saisies (data du trimestriel)
     * @return array<string, mixed>
     */
    public static function compute(int $contracts_id, int $client, string $begin, string $end, array $input = []): array
    {
        $months = self::months($begin, $end);
        $stats  = [
            'period'          => ['begin' => $begin, 'end' => $end, 'months' => $months],
            'tickets'         => [
                'total' => 0, 'resolved' => 0, 'new' => 0, 'in_progress' => 0,
                'waiting_client' => 0, 'waiting_prereq' => 0,
                'by_month' => array_fill_keys(array_keys($months), ['opened' => 0, 'resolved' => 0]),
            ],
            'by_priority'     => [],
            'sla'             => ['tto_ok' => 0, 'tto_total' => 0, 'ttr_ok' => 0, 'ttr_total' => 0],
            'downtime'        => ['minutes' => 0, 'by_month' => array_fill_keys(array_keys($months), 0)],
            'curatifs'        => [],
            'visits'          => [],
            'preventive'      => ['planned' => 0, 'done' => 0, 'controls' => 0, 'compliant' => 0, 'anomalies' => 0, 'health' => []],
            'equipments'      => [],
            'causes'          => [],
            'categories'      => [],
            'recurrent'       => [],
            'overruns'        => [],
            'done_actions'    => [],
            'done_counters'   => ['operations' => 0, 'fixes' => 0],
            'pending_actions' => [],
            'recommendations' => [],
            'matrix'          => [],
            'action_plan'     => [],
            'nonconform'      => [],
        ];

        $priority_acc = [];
        $cause_tickets = [];

        foreach (self::sourceReports($contracts_id, $client, $begin, $end) as $source) {
            if ($source->fields['type'] === Report::TYPE_CURATIF) {
                self::addCuratif($stats, $source, $priority_acc, $cause_tickets);
            } else {
                self::addPreventif($stats, $source);
            }
        }

        // Moyennes par priorité.
        ksort($priority_acc);
        foreach ($priority_acc as $priority => $acc) {
            $stats['by_priority'][] = [
                'priority'      => $priority,
                'label'         => Ticket::getPriorityName($priority),
                'count'         => $acc['count'],
                'resolved'      => $acc['resolved'],
                'tto_target_h'  => self::avg($acc['tto_allowed']),
                'tto_actual_h'  => self::avg($acc['tto_elapsed']),
                'tto_ok'        => $acc['tto_ok'],
                'tto_total'     => count($acc['tto_elapsed']),
                'ttr_target_h'  => self::avg($acc['ttr_allowed']),
                'ttr_actual_h'  => self::avg($acc['ttr_elapsed']),
                'ttr_ok'        => $acc['ttr_ok'],
                'ttr_total'     => count($acc['ttr_elapsed']),
            ];
        }

        // Analyse des incidents.
        arsort($stats['equipments']);
        $stats['equipments'] = array_slice($stats['equipments'], 0, self::TOP_EQUIPMENTS, true);
        arsort($stats['causes']);
        arsort($stats['categories']);
        foreach ($cause_tickets as $cause => $refs) {
            if (count($refs) >= 2) {
                $stats['recurrent'][] = ['cause' => $cause, 'count' => count($refs), 'tickets' => $refs];
            }
        }

        // Taux dans les délais.
        $sla = $stats['sla'];
        $stats['rates'] = [
            'tto' => $sla['tto_total'] > 0 ? round(100 * $sla['tto_ok'] / $sla['tto_total'], 1) : null,
            'ttr' => $sla['ttr_total'] > 0 ? round(100 * $sla['ttr_ok'] / $sla['ttr_total'], 1) : null,
        ];

        // Disponibilité : 100 − (interruptions ÷ minutes de la période en 24x7).
        $period_minutes = max(1, (int) round((strtotime($end) + 1 - strtotime($begin)) / 60));
        $computed       = round(100 * (1 - $stats['downtime']['minutes'] / $period_minutes), 3);
        $by_month       = [];
        foreach ($months as $ym => $label) {
            $month_minutes = (int) date('t', (int) strtotime($ym . '-01')) * 1440;
            $by_month[$ym] = round(100 * (1 - $stats['downtime']['by_month'][$ym] / $month_minutes), 3);
        }

        // Préventif : visites prévues selon la périodicité de la dernière visite.
        $periodicity = '';
        foreach ($stats['visits'] as $visit) {
            $periodicity = $visit['periodicity'] ?: $periodicity;
        }
        $expected = match ($periodicity) {
            'monthly'   => 3,
            'quarterly' => 1,
            default     => 0,
        };
        $stats['preventive']['planned'] = max($expected, $stats['preventive']['done']);

        // Matrice impact / effort : priorité haute → impact élevé.
        foreach ($stats['recommendations'] as $reco) {
            $impact = match ($reco['priority']) {
                'high'  => 'high',
                'low'   => 'low',
                default => 'medium',
            };
            $effort = $reco['effort'] ?: 'medium';
            $stats['matrix'][$impact][$effort][] = $reco['recommendation'];
        }

        // Plan d'action : recommandations (« À planifier ») + actions de suivi (« En cours »).
        foreach ($stats['recommendations'] as $reco) {
            $stats['action_plan'][] = [
                'action' => $reco['recommendation'], 'owner' => $reco['owner'], 'due' => $reco['due'],
                'status' => __('À planifier', 'rapport'), 'source' => $reco['source'], 'priority' => $reco['priority'],
            ];
        }
        foreach ($stats['pending_actions'] as $action) {
            if ($action['kind'] === 'followup') {
                $stats['action_plan'][] = [
                    'action' => $action['action'], 'owner' => $action['owner'], 'due' => $action['due'],
                    'status' => __('En cours', 'rapport'), 'source' => $action['source'], 'priority' => 'medium',
                ];
            }
        }
        usort($stats['action_plan'], static fn($a, $b) => [self::priorityRank($a['priority']), $a['due'] ?: '9999'] <=> [self::priorityRank($b['priority']), $b['due'] ?: '9999']);

        // Saisies du rédacteur (fusion) et objectifs.
        $targets = [
            'availability' => self::decimal($input['availability_target'] ?? null) ?? self::DEFAULT_AVAILABILITY_TARGET,
            'ontime'       => self::decimal($input['ontime_target'] ?? null) ?? self::DEFAULT_ONTIME_TARGET,
        ];
        $manual_availability  = self::decimal($input['availability'] ?? null);
        $stats['targets']      = $targets;
        $stats['availability'] = [
            'computed' => $computed,
            'global'   => $manual_availability ?? $computed,
            'manual'   => $manual_availability !== null,
            'by_month' => $by_month,
        ];

        // Faits marquants et points d'attention.
        $stats['highlights'] = self::highlights($stats);
        $stats['attention']  = self::attention($stats);

        $proposed                = self::proposedAssessment($stats);
        $stats['assessment']     = trim((string) ($input['assessment'] ?? '')) !== '' ? trim((string) $input['assessment']) : $proposed;
        $stats['assessment_auto'] = trim((string) ($input['assessment'] ?? '')) === '';
        $stats['proposed_assessment'] = $proposed;
        $stats['comex_decisions'] = array_values(array_filter(array_map(
            static fn($r) => trim((string) ($r['decision'] ?? '')),
            is_array($input['comex_decisions'] ?? null) ? $input['comex_decisions'] : []
        )));
        $stats['next_meeting'] = (string) ($input['next_meeting'] ?? '');

        return $stats;
    }

    /**
     * Rapports pris en compte.
     *
     * @return list<Report>
     */
    public static function sourceReports(int $contracts_id, int $client, string $begin, string $end): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = [
            'type'         => [Report::TYPE_CURATIF, Report::TYPE_PREVENTIF],
            'contracts_id' => $contracts_id,
            'status'       => [Report::STATUS_VALIDATED, Report::STATUS_SENT],
            ['date_begin' => ['>=', $begin]],
            ['date_begin' => ['<=', $end]],
        ];
        if ($client > 0) {
            $where['entities_id_client'] = $client;
        }

        $reports = [];
        foreach ($DB->request(['FROM' => Report::getTable(), 'WHERE' => $where, 'ORDER' => ['date_begin ASC', 'id ASC']]) as $row) {
            $report         = new Report();
            $report->fields = $row;
            $reports[]      = $report;
        }
        return $reports;
    }

    /**
     * @param array<string, mixed>              $stats
     * @param array<int, array<string, mixed>>  $priority_acc
     * @param array<string, list<string>>       $cause_tickets
     */
    private static function addCuratif(array &$stats, Report $report, array &$priority_acc, array &$cause_tickets): void
    {
        $data     = $report->getData();
        $snapshot = $report->getSnapshot();
        $ticket   = $snapshot['ticket'] ?? [];
        $ref      = (string) $report->fields['reference'];
        $open     = (string) ($ticket['date'] ?? $report->fields['date_begin']);
        $ym       = substr($open, 0, 7);

        // Statut actuel du ticket (le figé du curatif date de sa validation).
        $live   = new Ticket();
        $status = $live->getFromDB((int) $report->fields['tickets_id']) ? (int) $live->fields['status'] : (int) ($ticket['status'] ?? 0);
        $solved = $live->isNewItem() ? (string) ($ticket['solvedate'] ?? '') : (string) ($live->fields['solvedate'] ?? '');

        $stats['tickets']['total']++;
        switch ($status) {
            case CommonITILObject::SOLVED:
            case CommonITILObject::CLOSED:
                $stats['tickets']['resolved']++;
                break;
            case CommonITILObject::INCOMING:
                $stats['tickets']['new']++;
                break;
            case CommonITILObject::WAITING:
                $stats['tickets'][self::waitingKind((int) $report->fields['tickets_id'])]++;
                break;
            default:
                $stats['tickets']['in_progress']++;
        }
        if (isset($stats['tickets']['by_month'][$ym])) {
            $stats['tickets']['by_month'][$ym]['opened']++;
        }
        $solved_ym = substr($solved, 0, 7);
        if ($solved !== '' && isset($stats['tickets']['by_month'][$solved_ym])) {
            $stats['tickets']['by_month'][$solved_ym]['resolved']++;
        }

        // SLA par priorité.
        $priority = (int) ($ticket['priority'] ?? 3);
        $priority_acc[$priority] ??= ['count' => 0, 'resolved' => 0, 'tto_allowed' => [], 'tto_elapsed' => [], 'tto_ok' => 0, 'ttr_allowed' => [], 'ttr_elapsed' => [], 'ttr_ok' => 0];
        $priority_acc[$priority]['count']++;
        if (in_array($status, [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
            $priority_acc[$priority]['resolved']++;
        }
        // Le ticket a pu être résolu après la validation de son curatif, donc en retard.
        $sla = (array) ($snapshot['sla'] ?? []);
        if (!$live->isNewItem()) {
            $sla = Builder::currentSla($sla, $live);
        }
        $tto = $sla['tto'] ?? null;
        $ttr = $sla['ttr'] ?? null;
        foreach (['tto' => $tto, 'ttr' => $ttr] as $kind => $part) {
            if (!is_array($part) || $part['respected'] === null) {
                continue;
            }
            $priority_acc[$priority][$kind . '_allowed'][] = (float) $part['allowed_h'];
            $priority_acc[$priority][$kind . '_elapsed'][] = (float) $part['elapsed_h'];
            $priority_acc[$priority][$kind . '_ok']        += (int) $part['respected'];
            $stats['sla'][$kind . '_total']++;
            $stats['sla'][$kind . '_ok'] += (int) $part['respected'];
        }
        if ((is_array($tto) && $tto['respected'] === 0) || (is_array($ttr) && $ttr['respected'] === 0)) {
            $stats['overruns'][] = [
                'reference' => $ref,
                'ticket'    => (int) $report->fields['tickets_id'],
                'title'     => (string) $report->fields['name'],
                'priority'  => Ticket::getPriorityName($priority),
                'tto'       => $tto,
                'ttr'       => $ttr,
            ];
        }

        // Disponibilité.
        $minutes = Builder::parseDuration($data['interruption'] ?? '');
        $stats['downtime']['minutes'] += $minutes;
        if (isset($stats['downtime']['by_month'][$ym])) {
            $stats['downtime']['by_month'][$ym] += $minutes;
        }

        // Équipements et causes.
        $equipments = array_filter(array_map('trim', explode(',', (string) ($data['equipment'] ?? ''))));
        if ($equipments === []) {
            $equipments = $snapshot['items'] ?? [];
        }
        foreach (array_unique($equipments) as $equipment) {
            $stats['equipments'][$equipment] = ($stats['equipments'][$equipment] ?? 0) + 1;
        }
        // Catégorie ITIL du ticket (lue sur le ticket : les curatifs figés avant la v2.1 ne l'ont pas).
        $category = new ITILCategory();
        $category = !$live->isNewItem() && $category->getFromDB((int) ($live->fields['itilcategories_id'] ?? 0))
            ? (string) $category->fields['name']
            : __('Non catégorisé', 'rapport');
        $stats['categories'][$category] = ($stats['categories'][$category] ?? 0) + 1;

        $cause = (string) ($data['cause_category'] ?? '') ?: __('Non renseignée', 'rapport');
        $stats['causes'][$cause] = ($stats['causes'][$cause] ?? 0) + 1;
        $cause_tickets[$cause][] = $ref;

        // Actions réalisées / en attente.
        if (($data['fix_state'] ?? '') === 'applied') {
            $stats['done_counters']['fixes']++;
            $stats['done_actions'][] = [
                'date'   => substr((string) ($ticket['solvedate'] ?? $open), 0, 10),
                'action' => trim((string) ($data['fix'] ?? '')) ?: __('Correction définitive appliquée', 'rapport'),
                'source' => $ref,
                'kind'   => 'fix',
            ];
        }
        foreach ((array) ($data['followups'] ?? []) as $followup) {
            $stats['pending_actions'][] = [
                'action' => (string) ($followup['action'] ?? ''),
                'owner'  => (string) ($followup['owner'] ?? ''),
                'due'    => (string) ($followup['due'] ?? ''),
                'source' => $ref,
                'kind'   => 'followup',
            ];
        }

        $stats['curatifs'][] = [
            'reference'    => $ref,
            'ticket'       => (int) $report->fields['tickets_id'],
            'title'        => (string) $report->fields['name'],
            'date'         => $open,
            'priority'     => Ticket::getPriorityName($priority),
            'status'       => Ticket::getStatus($status),
            'cause'        => $cause,
            'interruption' => $minutes,
            'tto'          => is_array($tto) ? $tto['respected'] : null,
            'ttr'          => is_array($ttr) ? $ttr['respected'] : null,
        ];
    }

    /** @param array<string, mixed> $stats */
    private static function addPreventif(array &$stats, Report $report): void
    {
        $data = $report->getData();
        $ref  = (string) $report->fields['reference'];
        $date = (string) ($data['start'] ?? $report->fields['date_begin']);

        $stats['preventive']['done']++;

        // Site de chaque équipement de la visite.
        $sites = [];
        foreach ((array) ($data['equipments'] ?? []) as $equipment) {
            $name = trim((string) ($equipment['name'] ?? ''));
            if ($name !== '') {
                $sites[$name] = trim((string) ($equipment['location'] ?? '')) ?: __('Site principal', 'rapport');
            }
        }
        $all_sites = array_values(array_unique($sites)) ?: [__('Site principal', 'rapport')];

        // Contrôles : comptage et santé du parc par site (la visite la plus récente l'emporte).
        $health = [];
        foreach ((array) ($data['controls'] ?? []) as $control) {
            $result = (string) ($control['result'] ?? '');
            $stats['preventive']['controls']++;
            if ($result === 'ok') {
                $stats['preventive']['compliant']++;
            }
            if (in_array($result, ['watch', 'ko'], true)) {
                $stats['preventive']['anomalies']++;
            }
            if ($result === 'ko') {
                $stats['nonconform'][] = [
                    'reference' => $ref,
                    'control'   => (string) ($control['control'] ?? ''),
                    'equipment' => (string) ($control['equipment'] ?? ''),
                    'comment'   => (string) ($control['comment'] ?? ''),
                ];
            }
            $category  = (string) ($control['category'] ?? '');
            $equipment = trim((string) ($control['equipment'] ?? ''));
            $targets   = $equipment !== '' && isset($sites[$equipment]) ? [$sites[$equipment]] : $all_sites;
            foreach ($targets as $site) {
                $current = $health[$site][$category] ?? 'na';
                $state   = match ($result) {
                    'watch', 'ko' => 'warn',
                    'ok'          => 'ok',
                    default       => 'na',
                };
                // « Attention » l'emporte sur « OK », qui l'emporte sur « N/A ».
                $rank = ['na' => 0, 'ok' => 1, 'warn' => 2];
                $health[$site][$category] = $rank[$state] > $rank[$current] ? $state : $current;
            }
        }
        foreach ($health as $site => $categories) {
            $stats['preventive']['health'][$site] = $categories + array_fill_keys(Schema::CONTROL_CATEGORIES, 'na');
        }

        foreach ((array) ($data['operations'] ?? []) as $operation) {
            $stats['done_counters']['operations']++;
            $stats['done_actions'][] = [
                'date'   => substr($date, 0, 10),
                'action' => trim((string) ($operation['operation'] ?? '') . (($operation['equipment'] ?? '') !== '' ? ' (' . $operation['equipment'] . ')' : '')),
                'source' => $ref,
                'kind'   => 'operation',
            ];
        }
        foreach ((array) ($data['recommendations'] ?? []) as $reco) {
            $entry = [
                'recommendation' => (string) ($reco['recommendation'] ?? ''),
                'priority'       => (string) ($reco['priority'] ?? '') ?: 'medium',
                'effort'         => (string) ($reco['effort'] ?? ''),
                'owner'          => (string) ($reco['owner'] ?? ''),
                'due'            => (string) ($reco['due'] ?? ''),
                'ticket'         => (string) ($reco['ticket'] ?? ''),
                'source'         => $ref,
            ];
            $stats['recommendations'][] = $entry;
            $stats['pending_actions'][] = [
                'action' => $entry['recommendation'], 'owner' => $entry['owner'], 'due' => $entry['due'],
                'source' => $ref, 'kind' => 'recommendation',
            ];
        }

        $stats['visits'][] = [
            'reference'   => $ref,
            'date'        => $date,
            'periodicity' => (string) ($data['periodicity'] ?? ''),
            'controls'    => count((array) ($data['controls'] ?? [])),
            'anomalies'   => count(array_filter((array) ($data['controls'] ?? []), static fn($c) => in_array($c['result'] ?? '', ['watch', 'ko'], true))),
        ];
    }

    /** Attente client ou attente de prérequis, d'après le motif d'attente du ticket. */
    private static function waitingKind(int $tickets_id): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT'    => ['r.name'],
            'FROM'      => 'glpi_pendingreasons_items AS pi',
            'LEFT JOIN' => ['glpi_pendingreasons AS r' => ['ON' => ['pi' => 'pendingreasons_id', 'r' => 'id']]],
            'WHERE'     => ['pi.itemtype' => Ticket::class, 'pi.items_id' => $tickets_id],
            'LIMIT'     => 1,
        ])->current();

        return $row !== null && str_contains(mb_strtolower((string) $row['name']), 'client') ? 'waiting_client' : 'waiting_prereq';
    }

    /**
     * @param array<string, mixed> $stats
     * @return list<string>
     */
    private static function highlights(array $stats): array
    {
        $list = [];
        $t    = $stats['tickets'];
        if ($t['total'] > 0) {
            $list[] = sprintf(__('%1$d incident(s) traité(s), dont %2$d résolu(s).', 'rapport'), $t['total'], $t['resolved']);
        }
        if ($stats['preventive']['done'] > 0) {
            $list[] = sprintf(
                __('%1$d visite(s) préventive(s), %2$d contrôle(s) dont %3$d conforme(s).', 'rapport'),
                $stats['preventive']['done'],
                $stats['preventive']['controls'],
                $stats['preventive']['compliant']
            );
        }
        if ($stats['done_counters']['fixes'] > 0) {
            $list[] = sprintf(__('%d correction(s) définitive(s) appliquée(s).', 'rapport'), $stats['done_counters']['fixes']);
        }
        return $list;
    }

    /**
     * Points d'attention : contrôles non conformes, tickets encore ouverts, dépassements.
     *
     * @param array<string, mixed> $stats
     * @return list<string>
     */
    private static function attention(array $stats): array
    {
        $list = [];
        foreach ($stats['nonconform'] as $control) {
            $list[] = sprintf(
                __('Contrôle non conforme : %1$s%2$s (%3$s).', 'rapport'),
                $control['control'],
                $control['equipment'] !== '' ? ' – ' . $control['equipment'] : '',
                $control['reference']
            );
        }
        $open = $stats['tickets']['total'] - $stats['tickets']['resolved'];
        if ($open > 0) {
            $list[] = sprintf(__('%d ticket(s) encore ouvert(s) en fin de période.', 'rapport'), $open);
        }
        foreach ($stats['overruns'] as $overrun) {
            $list[] = sprintf(__('Délai dépassé : ticket %1$s (%2$s).', 'rapport'), Builder::ticketLabel($overrun['ticket'], $overrun['title']), $overrun['reference']);
        }
        foreach ($stats['recurrent'] as $recurrent) {
            $list[] = sprintf(__('Incidents récurrents : %1$s (%2$d fois).', 'rapport'), $recurrent['cause'], $recurrent['count']);
        }
        return $list;
    }

    /** @param array<string, mixed> $stats */
    private static function proposedAssessment(array $stats): string
    {
        if ($stats['tickets']['total'] === 0 && $stats['preventive']['done'] === 0) {
            return __('Aucune intervention sur la période.', 'rapport');
        }
        $target = (float) $stats['targets']['ontime'];
        $late   = ($stats['rates']['tto'] !== null && $stats['rates']['tto'] < $target)
            || ($stats['rates']['ttr'] !== null && $stats['rates']['ttr'] < $target)
            || $stats['availability']['global'] < (float) $stats['targets']['availability'];
        if ($late) {
            return __('Service assuré, délais à surveiller : les engagements de prise en charge, de résolution ou de disponibilité ne sont pas tous atteints sur la période.', 'rapport');
        }
        $open = $stats['tickets']['total'] - $stats['tickets']['resolved'];
        if ($stats['preventive']['anomalies'] > 0 || $open > 0 || $stats['recurrent'] !== []) {
            return __('Engagements tenus, avec des points d\'attention ciblés à traiter (voir le plan d\'action).', 'rapport');
        }
        return __('Engagements tenus, parc sain.', 'rapport');
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /** @return array<string, string> 'YYYY-MM' => libellé du mois */
    private static function months(string $begin, string $end): array
    {
        $names  = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
        $months = [];
        $cursor = (int) strtotime(substr($begin, 0, 7) . '-01');
        $stop   = (int) strtotime($end);
        while ($cursor <= $stop && count($months) < 12) {
            $months[date('Y-m', $cursor)] = __($names[(int) date('n', $cursor)], 'rapport');
            $cursor = (int) strtotime('+1 month', $cursor);
        }
        return $months;
    }

    /** @param list<float> $values */
    private static function avg(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 2);
    }

    private static function decimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = str_replace(',', '.', (string) $value);
        return is_numeric($value) ? (float) $value : null;
    }

    private static function priorityRank(string $priority): int
    {
        return match ($priority) {
            'high'  => 1,
            'low'   => 3,
            default => 2,
        };
    }
}
