<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use Contract;
use Session;
use Ticket;
use Ticket_Contract;

/**
 * Forfait de tickets d'un contrat : chaque ticket rattaché au contrat (le plus souvent par son
 * équipement) en consomme un. Le client est averti quand il crée le dernier, puis ne peut plus en
 * créer. Notre équipe peut toujours en créer un, et il compte aussi.
 *
 *  - Forfait : celui saisi sur le contrat, sinon celui de sa formule ; vide des deux côtés = illimité.
 *  - Tickets comptés : ceux rattachés au contrat, hors corbeille, ouverts depuis le début du contrat
 *    ou, en tacite reconduction, depuis son dernier renouvellement.
 */
final class TicketQuota
{
    /**
     * @param array<string, mixed> $contract champs du contrat
     *
     * @return int|null null = illimité
     */
    public static function getLimit(array $contract): ?int
    {
        $offer = new ContractOffer();
        $own   = $offer->getFromDBByCrit(['contracts_id' => (int) $contract['id']])
            ? $offer->fields['ticket_quota']
            : null;
        $limit = $own ?? self::getFormulaLimit($contract);
        return $limit === null ? null : (int) $limit;
    }

    /**
     * @param array<string, mixed> $contract champs du contrat
     *
     * @return int|null null = illimité
     */
    public static function getFormulaLimit(array $contract): ?int
    {
        $limit = Formula::getForContractType((int) $contract['contracttypes_id'])['ticket_quota'] ?? null;
        return $limit === null ? null : (int) $limit;
    }

    /**
     * Nombre de tickets déjà consommés. Sans date de début ou sans durée, tous les tickets du contrat
     * comptent.
     *
     * @param array<string, mixed> $contract champs du contrat
     */
    public static function countTickets(array $contract): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $links   = Ticket_Contract::getTable();
        $tickets = Ticket::getTable();
        $where   = ["$links.contracts_id" => (int) $contract['id'], "$tickets.is_deleted" => 0];
        $begin   = ContractStatus::firstDay($contract);
        if ($begin !== null) {
            $where["$tickets.date"] = ['>=', $begin . ' 00:00:00'];
        }

        $row = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => $links,
            'INNER JOIN' => [$tickets => ['ON' => [$links => 'tickets_id', $tickets => 'id']]],
            'WHERE'      => $where,
        ])->current();
        return (int) $row['cpt'];
    }

    /**
     * Le forfait est-il épuisé ?
     *
     * @param array<string, mixed> $contract champs du contrat
     */
    public static function isReached(array $contract): bool
    {
        $limit = self::getLimit($contract);
        return $limit !== null && self::countTickets($contract) >= $limit;
    }

    /**
     * Hook « pre_item_add » du ticket, le contrat de l'équipement étant déjà trouvé
     * (Coverage::preAddTicket) : création refusée au client dont le forfait est épuisé.
     */
    public static function preAddTicket(Ticket $ticket): void
    {
        if (!is_array($ticket->input) || !self::isClientSession()) {
            return;
        }

        $input = $ticket->input + ['entities_id' => Session::getActiveEntity()];
        $ids   = array_filter(array_map('intval', (array) ($input['_contracts_id'] ?? [])), static fn(int $id): bool => $id > 0)
            ?: [Coverage::contractIdForTicketInput($input)];
        foreach ($ids as $contracts_id) {
            $contract = new Contract();
            if ($contracts_id > 0 && $contract->getFromDB($contracts_id) && self::isReached($contract->fields)) {
                // Texte sans HTML ni apostrophe : le formulaire du portail l'échappe lui-même.
                Session::addMessageAfterRedirect(
                    sprintf(
                        __('Vous avez atteint la limite du nombre de tickets de votre contrat (%d). Vous ne pouvez plus en créer. Contactez votre interlocuteur Aptitude.', 'formule'),
                        (int) self::getLimit($contract->fields)
                    ),
                    false,
                    ERROR
                );
                $ticket->input = false;
                return;
            }
        }
    }

    /**
     * Hook « item_add » du ticket, ses contrats étant déjà rattachés : prévient le client qui vient
     * de créer le dernier ticket de son forfait.
     */
    public static function afterAddTicket(Ticket $ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::isClientSession()) {
            return;
        }

        $links = $DB->request([
            'SELECT' => 'contracts_id',
            'FROM'   => Ticket_Contract::getTable(),
            'WHERE'  => ['tickets_id' => $ticket->getID()],
        ]);
        foreach ($links as $link) {
            $contract = new Contract();
            if ($contract->getFromDB((int) $link['contracts_id']) && self::isReached($contract->fields)) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('Votre ticket est bien enregistré. Vous avez atteint la limite du nombre de tickets de votre contrat (%d) : vous ne pourrez plus en créer.', 'formule'),
                        (int) self::getLimit($contract->fields)
                    )),
                    false,
                    WARNING
                );
            }
        }
    }

    /** Le compte connecté est celui d'un client (pas une tâche automatique ni notre équipe). */
    private static function isClientSession(): bool
    {
        return Session::getCurrentInterface() === 'helpdesk' || ClientAccount::isClient();
    }
}
