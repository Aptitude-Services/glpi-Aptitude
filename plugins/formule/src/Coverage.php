<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use Calendar;
use Contract;
use Entity;
use Glpi\Urgency;
use ITILFollowup;
use Session;
use SLM;
use Ticket;

/**
 * Ce que la formule pilote sur les tickets :
 *  - contrat du ticket déduit de l'équipement mentionné (voir ItemContract) ;
 *  - critère de règle « Formule du contrat » (contrat → formule) pour affecter
 *    les SLA TTO/TTR par priorité avec les règles métier natives ;
 *  - blocage d'un ticket client hors des heures couvertes (calendrier du SLM
 *    de la formule) ; un technicien peut le créer, le ticket est marqué ;
 *  - ouverture en P3 ou P4 seulement ; passage en P2/P1 avec justification.
 *
 * Correspondance des priorités GLPI : P1 = 5 (très haute) ou 6 (majeure),
 * P2 = 4 (haute), P3 = 3 (moyenne), P4 = 2 (basse).
 */
final class Coverage
{
    public const RULE_CRITERION = '_plugin_formule_contracttypes_id';

    /** Priorité GLPI maximale à l'ouverture (3 = moyenne = P3). */
    public const MAX_OPENING_PRIORITY = 3;

    private const ESCALATION_FIELD = '_plugin_formule_escalation_reason';
    private const OUT_FLAG         = '_plugin_formule_out_of_coverage';

    /**
     * Client (interface simplifiée) : urgence Moyenne (P3) ou Basse (P4) seulement.
     *
     * Réduit pour la requête en cours le masque des urgences : la question
     * « Urgence » des formulaires n'affiche que ces deux choix, et une autre
     * valeur envoyée à la création du ticket est ramenée à Moyenne par GLPI.
     * L'interface standard (techniciens) garde toutes les urgences.
     */
    public static function restrictClientUrgency(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (Session::getCurrentInterface() !== 'helpdesk') {
            return;
        }
        $CFG_GLPI['urgency_mask'] = (1 << Urgency::MEDIUM->value) | (1 << Urgency::LOW->value);
    }

    // ---------------------------------------------------------------------
    // Contrat et formule d'un ticket
    // ---------------------------------------------------------------------

    /**
     * Contrat du ticket : choisi dans le formulaire, déjà lié (modification),
     * ou contrat par défaut de l'entité (paramètre natif des entités).
     */
    public static function contractIdForTicketInput(array $input): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ((array) ($input['_contracts_id'] ?? []) as $id) {
            if ((int) $id > 0) {
                return (int) $id;
            }
        }

        if ((int) ($input['id'] ?? 0) > 0) {
            $row = $DB->request([
                'SELECT' => 'contracts_id',
                'FROM'   => 'glpi_tickets_contracts',
                'WHERE'  => ['tickets_id' => (int) $input['id']],
                'LIMIT'  => 1,
            ])->current();
            if ($row) {
                return (int) $row['contracts_id'];
            }
        }

        if (isset($input['entities_id'])) {
            return Entity::getDefaultContract((int) $input['entities_id']);
        }
        return 0;
    }

    public static function contractTypeForTicketInput(array $input): int
    {
        $contracts_id = self::contractIdForTicketInput($input);
        $contract = new Contract();
        return $contracts_id > 0 && $contract->getFromDB($contracts_id)
            ? (int) $contract->fields['contracttypes_id']
            : 0;
    }

    /**
     * Calendrier de couverture : celui du SLM de la formule.
     *
     * @return int|null id du calendrier, 0 = 24x7, null = pas de formule (aucun contrôle)
     */
    public static function calendarIdForTicketInput(array $input): ?int
    {
        $formula = Formula::getForContractType(self::contractTypeForTicketInput($input));
        $slm = new SLM();
        if ($formula === null || !$slm->getFromDB((int) $formula['slms_id'])) {
            return null;
        }
        if (!empty($slm->fields['use_ticket_calendar'])) {
            return (int) Entity::getUsedConfig('calendars_strategy', (int) ($input['entities_id'] ?? 0), 'calendars_id', 0);
        }
        return (int) $slm->fields['calendars_id'];
    }

    public static function isCovered(array $input, ?int $timestamp = null): bool
    {
        $calendars_id = self::calendarIdForTicketInput($input);
        if ($calendars_id === null || $calendars_id === 0) {
            return true; // pas de formule, ou couverture 24x7
        }
        $calendar = new Calendar();
        if (!$calendar->getFromDB($calendars_id)) {
            return true;
        }
        // Pendant la pause, le ticket est accepté : son délai démarre à la reprise.
        $timestamp ??= time();
        return $calendar->isAWorkingHour($timestamp)
            || (SlaObjective::isBreak($calendars_id, $timestamp) && !$calendar->isHoliday(date('Y-m-d', $timestamp)));
    }

    // ---------------------------------------------------------------------
    // Hooks du ticket
    // ---------------------------------------------------------------------

    public static function preAddTicket(Ticket $ticket): void
    {
        if (!is_array($ticket->input)) {
            return;
        }

        // 0) Contrat d'un autre client écarté, puis contrat déduit de l'équipement mentionné
        //    (onglet « Éléments » du contrat).
        $ticket->input = ItemContract::completeTicketInput(ItemContract::keepOwnContracts($ticket->input));

        // 1) Couverture.
        if (!self::isCovered($ticket->input)) {
            if (Session::getCurrentInterface() === 'helpdesk') {
                Session::addMessageAfterRedirect(
                    __('Votre contrat ne couvre pas cette plage horaire : le ticket ne peut pas être ouvert maintenant. Contactez votre interlocuteur Aptitude en cas d\'urgence.', 'formule'),
                    false,
                    ERROR
                );
                $ticket->input = false;
                return;
            }
            // Technicien, collecteur de mails, API : accepté mais marqué.
            $ticket->input[self::OUT_FLAG] = 1;
            if (Session::getCurrentInterface() === 'central') {
                Session::addMessageAfterRedirect(__('Ticket ouvert hors couverture du contrat.', 'formule'), false, WARNING);
            }
        }

        // 2) Ouverture en P3/P4. La priorité calculée par la matrice urgence × impact
        //    l'est après ce hook : la limiter aussi dans Configuration > Assistance.
        if (isset($ticket->input['priority']) && (int) $ticket->input['priority'] > self::MAX_OPENING_PRIORITY) {
            $ticket->input['priority'] = self::MAX_OPENING_PRIORITY;
            Session::addMessageAfterRedirect(
                __('Un ticket s\'ouvre en P3 ou P4 : priorité ramenée à P3. P2 et P1 s\'obtiennent par escalade justifiée.', 'formule'),
                false,
                WARNING
            );
        }
    }

    /**
     * Passage en P2/P1 : refusé sans justification d'escalade.
     *
     * Le contrôle porte sur la priorité que GLPI va enregistrer, y compris celle
     * qu'il recalcule depuis l'urgence et l'impact. En cas de refus, l'urgence et
     * l'impact saisis sont aussi abandonnés, sinon GLPI recalculerait la même
     * priorité juste après ce hook.
     */
    public static function preUpdateTicket(Ticket $ticket): void
    {
        if (!is_array($ticket->input)) {
            return;
        }

        $ticket->input = ItemContract::keepOwnContracts($ticket->input, (int) ($ticket->fields['entities_id'] ?? 0));

        $new = self::priorityAfterUpdate($ticket);
        if ($new === null) {
            return;
        }

        $old = (int) ($ticket->fields['priority'] ?? 0);
        if ($new <= self::MAX_OPENING_PRIORITY || $new <= $old) {
            return;
        }

        if (trim((string) ($ticket->input[self::ESCALATION_FIELD] ?? '')) === '') {
            Session::addMessageAfterRedirect(
                __('Passage en P2/P1 refusé : saisissez la justification de l\'escalade.', 'formule'),
                false,
                ERROR
            );
            unset($ticket->input['priority'], $ticket->input['urgency'], $ticket->input['impact']);
        }
    }

    /**
     * Priorité qu'aura le ticket après la mise à jour, ou null si elle ne change pas.
     *
     * Reprend la règle de Ticket::prepareInputForUpdate(), appelé après le hook
     * pre_item_update : si l'urgence ou l'impact change, GLPI recalcule la
     * priorité, sauf si l'utilisateur a le droit « Modifier la priorité » et
     * envoie lui-même une priorité.
     */
    private static function priorityAfterUpdate(Ticket $ticket): ?int
    {
        $input  = $ticket->input;
        $fields = $ticket->fields;

        $urgency_changed = isset($input['urgency']) && (int) $input['urgency'] !== (int) ($fields['urgency'] ?? 0);
        $impact_changed  = isset($input['impact']) && (int) $input['impact'] !== (int) ($fields['impact'] ?? 0);
        $can_priority    = Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY);

        if (($urgency_changed || $impact_changed) && (!$can_priority || !isset($input['priority']))) {
            return (int) Ticket::computePriority(
                (int) ($input['urgency'] ?? $fields['urgency'] ?? 0),
                (int) ($input['impact'] ?? $fields['impact'] ?? 0)
            );
        }

        return isset($input['priority']) ? (int) $input['priority'] : null;
    }

    public static function afterAddTicket(Ticket $ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!empty($ticket->input[self::OUT_FLAG])) {
            $DB->insert('glpi_plugin_formule_tickets', [
                'tickets_id'         => $ticket->getID(),
                'is_out_of_coverage' => 1,
            ]);
        }
    }

    /**
     * Trace la justification d'escalade en suivi privé.
     */
    public static function afterUpdateTicket(Ticket $ticket): void
    {
        $reason = trim((string) ($ticket->input[self::ESCALATION_FIELD] ?? ''));
        if ($reason === '' || !in_array('priority', $ticket->updates ?? [], true)) {
            return;
        }

        $followup = new ITILFollowup();
        $followup->add([
            'itemtype'   => Ticket::class,
            'items_id'   => $ticket->getID(),
            'is_private' => 1,
            'content'    => '<p><strong>' . htmlescape(sprintf(
                __('Escalade en %s – justification :', 'formule'),
                Ticket::getPriorityName((int) $ticket->fields['priority'])
            )) . '</strong></p><p>' . nl2br(htmlescape($reason)) . '</p>',
        ]);
    }

    // ---------------------------------------------------------------------
    // Affichage dans le ticket
    // ---------------------------------------------------------------------

    public static function isOutOfCoverage(int $tickets_id): bool
    {
        return countElementsInTable('glpi_plugin_formule_tickets', [
            'tickets_id'         => $tickets_id,
            'is_out_of_coverage' => 1,
        ]) > 0;
    }

    /**
     * Hook pre_item_form : bandeau « hors couverture ».
     */
    public static function showBanner(array $params): void
    {
        $item = $params['item'] ?? null;
        if (!$item instanceof Ticket || $item->isNewItem() || !self::isOutOfCoverage($item->getID())) {
            return;
        }
        echo '<div class="alert alert-warning mb-2"><i class="ti ti-clock-off me-1"></i>'
            . htmlescape(__('Ticket ouvert hors couverture du contrat.', 'formule')) . '</div>';
    }

    /**
     * Hook post_item_form : champ de justification d'escalade (techniciens).
     * À vérifier dans l'interface : le champ doit être dans le formulaire du ticket.
     */
    public static function showEscalationField(array $params): void
    {
        $item = $params['item'] ?? null;
        if (
            !$item instanceof Ticket
            || $item->isNewItem()
            || Session::getCurrentInterface() !== 'central'
            || !$item->canUpdateItem()
        ) {
            return;
        }
        $id = 'formule_escalation_' . $item->getID();
        echo '<div class="mb-2"><label class="form-label" for="' . $id . '">'
            . htmlescape(__('Justification d\'escalade (obligatoire pour passer en P2/P1)', 'formule')) . '</label>'
            . '<textarea class="form-control" rows="2" id="' . $id . '" name="' . self::ESCALATION_FIELD . '"></textarea></div>';
    }
}
