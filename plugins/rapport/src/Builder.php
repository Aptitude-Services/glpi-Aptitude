<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use Calendar;
use CommonDBTM;
use CommonITILObject;
use Contract;
use Glpi\DBAL\QueryExpression;
use Glpi\RichText\RichText;
use GlpiPlugin\Formule\ItemContract;
use Location;
use Plugin;
use Session;
use SLM;
use Ticket;
use User;

/**
 * Ce que l'application connaît déjà, repris automatiquement :
 *  - pré-remplissage d'un curatif (ticket, historique public, équipements) ;
 *  - pré-remplissage d'un préventif (équipements du contrat, contrôles standard) ;
 *  - données automatiques figées à la validation (data.snapshot) : contrat, ESN,
 *    client final, ticket, délais SLA, solutions.
 */
class Builder
{
    /** Longueur maximale d'une action de la chronologie. */
    private const CHRONO_MAX = 300;

    // ------------------------------------------------------------------
    // Curatif
    // ------------------------------------------------------------------

    /**
     * Titre et données pré-remplies d'un curatif.
     *
     * @return array{name: string, data: array<string, mixed>}
     */
    public static function prefillCuratif(Ticket $ticket): array
    {
        return [
            'name' => (string) $ticket->fields['name'],
            'data' => [
                'level'          => '',
                'equipment'      => implode(', ', self::ticketItems($ticket->getID())),
                'symptoms'       => self::toText($ticket->fields['content'] ?? ''),
                'incident_start' => (string) $ticket->fields['date'],
                'timeline'       => self::timeline($ticket),
                'time_spent'     => self::timeSpent($ticket),
            ],
        ];
    }

    /**
     * Temps passé, repris des tâches du ticket qui ont une durée : date, intervenant,
     * tâche (catégorie de la tâche, sinon début du texte d'une tâche publique), durée.
     *
     * @return list<array{date: string, technician: string, phase: string, duration: string}>
     */
    public static function timeSpent(Ticket $ticket): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = [];
        foreach (
            $DB->request([
                'SELECT' => ['date', 'begin', 'content', 'is_private', 'actiontime', 'users_id', 'users_id_tech', 'taskcategories_id'],
                'FROM'   => 'glpi_tickettasks',
                'WHERE'  => ['tickets_id' => $ticket->getID(), 'actiontime' => ['>', 0]],
                'ORDER'  => ['date ASC', 'id ASC'],
            ]) as $task
        ) {
            $user  = (int) ($task['users_id_tech'] ?: $task['users_id']);
            $phase = (int) $task['taskcategories_id'] > 0
                ? (string) \Dropdown::getDropdownName('glpi_taskcategories', (int) $task['taskcategories_id'], false, true, false)
                : '';
            if ($phase === '' && (int) $task['is_private'] === 0) {
                $phase = preg_replace('/\s+/u', ' ', self::toText($task['content'] ?? '')) ?? '';
                if (mb_strlen($phase) > 80) {
                    $phase = mb_substr($phase, 0, 79) . '…';
                }
            }
            $rows[] = [
                'date'       => substr((string) ($task['begin'] ?: $task['date']), 0, 10),
                'technician' => $user > 0 ? User::getFriendlyNameById($user) : '',
                'phase'      => $phase !== '' ? $phase : __('Intervention', 'rapport'),
                'duration'   => self::formatMinutes((int) round((int) $task['actiontime'] / 60)),
            ];
        }
        return $rows;
    }

    /**
     * Référence d'un ticket pour un rapport, lu par le client : « T-00042 », propre à l'entité
     * (plugin custombranding). Jamais l'identifiant interne : vide sans ce plugin ou si le ticket
     * n'existe plus.
     */
    public static function ticketReference(int $tickets_id): string
    {
        return class_exists('PluginCustombrandingTicketref') ? \PluginCustombrandingTicketref::get($tickets_id) : '';
    }

    /**
     * Référence et titre d'un ticket.
     */
    public static function ticketLabel(int $tickets_id, string $title): string
    {
        return implode(' – ', array_filter([self::ticketReference($tickets_id), $title], static fn($part) => $part !== ''));
    }

    /**
     * Points d'attention d'anciens rapports figés : « Délai dépassé : ticket 476 – … ». Le texte
     * enregistré ne change pas (il est signé), seul l'affichage est corrigé.
     *
     * @param array<mixed> $lines
     * @return list<string>
     */
    public static function withTicketReferences(array $lines): array
    {
        return array_values(array_map(
            static fn($line) => preg_replace_callback(
                '/\bticket (\d+) –/u',
                static fn(array $m) => rtrim('ticket ' . self::ticketReference((int) $m[1])) . ' –',
                (string) $line
            ) ?? (string) $line,
            $lines
        ));
    }

    /** Site du ticket : son lieu, sinon celui du premier équipement lié qui en a un. */
    public static function ticketLocation(Ticket $ticket): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $locations_id = (int) ($ticket->fields['locations_id'] ?? 0);
        if ($locations_id <= 0) {
            foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $ticket->getID()], 'ORDER' => ['id ASC']]) as $row) {
                $item = getItemForItemtype((string) $row['itemtype']);
                if ($item instanceof CommonDBTM && $item->getFromDB((int) $row['items_id']) && (int) ($item->fields['locations_id'] ?? 0) > 0) {
                    $locations_id = (int) $item->fields['locations_id'];
                    break;
                }
            }
        }
        return $locations_id > 0 ? (string) \Dropdown::getDropdownName(Location::getTable(), $locations_id, false, false, false) : '';
    }

    /**
     * Contrat du ticket, sans saisie : celui qui y est lié, sinon (plugin
     * Formules actif) celui qui couvre un de ses équipements ou le contrat par
     * défaut de son entité. 0 si aucun.
     */
    public static function ticketContract(int $tickets_id): int
    {
        $contracts_id = self::firstContract($tickets_id);
        if ($contracts_id === 0 && Plugin::isPluginActive('formule') && class_exists(ItemContract::class)) {
            $contracts_id = ItemContract::forTicket($tickets_id);
        }
        return $contracts_id;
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
     * Pourquoi le curatif d'un ticket n'a pas de contrat, en une phrase qui dit
     * quoi corriger : reprend un à un les critères de ticketContract() (contrat
     * lié au ticket, sinon celui d'un équipement, plugin Formules).
     *
     * @param int $contracts_id contrat retenu mais que l'utilisateur ne peut pas voir (0 : aucun)
     */
    public static function missingContractReason(Ticket $ticket, int $contracts_id = 0): string
    {
        /** @var \DBmysql $DB */
        /** @var array<string, mixed> $CFG_GLPI */
        global $DB, $CFG_GLPI;

        $by_hand = ' ' . __('Vous pouvez aussi choisir le contrat dans l\'onglet « Rapport curatif » du ticket.', 'rapport');

        if ($contracts_id > 0) {
            $contract = new Contract();
            if (!$contract->getFromDB($contracts_id)) {
                return sprintf(__('Le contrat n° %d lié au ticket n\'existe plus : retirez-le de l\'onglet « Contrats » du ticket.', 'rapport'), $contracts_id);
            }
            return sprintf(
                __('Le contrat « %1$s » (entité « %2$s ») est hors de vos entités actives ou de vos droits : passez sur une entité qui le contient, ou demandez le droit de lire les contrats.', 'rapport'),
                $contract->getName(),
                EntityConfig::entityName((int) $contract->fields['entities_id'])
            );
        }
        if (!Plugin::isPluginActive('formule') || !class_exists(ItemContract::class)) {
            return __('Aucun contrat n\'est lié au ticket, et le plugin Formules, qui le déduit des équipements, n\'est pas actif.', 'rapport') . $by_hand;
        }

        // Équipements du ticket (le formulaire qui a créé le ticket y est aussi rattaché : ignoré).
        $or    = [];
        $names = [];
        foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $ticket->getID()]]) as $row) {
            $item = getItemForItemtype((string) $row['itemtype']);
            if (!in_array($row['itemtype'], $CFG_GLPI['contract_types'], true) || !$item instanceof CommonDBTM) {
                continue;
            }
            $or[]    = ['glpi_contracts_items.itemtype' => $row['itemtype'], 'glpi_contracts_items.items_id' => (int) $row['items_id']];
            $names[] = $item->getFromDB((int) $row['items_id']) ? '« ' . $item->getName() . ' »' : $item::getTypeName(1) . ' n° ' . (int) $row['items_id'];
        }
        if ($or === []) {
            $chosen = self::formChosenItems($ticket->getID());
            if ($chosen !== []) {
                return sprintf(
                    __('L\'équipement choisi dans le formulaire (%s) n\'a pas été rattaché au ticket : son type doit figurer dans les « Types d\'éléments associables » du profil du demandeur (Administration > Profils > onglet Assistance). Ajoutez-le dans l\'onglet « Éléments » du ticket.', 'rapport'),
                    implode(', ', $chosen)
                ) . $by_hand;
            }
            return __('Le ticket n\'a aucun équipement : ajoutez l\'équipement concerné dans l\'onglet « Éléments » du ticket.', 'rapport') . $by_hand;
        }
        $items = implode(', ', array_unique($names));

        $contracts = $DB->request([
            'SELECT'     => [
                'glpi_contracts.id', 'glpi_contracts.name', 'glpi_contracts.entities_id', 'glpi_contracts.is_recursive',
                'glpi_contracts.is_deleted', 'glpi_contracts.is_template', 'glpi_contracts.begin_date',
                'glpi_contracts.duration', 'glpi_contracts.renewal',
                new QueryExpression(
                    'DATE_ADD(' . $DB->quoteName('glpi_contracts.begin_date') . ', INTERVAL '
                    . $DB->quoteName('glpi_contracts.duration') . ' MONTH) AS ' . $DB->quoteName('end_next')
                ),
            ],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => [
                'glpi_contracts' => ['ON' => ['glpi_contracts_items' => 'contracts_id', 'glpi_contracts' => 'id']],
            ],
            'WHERE'      => ['OR' => $or],
        ]);
        if (count($contracts) === 0) {
            return sprintf(
                __('%s ne figure dans l\'onglet « Éléments » d\'aucun contrat : ajoutez-le au contrat du client.', 'rapport'),
                $items
            ) . $by_hand;
        }

        // Mêmes critères que ItemContract::forItems() (plugin Formules), un par un.
        $entities_id = (int) $ticket->fields['entities_id'];
        $ancestors   = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id)));
        $today       = substr((string) $_SESSION['glpi_currenttime'], 0, 10);
        $why         = [];
        foreach ($contracts as $c) {
            $name   = '« ' . $c['name'] . ' »';
            $entity = (int) $c['entities_id'];
            if ((int) $c['is_deleted'] === 1) {
                $why[] = sprintf(__('le contrat %s est à la corbeille', 'rapport'), $name);
            } elseif ((int) $c['is_template'] === 1) {
                $why[] = sprintf(__('%s est un gabarit de contrat', 'rapport'), $name);
            } elseif ($entity !== $entities_id && in_array($entity, $ancestors, true) && (int) $c['is_recursive'] === 0) {
                $why[] = sprintf(
                    __('le contrat %1$s est dans l\'entité parente « %2$s » sans « Sous-entités » coché', 'rapport'),
                    $name,
                    EntityConfig::entityName($entity)
                );
            } elseif ($entity !== $entities_id && !in_array($entity, $ancestors, true)) {
                $why[] = sprintf(
                    __('le contrat %1$s est dans l\'entité « %2$s », qui ne contient pas « %3$s », l\'entité du ticket', 'rapport'),
                    $name,
                    EntityConfig::entityName($entity),
                    EntityConfig::entityName($entities_id)
                );
            } elseif (
                (int) $c['renewal'] !== Contract::RENEWAL_TACIT
                && !empty($c['begin_date'])
                && (int) $c['duration'] > 0
                && (string) $c['end_next'] < $today
            ) {
                $why[] = sprintf(
                    __('le contrat %1$s est arrivé à échéance le %2$s, sans reconduction tacite', 'rapport'),
                    $name,
                    \Html::convDate(date('Y-m-d', strtotime($c['end_next'] . ' -1 day')))
                );
            }
        }
        if ($why === []) {
            return __('Aucun contrat trouvé pour ce ticket.', 'rapport') . $by_hand;
        }

        return sprintf(__('%1$s est bien sous contrat, mais %2$s.', 'rapport'), $items, implode(' ; ', $why)) . $by_hand;
    }

    /**
     * Équipements choisis dans le formulaire qui a créé le ticket, même si
     * GLPI ne les a pas rattachés au ticket. @return list<string>
     */
    private static function formChosenItems(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $link = 'glpi_forms_destinations_answerssets_formdestinationitems';
        if (!$DB->tableExists($link)) {
            return [];
        }
        $names = [];
        foreach (
            $DB->request([
                'SELECT'     => ['glpi_forms_answerssets.answers'],
                'FROM'       => 'glpi_forms_answerssets',
                'INNER JOIN' => [
                    $link => ['ON' => [$link => 'forms_answerssets_id', 'glpi_forms_answerssets' => 'id']],
                ],
                'WHERE'      => [$link . '.itemtype' => Ticket::class, $link . '.items_id' => $tickets_id],
            ]) as $row
        ) {
            $answers = json_decode((string) $row['answers'], true);
            foreach (is_array($answers) ? $answers : [] as $answer) {
                $raw = $answer['raw_answer'] ?? null;
                if (!is_array($raw) || $raw === []) {
                    continue;
                }
                // Une réponse « élément » : {itemtype, items_id}, {itemtype, items_ids: [...]} ou une liste de {itemtype, items_id}.
                foreach (array_is_list($raw) ? $raw : [$raw] as $value) {
                    if (!is_array($value) || !is_string($value['itemtype'] ?? null)) {
                        continue;
                    }
                    $item = getItemForItemtype($value['itemtype']);
                    foreach ((array) ($value['items_ids'] ?? $value['items_id'] ?? []) as $id) {
                        if ($item instanceof CommonDBTM && (int) $id > 0 && $item->getFromDB((int) $id)) {
                            $names[] = '« ' . $item->getName() . ' »';
                        }
                    }
                }
            }
        }
        return array_values(array_unique($names));
    }

    /** Éléments (équipements) liés au ticket. @return list<string> */
    public static function ticketItems(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $tickets_id]]) as $row) {
            $item = getItemForItemtype((string) $row['itemtype']);
            if ($item instanceof CommonDBTM && $item->getFromDB((int) $row['items_id'])) {
                $names[] = (string) $item->getName();
            }
        }
        return array_values(array_unique(array_filter($names)));
    }

    /**
     * Chronologie lisible par le client, tirée de l'historique public du ticket :
     * ouverture, prise en compte, changements de statut, suivis et tâches publics,
     * solutions, résolution, clôture.
     *
     * @return list<array{date: string, time: string, action: string}>
     */
    public static function timeline(Ticket $ticket): array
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
        $add($f['takeintoaccountdate'] ?? null, __('Prise en charge par l\'intervenant', 'rapport'));

        // Changements de statut (historique du ticket, option de recherche 12 = statut).
        $statuses = Ticket::getAllStatusArray();
        foreach (
            $DB->request([
                'SELECT' => ['date_mod', 'new_value'],
                'FROM'   => 'glpi_logs',
                'WHERE'  => ['itemtype' => Ticket::class, 'items_id' => $id, 'id_search_option' => 12],
            ]) as $row
        ) {
            $status = (int) $row['new_value'];
            if (in_array($status, [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
                continue; // repris plus bas avec leur date exacte
            }
            if (isset($statuses[$status])) {
                $add($row['date_mod'], sprintf(__('Statut : %s', 'rapport'), $statuses[$status]));
            }
        }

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
        foreach (self::solutions($id) as $solution) {
            $add($solution['date'], __('Solution', 'rapport'), $solution['content']);
        }
        $add($f['solvedate'] ?? null, __('Résolution', 'rapport'));
        $add($f['closedate'] ?? null, __('Clôture du ticket', 'rapport'));

        usort($events, static fn($a, $b) => strcmp((string) $a[0], (string) $b[0]));

        return array_map(static fn($e) => [
            'date'   => substr((string) $e[0], 0, 10),
            'time'   => substr((string) $e[0], 11, 5),
            'action' => $e[1],
        ], $events);
    }

    /** Solutions du ticket. @return list<array{date: string, content: string, status: int}> */
    public static function solutions(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $solutions = [];
        foreach (
            $DB->request([
                'SELECT' => ['date_creation', 'content', 'status'],
                'FROM'   => 'glpi_itilsolutions',
                'WHERE'  => ['itemtype' => Ticket::class, 'items_id' => $tickets_id],
                'ORDER'  => ['date_creation ASC'],
            ]) as $row
        ) {
            $solutions[] = [
                'date'    => (string) $row['date_creation'],
                'content' => self::toText($row['content'] ?? ''),
                'status'  => (int) $row['status'],
            ];
        }
        return $solutions;
    }

    /**
     * Respect des engagements : temps autorisé (de l'ouverture du ticket à l'échéance)
     * et temps écoulé (jusqu'à la prise en charge / la résolution), comptés en heures
     * couvertes par le calendrier du SLA (24x7 sans calendrier).
     *
     * @return array{tto: ?array<string, mixed>, ttr: ?array<string, mixed>}
     */
    public static function slaInfo(Ticket $ticket): array
    {
        $f   = $ticket->fields;
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        return [
            'tto' => self::slaPart($ticket, SLM::TTO, $f['time_to_own'] ?? null, $f['takeintoaccountdate'] ?? null, 0, $now),
            'ttr' => self::slaPart($ticket, SLM::TTR, $f['time_to_resolve'] ?? null, $f['solvedate'] ?? null, (int) ($f['sla_waiting_duration'] ?? 0), $now),
        ];
    }

    /**
     * Délais d'un rapport figé, repris du ticket quand il a changé depuis : pris en charge, résolu
     * ou rouvert après la soumission. Un délai déjà terminé reste tel quel : le calendrier du SLA
     * a pu être modifié entre-temps.
     *
     * @param array<string, mixed> $frozen délais figés, voir slaInfo()
     * @return array{tto: ?array<string, mixed>, ttr: ?array<string, mixed>}
     */
    public static function currentSla(array $frozen, Ticket $ticket): array
    {
        $sla = self::slaInfo($ticket);
        foreach (['tto' => 'takeintoaccountdate', 'ttr' => 'solvedate'] as $kind => $field) {
            $done = (string) ($frozen[$kind]['done'] ?? '');
            if ($done !== '' && $done === (string) ($ticket->fields[$field] ?? '')) {
                $sla[$kind] = $frozen[$kind];
            }
        }
        return $sla;
    }

    /** @return array<string, mixed>|null */
    private static function slaPart(Ticket $ticket, int $slm_type, ?string $due, ?string $done, int $waiting, string $now): ?array
    {
        if (empty($due)) {
            return null;
        }
        $open = (string) $ticket->fields['date'];
        $end  = $done ?: $now;

        $calendars_id = (int) $ticket->getCalendar($slm_type);
        $calendar     = new Calendar();
        $has_calendar = $calendars_id > 0 && $calendar->getFromDB($calendars_id);
        $active       = static function (string $a, string $b) use ($has_calendar, $calendar): int {
            if (strtotime($b) <= strtotime($a)) {
                return 0;
            }
            return $has_calendar ? (int) $calendar->getActiveTimeBetween($a, $b) : strtotime($b) - strtotime($a);
        };

        // L'échéance est déjà repoussée des périodes d'attente : elles sont retirées des deux côtés.
        $allowed = max(0, $active($open, $due) - $waiting);
        $elapsed = max(0, $active($open, $end) - $waiting);

        if ($done) {
            $respected = strtotime($done) <= strtotime($due) ? 1 : 0;
        } else {
            $respected = strtotime($now) > strtotime($due) ? 0 : null; // null : en cours, dans les délais
        }

        return [
            'due'       => $due,
            'done'      => (string) ($done ?? ''),
            'allowed_h' => round($allowed / 3600, 2),
            'elapsed_h' => round($elapsed / 3600, 2),
            'respected' => $respected,
            'calendar'  => $has_calendar ? (string) $calendar->getName() : '24x7',
        ];
    }

    /**
     * Données automatiques d'un curatif (figées à la validation).
     *
     * @return array<string, mixed>
     */
    public static function curatifSnapshot(int $tickets_id): array
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return ['ticket' => ['id' => $tickets_id]];
        }
        $f = $ticket->fields;
        return [
            'ticket'    => [
                'id'                  => $tickets_id,
                'name'                => (string) $f['name'],
                'date'                => (string) $f['date'],
                'takeintoaccountdate' => (string) ($f['takeintoaccountdate'] ?? ''),
            ] + self::ticketState($tickets_id) + [
                'priority'            => (int) $f['priority'],
                'priority_label'      => Ticket::getPriorityName((int) $f['priority']),
                'type_label'          => Ticket::getTicketTypeName((int) $f['type']),
                'location'            => self::ticketLocation($ticket),
            ],
            'sla'       => self::slaInfo($ticket),
            'items'     => self::ticketItems($tickets_id),
            'solutions' => self::solutions($tickets_id),
        ];
    }

    /**
     * Résolution, clôture et statut du ticket : relus à la validation, qui clôt le ticket.
     *
     * @return array<string, int|string>
     */
    public static function ticketState(int $tickets_id): array
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return [];
        }
        $status = (int) $ticket->fields['status'];
        return [
            'solvedate'    => (string) ($ticket->fields['solvedate'] ?? ''),
            'closedate'    => (string) ($ticket->fields['closedate'] ?? ''),
            'status'       => $status,
            'status_label' => Ticket::getStatus($status),
        ];
    }

    // ------------------------------------------------------------------
    // Préventif
    // ------------------------------------------------------------------

    /**
     * Données pré-remplies d'un préventif : équipements du contrat, contrôles
     * standard actifs, technicien = rédacteur, mode « Sur site ».
     *
     * @return array<string, mixed>
     */
    public static function prefillPreventif(Contract $contract, int $client, string $start): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $year  = substr($start, 0, 4);
        $count = countElementsInTable(Report::getTable(), [
            'type'               => Report::TYPE_PREVENTIF,
            'contracts_id'       => $contract->getID(),
            'entities_id_client' => $client,
            ['date_begin' => ['>=', $year . '-01-01 00:00:00']],
            ['date_begin' => ['<=', $year . '-12-31 23:59:59']],
        ]);

        $controls = [];
        foreach (
            $DB->request([
                'FROM'  => ControlTemplate::getTable(),
                'WHERE' => ['is_active' => 1],
                'ORDER' => ['ranking ASC', 'id ASC'],
            ]) as $template
        ) {
            $controls[] = [
                'category'  => in_array($template['category'], Schema::CONTROL_CATEGORIES, true) ? $template['category'] : 'availability',
                'control'   => (string) $template['name'],
                'equipment' => '',
                'result'    => '',
                'comment'   => '',
            ];
        }

        return [
            'visit_number' => $count + 1,
            'planned_on'   => substr($start, 0, 10),
            'start'        => $start,
            'mode'         => 'onsite',
            'technicians'  => User::getFriendlyNameById((int) Session::getLoginUserID()),
            'equipments'   => self::contractEquipments($contract->getID(), $client),
            'controls'     => $controls,
        ];
    }

    /**
     * Équipements (« solutions ») actifs du contrat, avec leur site.
     * Pour un client final, seuls ses équipements (et ceux de ses entités parentes) sont repris.
     *
     * @return list<array{name: string, serial: string, location: string}>
     */
    public static function contractEquipments(int $contracts_id, int $client = 0): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $allowed = $client > 0
            ? array_merge([$client], array_map('intval', array_values(getAncestorsOf('glpi_entities', $client))))
            : null;

        $equipments = [];
        foreach (
            $DB->request([
                'FROM'  => 'glpi_contracts_items',
                'WHERE' => ['contracts_id' => $contracts_id],
                'ORDER' => ['itemtype ASC', 'items_id ASC'],
            ]) as $row
        ) {
            $item = getItemForItemtype((string) $row['itemtype']);
            if (!($item instanceof CommonDBTM) || !$item->getFromDB((int) $row['items_id'])) {
                continue;
            }
            if (!empty($item->fields['is_deleted']) || !empty($item->fields['is_template'])) {
                continue;
            }
            if ($allowed !== null && isset($item->fields['entities_id']) && !in_array((int) $item->fields['entities_id'], $allowed, true)) {
                continue;
            }
            $location     = (int) ($item->fields['locations_id'] ?? 0);
            $equipments[] = [
                'name'     => (string) $item->getName(),
                'serial'   => (string) ($item->fields['serial'] ?? ''),
                'location' => $location > 0 ? (string) \Dropdown::getDropdownName(Location::getTable(), $location, false, false, false) : '',
            ];
        }
        return $equipments;
    }

    // ------------------------------------------------------------------
    // Données communes
    // ------------------------------------------------------------------

    /**
     * Contrat, ESN, client final, marque : partie commune du figé.
     *
     * @return array<string, mixed>
     */
    public static function commonSnapshot(Report $report): array
    {
        $f        = $report->fields;
        $contract = new Contract();
        $has      = (int) $f['contracts_id'] > 0 && $contract->getFromDB((int) $f['contracts_id']);
        $esn      = (int) $f['entities_id_esn'];
        $client   = (int) $f['entities_id_client'];

        return [
            'contract'    => [
                'id'         => (int) $f['contracts_id'],
                'name'       => $has ? (string) $contract->fields['name'] : '',
                'num'        => $has ? (string) ($contract->fields['num'] ?? '') : '',
                'begin_date' => $has ? (string) ($contract->fields['begin_date'] ?? '') : '',
                'duration'   => $has ? (int) ($contract->fields['duration'] ?? 0) : 0,
            ],
            'esn'         => $esn > 0 ? EntityConfig::entityName($esn) : '',
            'client'      => $client > 0 ? EntityConfig::entityName($client) : '',
            'direct_sale' => $esn < 0,
            'brand'       => EntityConfig::branding($esn),
            'author'      => (int) $f['users_id'] > 0 ? User::getFriendlyNameById((int) $f['users_id']) : '',
        ];
    }

    // ------------------------------------------------------------------
    // Durées et périodes
    // ------------------------------------------------------------------

    /**
     * Durée saisie librement → minutes. « 2 h 50 », « 2h50 », « 45 min », « 1 j 3 h »,
     * « 1:30 » ; un nombre seul est compris en minutes.
     */
    public static function parseDuration(mixed $text): int
    {
        $text = mb_strtolower(trim((string) $text));
        if ($text === '') {
            return 0;
        }
        if (preg_match('/^(\d+):(\d{1,2})$/', $text, $m)) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(jours?|j|d|heures?|hrs?|h|minutes?|mins?|mn|m)?/u', $text, $matches, PREG_SET_ORDER);
        $minutes   = 0.0;
        $last_unit = '';
        foreach ($matches as $match) {
            $value = (float) str_replace(',', '.', $match[1]);
            $unit  = (string) ($match[2] ?? '');
            if ($unit === '') {
                // « 2 h 50 » : un nombre sans unité après des heures = des minutes ; après des jours = des heures.
                $unit = $last_unit === 'j' ? 'h' : 'm';
            }
            $unit = ($unit[0] === 'j' || $unit === 'd') ? 'j' : ($unit[0] === 'h' ? 'h' : 'm');
            $minutes += match ($unit) {
                'j'     => $value * 1440,
                'h'     => $value * 60,
                default => $value,
            };
            $last_unit = $unit;
        }
        return (int) round($minutes);
    }

    /** Minutes → « 2 h 50 ». */
    public static function formatMinutes(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 min';
        }
        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;
        if ($hours === 0) {
            return $rest . ' min';
        }
        return $rest > 0 ? sprintf('%d h %02d', $hours, $rest) : $hours . ' h';
    }

    /** Heures décimales → « 3 h 20 ». */
    public static function formatHours(?float $hours): string
    {
        return $hours === null ? '—' : self::formatMinutes((int) round($hours * 60));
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
        $end         = date('Y-m-t 23:59:59', (int) strtotime(sprintf('%04d-%02d-01', $year, $first_month + 2)));
        return [$begin, $end];
    }

    /**
     * Trimestre en cours et les 6 précédents.
     *
     * @return list<array{year: int, quarter: int, label: string}>
     */
    public static function selectableQuarters(): array
    {
        $year    = (int) date('Y');
        $quarter = (int) ceil((int) date('n') / 3);
        $list    = [];
        for ($i = 0; $i < 7; $i++) {
            $list[] = ['year' => $year, 'quarter' => $quarter, 'label' => sprintf('T%d %d', $quarter, $year)];
            if (--$quarter === 0) {
                $quarter = 4;
                $year--;
            }
        }
        return $list;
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
