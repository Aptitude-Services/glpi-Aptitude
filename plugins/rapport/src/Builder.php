<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonDBTM;
use Contract;
use Glpi\RichText\RichText;
use Html;
use Ticket;

/**
 * Tout ce qui est calculé plutôt que saisi :
 *  - pré-remplissage d'un curatif depuis son ticket ;
 *  - équipements et contrôles proposés d'office pour un préventif ;
 *  - indicateurs du trimestriel (uniquement à partir des rapports VALIDÉS).
 */
class Builder
{
    /** Longueur maximale d'un événement de la chronologie. */
    private const CHRONO_MAX = 400;

    // ------------------------------------------------------------------
    // Curatif
    // ------------------------------------------------------------------

    /**
     * Champs repris automatiquement du ticket.
     *
     * @return array<string, mixed>
     */
    public static function prefillCuratif(Ticket $ticket): array
    {
        $fields = [
            'entities_id'  => (int) $ticket->fields['entities_id'],
            'name'         => sprintf(__('Rapport curatif – ticket %1$s', 'rapport'), $ticket->getID()),
            'description'  => self::toText($ticket->fields['content'] ?? ''),
            'chronology'   => self::chronology($ticket),
            'contracts_id' => self::firstContract($ticket->getID()),
        ];
        return $fields + self::slaFlags($ticket);
    }

    /**
     * Délais tenus (1), dépassés (0) ou sans objet (null : pas de SLA sur le ticket).
     *
     * @return array{sla_tto_respected: ?int, sla_ttr_respected: ?int}
     */
    public static function slaFlags(Ticket $ticket): array
    {
        $now = date('Y-m-d H:i:s');
        $f   = $ticket->fields;

        $tto = null;
        if (!empty($f['time_to_own'])) {
            $taken = $f['takeintoaccountdate'] ?: $now;
            $tto   = strtotime($taken) <= strtotime($f['time_to_own']) ? 1 : 0;
        }

        $ttr = null;
        if (!empty($f['time_to_resolve'])) {
            $solved = $f['solvedate'] ?: $now;
            $ttr    = strtotime($solved) <= strtotime($f['time_to_resolve']) ? 1 : 0;
        }

        return ['sla_tto_respected' => $tto, 'sla_ttr_respected' => $ttr];
    }

    /** Premier contrat lié au ticket (0 si aucun). */
    public static function firstContract(int $tickets_id): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['contracts_id'],
            'FROM'   => 'glpi_tickets_contracts',
            'WHERE'  => ['tickets_id' => $tickets_id],
            'ORDER'  => ['id ASC'],
            'LIMIT'  => 1,
        ])->current();

        return (int) ($row['contracts_id'] ?? 0);
    }

    /**
     * Chronologie lisible par le client : ouverture, prise en compte, suivis et
     * tâches publics, solution, résolution, clôture.
     */
    public static function chronology(Ticket $ticket): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $id     = $ticket->getID();
        $f      = $ticket->fields;
        $events = [];

        $add = static function (?string $date, string $label, string $text = '') use (&$events): void {
            if (empty($date)) {
                return;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
            if (mb_strlen($text) > self::CHRONO_MAX) {
                $text = mb_substr($text, 0, self::CHRONO_MAX - 1) . '…';
            }
            $events[] = [$date, $label . ($text !== '' ? ' : ' . $text : '')];
        };

        $add($f['date'] ?? null, __('Ouverture du ticket', 'rapport'));
        $add($f['takeintoaccountdate'] ?? null, __('Prise en compte', 'rapport'));

        foreach (
            $DB->request([
                'SELECT' => ['date', 'content'],
                'FROM'   => 'glpi_itilfollowups',
                'WHERE'  => ['itemtype' => Ticket::class, 'items_id' => $id, 'is_private' => 0],
            ]) as $row
        ) {
            $add($row['date'], __('Suivi', 'rapport'), self::toText($row['content'] ?? ''));
        }

        foreach (
            $DB->request([
                'SELECT' => ['date', 'begin', 'content'],
                'FROM'   => 'glpi_tickettasks',
                'WHERE'  => ['tickets_id' => $id, 'is_private' => 0],
            ]) as $row
        ) {
            $add($row['begin'] ?: $row['date'], __('Intervention', 'rapport'), self::toText($row['content'] ?? ''));
        }

        foreach (
            $DB->request([
                'SELECT' => ['date_creation', 'content'],
                'FROM'   => 'glpi_itilsolutions',
                'WHERE'  => ['itemtype' => Ticket::class, 'items_id' => $id],
            ]) as $row
        ) {
            $add($row['date_creation'], __('Solution', 'rapport'), self::toText($row['content'] ?? ''));
        }

        $add($f['solvedate'] ?? null, __('Résolution', 'rapport'));
        $add($f['closedate'] ?? null, __('Clôture', 'rapport'));

        usort($events, static fn($a, $b) => strcmp((string) $a[0], (string) $b[0]));

        return implode("\n", array_map(
            static fn($e) => Html::convDateTime($e[0]) . ' — ' . $e[1],
            $events
        ));
    }

    // ------------------------------------------------------------------
    // Préventif
    // ------------------------------------------------------------------

    /**
     * Copie dans le rapport les équipements du contrat et les contrôles types actifs.
     */
    public static function seedPreventif(int $reports_id, int $contracts_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (self::contractEquipments($contracts_id) as $equipment) {
            $DB->insert('glpi_plugin_rapport_equipments', $equipment + [
                'plugin_rapport_reports_id' => $reports_id,
                'result'                    => 0,
            ]);
        }

        $templates = $DB->request([
            'FROM'  => ControlTemplate::getTable(),
            'WHERE' => ['is_active' => 1],
            'ORDER' => ['ranking ASC', 'id ASC'],
        ]);
        $rank = 0;
        foreach ($templates as $template) {
            $DB->insert('glpi_plugin_rapport_controls', [
                'plugin_rapport_reports_id'          => $reports_id,
                'plugin_rapport_controltemplates_id' => (int) $template['id'],
                'name'                               => $template['name'],
                'result'                             => 0,
                'ranking'                            => ++$rank,
            ]);
        }
    }

    /**
     * Équipements rattachés au contrat (onglet « Éléments » du contrat).
     *
     * @return list<array{itemtype: string, items_id: int, name: string, serial: string}>
     */
    public static function contractEquipments(int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $equipments = [];
        foreach (
            $DB->request([
                'FROM'  => 'glpi_contracts_items',
                'WHERE' => ['contracts_id' => $contracts_id],
                'ORDER' => ['itemtype ASC', 'items_id ASC'],
            ]) as $row
        ) {
            $item = getItemForItemtype($row['itemtype']);
            if (!($item instanceof CommonDBTM) || !$item->getFromDB((int) $row['items_id'])) {
                continue;
            }
            $equipments[] = [
                'itemtype' => $row['itemtype'],
                'items_id' => (int) $row['items_id'],
                'name'     => sprintf('%s – %s', $item::getTypeName(1), $item->getName()),
                'serial'   => (string) ($item->fields['serial'] ?? ''),
            ];
        }
        return $equipments;
    }

    // ------------------------------------------------------------------
    // Trimestriel
    // ------------------------------------------------------------------

    /**
     * Indicateurs d'une période pour un contrat.
     *
     * Règle métier : seuls les tickets ayant un rapport curatif VALIDÉ (ou envoyé /
     * reçu) sont comptés. Les tickets du contrat sans rapport validé sont listés à
     * part (« missing ») pour alerter le rédacteur, mais n'entrent dans aucun calcul.
     *
     * @return array<string, mixed>
     */
    public static function periodStats(int $contracts_id, string $begin, string $end): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $validated = [Report::STATUS_VALIDATED, Report::STATUS_SENT, Report::STATUS_RECEIVED];

        // --- Curatifs ---------------------------------------------------
        $incidents   = [];
        $by_priority = [];
        $causes      = [];
        $fixes       = [];
        $tto         = ['ok' => 0, 'total' => 0];
        $ttr         = ['ok' => 0, 'total' => 0];
        $downtime    = 0;
        $reported    = [];

        $rows = $DB->request([
            'SELECT'     => [
                'r.id', 'r.tickets_id', 'r.plugin_rapport_causecategories_id', 'r.interruption_minutes',
                'r.fix_status', 'r.sla_tto_respected', 'r.sla_ttr_respected', 'r.follow_up_actions',
                't.name AS ticket_name', 't.date AS ticket_date', 't.priority',
            ],
            'FROM'       => Report::getTable() . ' AS r',
            'INNER JOIN' => [
                'glpi_tickets AS t' => ['ON' => ['r' => 'tickets_id', 't' => 'id']],
            ],
            'WHERE'      => [
                'r.type'         => Report::TYPE_CURATIF,
                'r.contracts_id' => $contracts_id,
                'r.status'       => $validated,
                't.is_deleted'   => 0,
                ['t.date' => ['>=', $begin]],
                ['t.date' => ['<=', $end]],
            ],
            'ORDER'      => ['t.date ASC'],
        ]);

        $actions = [];
        foreach ($rows as $row) {
            $reported[] = (int) $row['tickets_id'];
            $priority   = Ticket::getPriorityName((int) $row['priority']);
            $cause      = (int) $row['plugin_rapport_causecategories_id'] > 0
                ? \Dropdown::getDropdownName(CauseCategory::getTable(), (int) $row['plugin_rapport_causecategories_id'], false, true, false)
                : __('Non renseignée', 'rapport');
            $fix        = Report::getFixStatuses()[(int) $row['fix_status']] ?? __('Non renseigné', 'rapport');

            $by_priority[$priority] = ($by_priority[$priority] ?? 0) + 1;
            $causes[$cause]         = ($causes[$cause] ?? 0) + 1;
            $fixes[$fix]            = ($fixes[$fix] ?? 0) + 1;
            $downtime              += (int) $row['interruption_minutes'];

            if ($row['sla_tto_respected'] !== null) {
                $tto['total']++;
                $tto['ok'] += (int) $row['sla_tto_respected'];
            }
            if ($row['sla_ttr_respected'] !== null) {
                $ttr['total']++;
                $ttr['ok'] += (int) $row['sla_ttr_respected'];
            }

            $incidents[] = [
                'ticket'       => (int) $row['tickets_id'],
                'title'        => (string) $row['ticket_name'],
                'date'         => (string) $row['ticket_date'],
                'priority'     => $priority,
                'cause'        => $cause,
                'interruption' => (int) $row['interruption_minutes'],
                'fix'          => $fix,
                'tto'          => $row['sla_tto_respected'] === null ? null : (int) $row['sla_tto_respected'],
                'ttr'          => $row['sla_ttr_respected'] === null ? null : (int) $row['sla_ttr_respected'],
            ];

            // Plan d'action : correction définitive pas encore réalisée.
            if (in_array((int) $row['fix_status'], [Report::FIX_WORKAROUND, Report::FIX_PENDING], true)) {
                $follow    = trim((string) $row['follow_up_actions']);
                $actions[] = [
                    'priority_id' => Report::PRIORITY_HIGH,
                    'priority'    => Report::getPriorities()[Report::PRIORITY_HIGH],
                    'content'     => $follow !== '' ? $follow : __('Correction définitive à réaliser', 'rapport'),
                    'date'        => (string) $row['ticket_date'],
                    'source'      => sprintf(__('Incident – ticket %s', 'rapport'), $row['tickets_id']),
                ];
            }
        }

        // Tickets du contrat sur la période SANS rapport curatif validé.
        $missing = [];
        $where   = [
            'tc.contracts_id' => $contracts_id,
            't.is_deleted'    => 0,
            ['t.date' => ['>=', $begin]],
            ['t.date' => ['<=', $end]],
        ];
        if ($reported !== []) {
            $where[] = ['NOT' => ['t.id' => $reported]];
        }
        foreach (
            $DB->request([
                'SELECT'     => ['t.id', 't.name', 't.date'],
                'FROM'       => 'glpi_tickets_contracts AS tc',
                'INNER JOIN' => ['glpi_tickets AS t' => ['ON' => ['tc' => 'tickets_id', 't' => 'id']]],
                'WHERE'      => $where,
                'ORDER'      => ['t.date ASC'],
            ]) as $row
        ) {
            $missing[] = ['ticket' => (int) $row['id'], 'title' => (string) $row['name'], 'date' => (string) $row['date']];
        }

        // Disponibilité : 1 − (cumul des interruptions / durée de la période).
        $period_minutes = max(0, (int) floor((strtotime($end) - strtotime($begin)) / 60));
        $availability   = $period_minutes > 0
            ? max(0.0, round(100 * (1 - $downtime / $period_minutes), 3))
            : null;

        // --- Préventifs -------------------------------------------------
        $visits          = [];
        $control_results = [];
        $issues          = [];
        $park            = [];

        $rows = $DB->request([
            'SELECT' => ['id', 'date_begin'],
            'FROM'   => Report::getTable(),
            'WHERE'  => [
                'type'         => Report::TYPE_PREVENTIF,
                'contracts_id' => $contracts_id,
                'status'       => $validated,
                ['date_begin' => ['>=', $begin]],
                ['date_begin' => ['<=', $end]],
            ],
            'ORDER'  => ['date_begin ASC'],
        ]);
        $results = Report::getResults();
        foreach ($rows as $visit) {
            $vid      = (int) $visit['id'];
            $visits[] = ['id' => $vid, 'date' => (string) $visit['date_begin']];

            foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controls', 'WHERE' => ['plugin_rapport_reports_id' => $vid]]) as $c) {
                $label = $results[(int) $c['result']] ?? __('Non renseigné', 'rapport');
                $control_results[$label] = ($control_results[$label] ?? 0) + 1;
                if (in_array((int) $c['result'], [Report::RESULT_WATCH, Report::RESULT_KO], true)) {
                    $issues[] = [
                        'date'    => (string) $visit['date_begin'],
                        'control' => (string) $c['name'],
                        'result'  => $label,
                        'comment' => (string) $c['comment'],
                    ];
                }
            }

            // État du parc : la visite la plus récente l'emporte pour chaque équipement.
            foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_equipments', 'WHERE' => ['plugin_rapport_reports_id' => $vid]]) as $e) {
                $park[$e['itemtype'] . '#' . $e['items_id']] = [
                    'name'    => (string) $e['name'],
                    'serial'  => (string) $e['serial'],
                    'result'  => $results[(int) $e['result']] ?? __('Non renseigné', 'rapport'),
                    'comment' => (string) $e['comment'],
                ];
            }

            foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_recommendations', 'WHERE' => ['plugin_rapport_reports_id' => $vid]]) as $r) {
                $actions[] = [
                    'priority_id' => (int) $r['priority'],
                    'priority'    => Report::getPriorities()[(int) $r['priority']] ?? '',
                    'content'     => (string) $r['content'],
                    'date'        => (string) $visit['date_begin'],
                    'source'      => __('Visite préventive', 'rapport'),
                ];
            }
        }

        usort($actions, static fn($a, $b) => [$a['priority_id'], $a['date']] <=> [$b['priority_id'], $b['date']]);

        $park_summary = [];
        foreach ($park as $equipment) {
            $park_summary[$equipment['result']] = ($park_summary[$equipment['result']] ?? 0) + 1;
        }

        arsort($causes);

        return [
            'period'          => ['begin' => $begin, 'end' => $end, 'minutes' => $period_minutes],
            'incidents_count' => count($incidents),
            'incidents'       => $incidents,
            'missing'         => $missing,
            'by_priority'     => $by_priority,
            'tto'             => $tto,
            'ttr'             => $ttr,
            'downtime'        => $downtime,
            'availability'    => $availability,
            'causes'          => $causes,
            'fixes'           => $fixes,
            'visits'          => $visits,
            'controls'        => $control_results,
            'issues'          => $issues,
            'park'            => array_values($park),
            'park_summary'    => $park_summary,
            'actions'         => $actions,
        ];
    }

    /**
     * Bornes d'un trimestre civil.
     *
     * @return array{0: string, 1: string}
     */
    public static function quarterBounds(int $year, int $quarter): array
    {
        $quarter     = max(1, min(4, $quarter));
        $first_month = ($quarter - 1) * 3 + 1;
        $begin       = sprintf('%04d-%02d-01 00:00:00', $year, $first_month);
        $end         = date('Y-m-t 23:59:59', strtotime(sprintf('%04d-%02d-01', $year, $first_month + 2)));
        return [$begin, $end];
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /** Texte brut à partir du HTML riche de GLPI. */
    public static function toText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }
        return trim(RichText::getTextFromHtml($html, true, false, false, false, true));
    }

    /** Nom affichable d'un contrat. */
    public static function contractName(int $contracts_id): string
    {
        if ($contracts_id <= 0) {
            return '';
        }
        $contract = new Contract();
        if (!$contract->getFromDB($contracts_id)) {
            return '';
        }
        $num = trim((string) ($contract->fields['num'] ?? ''));
        return $contract->getName() . ($num !== '' ? ' (' . $num . ')' : '');
    }
}
