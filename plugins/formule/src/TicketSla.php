<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use Contract;
use Session;
use SLA;
use Ticket;
use Ticket_Contract;

/**
 * Délais SLA d'un ticket dont le contrat n'est pas connu, ou connu après coup.
 *
 *  - Contrat connu (choisi, lié, de l'équipement ou par défaut de l'entité) : sa formule.
 *  - Aucun contrat connu : formule d'un contrat en cours de l'entité. S'il y en a plusieurs, celle
 *    dont l'échéance est la plus proche, jusqu'à ce que le contrat soit choisi. Le contrat n'est pas
 *    rattaché au ticket et ne bloque pas son ouverture hors des heures couvertes.
 *  - Contrat rattaché à un ticket qui existe déjà : ses délais remplacent les précédents, comptés
 *    depuis l'ouverture du ticket.
 */
final class TicketSla
{
    /** Échéance d'un délai absent : après toutes les autres. */
    private const NO_DUE_DATE = '9999-12-31 23:59:59';

    /**
     * Valeur du critère « Formule du contrat » dans les règles métier des tickets.
     *
     * @param array<string, mixed> $input ticket évalué par les règles
     *
     * @return int type de contrat, 0 si aucun
     */
    public static function contractTypeForRules(array $input): int
    {
        $tickets_id   = (int) ($input['id'] ?? 0);
        $contracts_id = Coverage::contractIdForTicketInput($input);
        if ($contracts_id <= 0 && $tickets_id > 0) {
            $contracts_id = ItemContract::forTicket($tickets_id);
        }
        if ($contracts_id > 0) {
            $contract = new Contract();
            return $contract->getFromDB($contracts_id) ? (int) $contract->fields['contracttypes_id'] : 0;
        }
        if (!isset($input['entities_id'])) {
            return 0;
        }

        return self::nearestContractType(
            (int) $input['entities_id'],
            (int) ($input['priority'] ?? 0),
            self::openingDate($input)
        );
    }

    /** Hook « item_add » de Ticket_Contract. À la création du ticket, les règles ont déjà posé les SLA. */
    public static function afterContractLinked(Ticket_Contract $link): void
    {
        if (!ContractEngineer::isCreatingTicket()) {
            self::refresh((int) ($link->fields['tickets_id'] ?? 0));
        }
    }

    /** Hook « item_purge » de Ticket_Contract : le ticket suit le contrat qui lui reste. */
    public static function afterContractUnlinked(Ticket_Contract $link): void
    {
        $tickets_id = (int) ($link->fields['tickets_id'] ?? 0);
        if (countElementsInTable(Ticket_Contract::getTable(), ['tickets_id' => $tickets_id]) > 0) {
            self::refresh($tickets_id);
        }
    }

    /**
     * Pose sur un ticket non résolu les SLA de son contrat. Un SLA ou une échéance choisis à la main
     * restent, comme les délais en place si le contrat n'a pas de formule.
     */
    private static function refresh(int $tickets_id): void
    {
        $ticket = new Ticket();
        if (
            $tickets_id <= 0
            || !$ticket->getFromDB($tickets_id)
            || !empty($ticket->fields['is_deleted'])
            || !in_array((int) $ticket->fields['status'], Ticket::getNotSolvedStatusArray(), true)
        ) {
            return;
        }

        $priority = (int) $ticket->fields['priority'];
        $type     = self::contractTypeForRules([
            'id'          => $tickets_id,
            'entities_id' => (int) $ticket->fields['entities_id'],
            'priority'    => $priority,
            'date'        => $ticket->fields['date'],
        ]);

        $changes = [];
        foreach (self::getSlaIds($type, $priority) as $field => $slas_id) {
            if ($slas_id !== (int) $ticket->fields[$field] && self::isReplaceable($ticket, $field)) {
                $changes[$field] = $slas_id;
            }
        }
        if ($changes === []) {
            return;
        }

        // Au nom du système : celui qui rattache le contrat n'a pas toujours le droit de choisir un
        // SLA. Ce n'est ni une prise en charge, ni une modification à notifier.
        $update = static fn(): bool => (new Ticket())->update($changes + [
            'id'                              => $tickets_id,
            '_do_not_compute_takeintoaccount' => true,
            '_disablenotif'                   => true,
        ]);
        Session::isRightChecksDisabled() ? $update() : Session::callAsSystem($update);
    }

    /** SLA tenu par le plugin, ou ni SLA ni échéance. */
    private static function isReplaceable(Ticket $ticket, string $field): bool
    {
        $slas_id = (int) $ticket->fields[$field];

        return $slas_id > 0
            ? SlaObjective::isManagedSla($slas_id)
            : empty($ticket->fields[$field === 'slas_id_tto' ? 'time_to_own' : 'time_to_resolve']);
    }

    /**
     * SLA GLPI d'une formule pour une priorité.
     *
     * @return array<string, int> champ du ticket => identifiant du SLA, sans les délais absents
     */
    private static function getSlaIds(int $contracttypes_id, int $priority): array
    {
        $slms_id = (int) (Formula::getForContractType($contracttypes_id)['slms_id'] ?? 0);
        $level   = SlaObjective::PRIORITY_LEVELS[$priority] ?? 0;
        if ($slms_id <= 0 || $level === 0) {
            return [];
        }
        $targets = SlaObjective::getGrid($slms_id)[$level] ?? [];

        return array_filter([
            'slas_id_tto' => (int) ($targets[SlaObjective::RESPONSE]['slas_id'] ?? 0),
            'slas_id_ttr' => (int) ($targets[SlaObjective::RESOLUTION]['slas_id'] ?? 0),
        ]);
    }

    /**
     * Parmi les contrats en cours de l'entité, formule dont la résolution est due le plus tôt, puis
     * la réponse, puis celle qui court 24h/24. Elle peut changer avec la priorité : chaque formule a
     * sa grille.
     */
    private static function nearestContractType(int $entities_id, int $priority, string $date): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT'   => 'glpi_contracts.contracttypes_id',
            'DISTINCT' => true,
            'FROM'     => Contract::getTable(),
            'WHERE'    => ['glpi_contracts.contracttypes_id' => ['>', 0], ...ItemContract::runningCriteria($entities_id)],
            'ORDER'    => 'glpi_contracts.contracttypes_id',
        ]);

        $best = null;
        foreach ($rows as $row) {
            $type = (int) $row['contracttypes_id'];
            $slas = self::getSlaIds($type, $priority);
            if ($slas === []) {
                continue; // contrat sans formule, ou formule sans délai pour cette priorité
            }
            $due = [
                self::dueDate($slas['slas_id_ttr'] ?? 0, $date),
                self::dueDate($slas['slas_id_tto'] ?? 0, $date),
                SlaObjective::getCoverage((int) Formula::getForContractType($type)['slms_id']) === SlaObjective::COVERAGE_24X7 ? 0 : 1,
            ];
            if ($best === null || $due < $best['due']) {
                $best = ['due' => $due, 'type' => $type];
            }
        }

        return $best['type'] ?? 0;
    }

    private static function dueDate(int $slas_id, string $date): string
    {
        $sla = new SLA();

        return ($slas_id > 0 && $sla->getFromDB($slas_id) ? $sla->computeDate($date) : null) ?: self::NO_DUE_DATE;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function openingDate(array $input): string
    {
        $date   = (string) ($input['date'] ?? '');
        $ticket = new Ticket();
        if ($date === '' && $ticket->getFromDB((int) ($input['id'] ?? 0))) {
            $date = (string) $ticket->fields['date'];
        }

        return \strtotime($date) !== false ? $date : (string) $_SESSION['glpi_currenttime'];
    }
}
