<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDBTM;
use Glpi\DBAL\QueryExpression;
use Session;
use Ticket_Contract;

/**
 * Contrat d'un ticket déduit de ses équipements.
 *
 * Un contrat liste les équipements qu'il couvre (onglet natif « Éléments » du
 * contrat, table glpi_contracts_items). Quand un ticket mentionne un de ces
 * équipements, il est rattaché à ce contrat sans que personne ait à le choisir :
 *  - à la création (hook pre_item_add du ticket) : le contrat est placé dans
 *    `_contracts_id`, avant le contrat par défaut de l'entité et avant les
 *    règles métier, qui affectent donc les SLA de la bonne formule ;
 *  - quand un équipement est ajouté plus tard à un ticket qui n'a pas encore
 *    de contrat (hook item_add de Item_Ticket).
 *
 * Un contrat choisi à la main reste prioritaire.
 */
final class ItemContract
{
    /**
     * Contrat qui couvre l'un des équipements, pour un ticket de l'entité donnée.
     *
     * Contrats retenus : non supprimés, pas des gabarits, non échus (un contrat
     * sans date de début ou sans durée n'a pas d'échéance connue : il est gardé),
     * placés dans l'entité du ticket ou dans une entité parente avec récursivité.
     * Si plusieurs conviennent : celui de l'entité du ticket, puis le plus récent.
     *
     * @param array<mixed> $items itemtype => [ids], format de l'entrée `items_id` d'un ticket
     */
    public static function forItems(array $items, int $entities_id): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $or = [];
        foreach ($items as $itemtype => $ids) {
            if (!is_string($itemtype) || !(getItemForItemtype($itemtype) instanceof CommonDBTM)) {
                continue;
            }
            $ids = array_values(array_filter(array_map('intval', (array) $ids), static fn(int $id) => $id > 0));
            if ($ids !== []) {
                $or[] = ['glpi_contracts_items.itemtype' => $itemtype, 'glpi_contracts_items.items_id' => $ids];
            }
        }
        if ($or === []) {
            return 0;
        }

        $rows = $DB->request([
            'SELECT'     => ['glpi_contracts.id', 'glpi_contracts.entities_id', 'glpi_contracts.begin_date'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => [
                'glpi_contracts' => [
                    'ON' => ['glpi_contracts_items' => 'contracts_id', 'glpi_contracts' => 'id'],
                ],
            ],
            'WHERE'      => [['OR' => $or], ...self::runningCriteria($entities_id)],
        ]);

        $best = null;
        foreach ($rows as $row) {
            $key = [
                (int) $row['entities_id'] === $entities_id ? 1 : 0,
                (string) ($row['begin_date'] ?? ''),
                (int) $row['id'],
            ];
            if ($best === null || $key > $best['key']) {
                $best = ['key' => $key, 'id' => (int) $row['id']];
            }
        }

        return $best['id'] ?? 0;
    }

    /**
     * Contrats utilisables pour un ticket de cette entité : non supprimés, pas des gabarits, non
     * échus, placés dans l'entité ou dans une entité parente avec récursivité.
     *
     * @return array<mixed> critères sur la table glpi_contracts
     */
    public static function runningCriteria(int $entities_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ancestors = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id)));
        $entity_criteria = [['glpi_contracts.entities_id' => $entities_id]];
        if ($ancestors !== []) {
            $entity_criteria[] = ['glpi_contracts.entities_id' => $ancestors, 'glpi_contracts.is_recursive' => 1];
        }

        return [
            'glpi_contracts.is_deleted'  => 0,
            'glpi_contracts.is_template' => 0,
            ['OR' => $entity_criteria],
            ['OR' => [
                'glpi_contracts.renewal'    => 1,
                'glpi_contracts.begin_date' => null,
                'glpi_contracts.duration'   => 0,
                new QueryExpression(
                    'DATE_ADD(' . $DB->quoteName('glpi_contracts.begin_date') . ', INTERVAL '
                    . $DB->quoteName('glpi_contracts.duration') . ' MONTH) >= CURDATE()'
                ),
            ]],
        ];
    }

    /**
     * Hook pre_item_add du ticket : contrat de l'équipement si aucun contrat
     * n'a été choisi. À appeler avant le contrôle de couverture.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function completeTicketInput(array $input): array
    {
        foreach ((array) ($input['_contracts_id'] ?? []) as $id) {
            if ((int) $id > 0) {
                return $input; // contrat choisi à la main
            }
        }
        if (empty($input['items_id']) || !is_array($input['items_id'])) {
            return $input;
        }

        $entities_id = isset($input['entities_id'])
            ? (int) $input['entities_id']
            : (Session::getLoginUserID() !== false ? Session::getActiveEntity() : null);
        if ($entities_id === null) {
            return $input;
        }

        $contracts_id = self::forItems($input['items_id'], $entities_id);
        if ($contracts_id > 0) {
            $input['_contracts_id'] = $contracts_id;
        }
        return $input;
    }

    /**
     * Hook item_add de Item_Ticket : un équipement est ajouté à un ticket.
     * Si le ticket n'a encore aucun contrat, il prend celui de l'équipement.
     * (À la création, les contrats du ticket sont liés avant ses équipements :
     * un ticket créé avec un équipement couvert a déjà son contrat ici.)
     */
    public static function afterItemLinked(\Item_Ticket $link): void
    {
        $tickets_id = (int) ($link->fields['tickets_id'] ?? 0);
        $itemtype   = (string) ($link->fields['itemtype'] ?? '');
        $items_id   = (int) ($link->fields['items_id'] ?? 0);
        if ($tickets_id <= 0 || $itemtype === '' || $items_id <= 0) {
            return;
        }
        if (countElementsInTable(Ticket_Contract::getTable(), ['tickets_id' => $tickets_id]) > 0) {
            return;
        }

        $ticket = new \Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return;
        }

        $contracts_id = self::forItems([$itemtype => [$items_id]], (int) $ticket->fields['entities_id']);
        if ($contracts_id > 0) {
            (new Ticket_Contract())->add([
                'tickets_id'   => $tickets_id,
                'contracts_id' => $contracts_id,
            ]);
        }
    }

    /**
     * Contrat d'un ticket existant : celui qui y est lié, sinon celui qui couvre
     * un de ses équipements, sinon le contrat par défaut de son entité.
     */
    public static function forTicket(int $tickets_id): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $linked = $DB->request([
            'SELECT' => ['contracts_id'],
            'FROM'   => Ticket_Contract::getTable(),
            'WHERE'  => ['tickets_id' => $tickets_id],
            'ORDER'  => ['id ASC'],
            'LIMIT'  => 1,
        ])->current();
        if ($linked) {
            return (int) $linked['contracts_id'];
        }

        $ticket = new \Ticket();
        return $ticket->getFromDB($tickets_id) ? self::forUnlinkedTicket($ticket) : 0;
    }

    /**
     * Contrat dont relève un ticket sans contrat lié : celui qui couvre un de ses équipements,
     * sinon le contrat par défaut de son entité. 0 si aucun.
     */
    public static function forUnlinkedTicket(\Ticket $ticket): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $items = [];
        foreach ($DB->request(['FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $ticket->getID()]]) as $row) {
            $items[(string) $row['itemtype']][] = (int) $row['items_id'];
        }
        $entities_id = (int) $ticket->fields['entities_id'];

        return self::forItems($items, $entities_id) ?: \Entity::getDefaultContract($entities_id);
    }
}
