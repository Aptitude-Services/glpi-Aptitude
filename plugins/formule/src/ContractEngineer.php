<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonITILActor;
use CommonITILObject;
use Contract;
use Glpi\Application\View\TemplateRenderer;
use Log;
use NotificationEvent;
use Profile_User;
use Session;
use Ticket;
use Ticket_Contract;
use Ticket_User;
use User;

/**
 * Ingénieurs responsables d'un contrat : table glpi_plugin_formule_contractengineers. Un contrat
 * peut en avoir plusieurs, un ingénieur peut avoir plusieurs contrats.
 *
 * Ils sont assignés d'office aux tickets de leurs contrats, et prévenus par la notification GLPI
 * « Nouvel utilisateur dans les assignés » :
 *  - à la création du ticket : ingénieurs des contrats liés, sinon de celui de l'équipement, sinon
 *    du contrat par défaut de l'entité. Sans contrat connu : ceux de tous les contrats en cours de
 *    l'entité ;
 *  - quand un contrat est ajouté à un ticket. Si personne ne l'a encore pris en charge, les
 *    ingénieurs des autres contrats en sont retirés ;
 *  - quand les ingénieurs d'un contrat changent, pour ses tickets non résolus.
 *
 * À la création, le formulaire de l'équipe ne demande pas l'ingénieur : le champ « Attribué à », où
 * GLPI met d'office la personne qui crée le ticket, est retiré.
 *
 * Le ticket passe « En cours (attribué) », mais n'est pas compté comme pris en charge : le délai de
 * réponse court jusqu'à ce que l'ingénieur agisse.
 *
 * Qui voit quoi se règle dans les profils (plugin custombranding, « Ses tickets seulement »).
 */
final class ContractEngineer
{
    public const TABLE = 'glpi_plugin_formule_contractengineers';

    /** Colonne « Responsable » de la liste des contrats, absente pour un compte client. */
    public const SEARCH_ENGINEERS = 31521;

    /** Champ caché du formulaire de création sans « Attribué à ». */
    private const FORM_FIELD = '_plugin_formule_contract_engineers';

    /** Ticket en cours de création : ses contrats sont liés avant ses équipements et ses acteurs. */
    private static bool $creating_ticket = false;

    /**
     * Contrats dont les tickets doivent suivre un changement d'ingénieurs.
     *
     * @var array<int, array{added: list<int>, removed: list<int>}>
     */
    private static array $pending = [];

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * @return list<int> identifiants des ingénieurs d'un contrat
     */
    public static function getForContract(int $contracts_id): array
    {
        return $contracts_id > 0 ? self::getForContracts(['contracts_id' => $contracts_id]) : [];
    }

    /**
     * @param array<mixed> $where
     *
     * @return list<int>
     */
    private static function getForContracts(array $where): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => 'users_id', 'DISTINCT' => true, 'FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'users_id']) as $row) {
            $ids[] = (int) $row['users_id'];
        }
        return $ids;
    }

    /**
     * Utilisateurs qui peuvent être responsables : actifs, de notre équipe (habilités sur l'entité
     * racine) et avec un profil qui peut se voir attribuer des tickets.
     *
     * @return array<int, string> identifiant => nom affiché, par nom
     */
    public static function getChoices(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        $rows  = $DB->request([
            'SELECT'     => 'glpi_users.id',
            'DISTINCT'   => true,
            'FROM'       => 'glpi_users',
            'INNER JOIN' => [
                'glpi_profiles_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']],
                'glpi_profilerights'  => ['ON' => ['glpi_profilerights' => 'profiles_id', 'glpi_profiles_users' => 'profiles_id']],
            ],
            'WHERE'      => [
                'glpi_users.is_active'      => 1,
                'glpi_users.is_deleted'     => 0,
                'glpi_profilerights.name'   => 'ticket',
                'glpi_profilerights.rights' => ['&', Ticket::OWN],
            ],
        ]);
        foreach ($rows as $row) {
            if (!ClientAccount::isClientUser((int) $row['id'])) {
                $names[(int) $row['id']] = getUserName((int) $row['id']);
            }
        }
        natcasesort($names);
        return $names;
    }

    /**
     * Ingénieurs à qui revient un ticket. Un compte désactivé ou supprimé est ignoré.
     *
     * @param list<int> $contracts_ids contrats dont relève le ticket
     *
     * @return list<int>
     */
    private static function getActiveForContracts(array $contracts_ids): array
    {
        $engineers = $contracts_ids === [] ? [] : self::getForContracts(['contracts_id' => $contracts_ids]);

        return $engineers === [] ? [] : array_map('intval', array_column(iterator_to_array(self::activeUsers($engineers), false), 'id'));
    }

    /**
     * Contrats dont relève un ticket : ceux qui y sont liés, sinon celui de son équipement ou de son
     * entité, sinon tous les contrats en cours de l'entité.
     *
     * @return list<int>
     */
    private static function getContractIds(Ticket $ticket): array
    {
        $linked = self::getLinkedContractIds($ticket->getID());
        if ($linked !== []) {
            return $linked;
        }
        $contracts_id = ItemContract::forUnlinkedTicket($ticket);

        return $contracts_id > 0 ? [$contracts_id] : self::getRunningContractIds((int) $ticket->fields['entities_id']);
    }

    /**
     * @return list<int>
     */
    private static function getLinkedContractIds(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request(['SELECT' => 'contracts_id', 'FROM' => Ticket_Contract::getTable(), 'WHERE' => ['tickets_id' => $tickets_id]]);

        return array_map('intval', array_column(iterator_to_array($rows, false), 'contracts_id'));
    }

    /**
     * @return list<int>
     */
    private static function getRunningContractIds(int $entities_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT' => 'glpi_contracts.id',
            'FROM'   => Contract::getTable(),
            'WHERE'  => ItemContract::runningCriteria($entities_id),
        ]);

        return array_map('intval', array_column(iterator_to_array($rows, false), 'id'));
    }

    /**
     * @param list<int> $users_ids
     */
    private static function activeUsers(array $users_ids): \DBmysqlIterator
    {
        /** @var \DBmysql $DB */
        global $DB;

        return $DB->request([
            'SELECT' => 'id',
            'FROM'   => User::getTable(),
            'WHERE'  => ['id' => $users_ids, 'is_active' => 1, 'is_deleted' => 0],
            'ORDER'  => 'id',
        ]);
    }

    // ---------------------------------------------------------------------
    // Fiche du contrat
    // ---------------------------------------------------------------------

    /**
     * Désigner un responsable donne accès à des tickets : réservé à ceux qui voient tous les
     * tickets. Un ingénieur limité aux siens ne s'attribue donc pas le contrat d'un autre.
     */
    public static function canEdit(): bool
    {
        return !ClientAccount::isClient()
            && Contract::canUpdate()
            && Session::haveRight(Ticket::$rightname, Ticket::READALL);
    }

    /**
     * Champ de la fiche contrat.
     *
     * @param mixed $posted saisie d'une création refusée, gardée
     *
     * @return array{can_edit: bool, selected: list<int>, choices: array<int, string>, names: string, warning: string}
     */
    public static function getFormData(int $contracts_id, mixed $posted = null): array
    {
        $selected = $posted === null ? self::getForContract($contracts_id) : self::sanitize($posted);
        $names    = [];
        foreach ($selected as $users_id) {
            $names[$users_id] = getUserName($users_id);
        }
        $can_edit = self::canEdit();

        return [
            'can_edit' => $can_edit,
            'selected' => $selected,
            // Un responsable qui n'est plus proposé (désactivé…) reste visible, pour être retiré.
            'choices'  => $can_edit ? self::getChoices() + $names : [],
            'names'    => implode(', ', $names),
            'warning'  => $can_edit ? self::getWarning($contracts_id, $selected) : '',
        ];
    }

    /**
     * Ce qui empêche les ingénieurs du contrat de recevoir ses tickets.
     *
     * @param list<int> $selected
     */
    private static function getWarning(int $contracts_id, array $selected): string
    {
        if ($contracts_id > 0 && ($selected === [] || self::getActiveForContracts([$contracts_id]) === [])) {
            return __('Aucun ingénieur responsable actif : les tickets de ce contrat ne sont assignés à personne, et un ingénieur limité à ses tickets ne les voit pas.', 'formule');
        }
        $closed = self::getWithoutAccess($contracts_id, $selected);
        if ($closed !== []) {
            return sprintf(
                __('Pas d\'accès à ce client : %s. Être responsable ne donne aucun droit : dans l\'onglet Habilitations de l\'utilisateur, ajoutez son profil sur ce client, ou sur l\'entité racine avec « Récursif » à Oui.', 'formule'),
                implode(', ', array_map(static fn(int $id): string => getUserName($id), $closed))
            );
        }
        return self::getNotificationWarning();
    }

    /**
     * Responsables dont aucun profil qui traite des tickets n'est habilité sur l'entité du contrat.
     *
     * @param list<int> $users_ids
     *
     * @return list<int>
     */
    private static function getWithoutAccess(int $contracts_id, array $users_ids): array
    {
        $contract = Contract::getById($contracts_id);
        if (!$contract instanceof Contract) {
            return [];
        }
        $entities_id = (int) $contract->fields['entities_id'];

        return array_values(array_filter(
            $users_ids,
            static fn(int $id): bool => !in_array(
                $entities_id,
                array_map('intval', Profile_User::getUserEntitiesForRight($id, Ticket::$rightname, Ticket::OWN)),
                true
            )
        ));
    }

    /**
     * Ce qui empêche GLPI de prévenir un ingénieur assigné.
     */
    private static function getNotificationWarning(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (empty($CFG_GLPI['use_notifications'])) {
            return __('Les notifications de GLPI sont désactivées : les ingénieurs seront assignés aux tickets, mais pas prévenus (Configuration > Notifications).', 'formule');
        }
        $active = countElementsInTable(
            ['glpi_notifications', 'glpi_notificationtargets'],
            [
                'glpi_notifications.itemtype'       => Ticket::class,
                'glpi_notifications.event'          => 'assign_user',
                'glpi_notifications.is_active'      => 1,
                'glpi_notificationtargets.type'     => \Notification::USER_TYPE,
                'glpi_notificationtargets.items_id' => \Notification::ASSIGN_TECH,
                new \Glpi\DBAL\QueryExpression('`glpi_notificationtargets`.`notifications_id` = `glpi_notifications`.`id`'),
            ]
        );
        return $active > 0
            ? ''
            : __('Aucune notification active ne prévient l\'utilisateur assigné à un ticket (Configuration > Notifications, événement « Nouvel utilisateur dans les assignés »).', 'formule');
    }

    /**
     * @return list<int>
     */
    private static function sanitize(mixed $posted): array
    {
        $ids = array_filter(array_map('intval', is_array($posted) ? $posted : []), static fn(int $id): bool => $id > 0);
        return array_values(array_unique($ids));
    }

    /**
     * Enregistre les ingénieurs choisis dans la fiche contrat. Les tickets suivent avec
     * syncTickets(), une fois le contrat lui-même enregistré.
     *
     * @param mixed $posted liste d'identifiants, ou chaîne vide quand rien n'est choisi
     */
    public static function save(int $contracts_id, mixed $posted): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($contracts_id <= 0 || !self::canEdit()) {
            return;
        }
        $current = self::getForContract($contracts_id);
        // Seulement des utilisateurs proposés, ou déjà responsables.
        $wanted  = array_values(array_intersect(self::sanitize($posted), array_merge(array_keys(self::getChoices()), $current)));
        $added   = array_diff($wanted, $current);
        $removed = array_diff($current, $wanted);
        if ($added === [] && $removed === []) {
            return;
        }

        foreach ($added as $users_id) {
            $DB->insert(self::TABLE, ['contracts_id' => $contracts_id, 'users_id' => $users_id]);
        }
        if ($removed !== []) {
            $DB->delete(self::TABLE, ['contracts_id' => $contracts_id, 'users_id' => array_values($removed)]);
        }

        // Ligne retirée de l'historique vu par un client (PluginCustombrandingContractprivacy::isClosedHistory()).
        $names = implode(', ', array_map(static fn(int $id): string => getUserName($id), $wanted));
        Log::history($contracts_id, Contract::class, [
            0,
            '',
            sprintf(__('Responsable : %s', 'formule'), $names !== '' ? $names : __('aucun', 'formule')),
        ], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);

        self::$pending[$contracts_id] = ['added' => array_values($added), 'removed' => array_values($removed)];
    }

    /**
     * Avant l'enregistrement d'un contrat : ses tickets dépendent de ses dates et de ses entités, qui
     * changent peut-être en même temps que ses ingénieurs. Ils suivent donc au hook « item_update »,
     * que GLPI n'appelle que si un champ natif change : la date de modification en est un.
     */
    public static function syncTicketsAfterUpdate(Contract $contract): void
    {
        if (!isset(self::$pending[$contract->getID()])) {
            return;
        }
        $now = $_SESSION['glpi_currenttime'];
        if ($contract->fields['date_mod'] === $now) {
            self::syncTickets($contract->getID());
        } else {
            $contract->input['date_mod'] = $now;
        }
    }

    /**
     * Les ingénieurs d'un contrat ont changé : ses tickets non résolus suivent. Personne n'est
     * prévenu : un message par ticket en cours serait trop.
     */
    public static function syncTickets(int $contracts_id): void
    {
        $change = self::$pending[$contracts_id] ?? null;
        unset(self::$pending[$contracts_id]);
        if ($change === null) {
            return;
        }

        $changed = 0;
        foreach (self::getOpenTicketIds($contracts_id) as $tickets_id) {
            $ticket = new Ticket();
            if (!$ticket->getFromDB($tickets_id)) {
                continue;
            }
            $contracts_ids = self::getContractIds($ticket);
            if (!in_array($contracts_id, $contracts_ids, true)) {
                continue; // ticket sans contrat lié, qui relève d'un autre contrat
            }
            // Seulement les nouveaux : un ingénieur retiré d'un ticket à la main n'y revient pas.
            $wanted     = self::getActiveForContracts($contracts_ids);
            $is_added   = self::addAssignees($ticket, array_values(array_intersect($wanted, $change['added'])), false);
            $is_removed = self::removeAssignees($ticket, array_values(array_diff($change['removed'], $wanted)));
            $changed   += $is_added || $is_removed ? 1 : 0;
        }
        if ($changed > 0) {
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                _n('Ingénieurs mis à jour sur %d ticket en cours.', 'Ingénieurs mis à jour sur %d tickets en cours.', $changed, 'formule'),
                $changed
            )));
        }
    }

    public static function purgeContract(Contract $contract): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, ['contracts_id' => $contract->getID()]);
    }

    public static function purgeUser(User $user): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, ['users_id' => $user->getID()]);
    }

    // ---------------------------------------------------------------------
    // Tickets
    // ---------------------------------------------------------------------

    /**
     * Hook « post_item_form » d'un nouveau ticket, interface standard : « Attribué à » laisse place à
     * une explication. Il reste si le gabarit de ticket le rend obligatoire.
     *
     * @param array<string, mixed> $params ['item' => objet affiché, 'options' => options de la fiche]
     */
    public static function showInTicketForm(array $params): void
    {
        $ticket  = $params['item'] ?? null;
        $options = is_array($params['options'] ?? null) ? $params['options'] : [];
        if (
            !$ticket instanceof Ticket
            || !$ticket->isNewItem()
            || !empty($options['template_preview'])
            || Session::getCurrentInterface() !== 'central'
        ) {
            return;
        }
        $template = $ticket->getITILTemplateToUse(
            0,
            (int) ($options['type'] ?? Ticket::INCIDENT_TYPE),
            (int) ($options['itilcategories_id'] ?? 0),
            (int) ($options['entities_id'] ?? Session::getActiveEntity())
        );
        if ($template->isMandatoryField('_users_id_assign')) {
            return;
        }
        TemplateRenderer::getInstance()->display('@formule/ticket_engineer.html.twig', ['field' => self::FORM_FIELD]);
    }

    /** Hook « pre_item_add » du ticket. */
    public static function beforeAddTicket(Ticket $ticket): void
    {
        self::$creating_ticket = is_array($ticket->input);
        if (self::$creating_ticket && !empty($ticket->input[self::FORM_FIELD])) {
            // Personne n'a été choisi : seulement le créateur, mis d'office par GLPI. Un groupe ou un
            // fournisseur vient du gabarit de ticket.
            $assigned = $ticket->input['_actors']['assign'] ?? null;
            if (is_array($assigned)) {
                $ticket->input['_actors']['assign'] = array_values(array_filter(
                    $assigned,
                    static fn(mixed $actor): bool => is_array($actor) && ($actor['itemtype'] ?? '') !== User::class
                ));
            }
            unset($ticket->input['_users_id_assign'], $ticket->input['_users_id_assign_notif']);
        }
    }

    /** Ticket en cours de création : les contrats qu'on y lie viennent de lui. */
    public static function isCreatingTicket(): bool
    {
        return self::$creating_ticket;
    }

    /** Hook « item_add » du ticket : contrats, équipements et acteurs sont enregistrés. */
    public static function afterAddTicket(Ticket $ticket): void
    {
        self::$creating_ticket = false;
        self::assign($ticket->getID());
    }

    /** Hook « item_add » de Ticket_Contract : contrat ajouté à un ticket qui existe déjà. */
    public static function afterContractLinked(Ticket_Contract $link): void
    {
        if (self::$creating_ticket) {
            return;
        }
        $tickets_id = (int) ($link->fields['tickets_id'] ?? 0);
        // Premier contrat du ticket : il a pu être donné aux ingénieurs de tous ceux de l'entité.
        $ticket = new Ticket();
        $former = count(self::getLinkedContractIds($tickets_id)) === 1 && $ticket->getFromDB($tickets_id)
            ? self::getActiveForContracts(self::getRunningContractIds((int) $ticket->fields['entities_id']))
            : [];
        self::assign($tickets_id, $former);
    }

    /**
     * Hook « item_purge » de Ticket_Contract : contrat retiré d'un ticket. S'il n'en reste aucun,
     * rien ne change avant que le bon contrat soit choisi.
     */
    public static function afterContractUnlinked(Ticket_Contract $link): void
    {
        $tickets_id = (int) ($link->fields['tickets_id'] ?? 0);
        if (self::getLinkedContractIds($tickets_id) !== []) {
            self::assign($tickets_id, self::getForContract((int) ($link->fields['contracts_id'] ?? 0)));
        }
    }

    /**
     * Assigne à un ticket non résolu les ingénieurs à qui il revient, et les prévient.
     *
     * @param list<int> $former ingénieurs à retirer s'il ne leur revient plus et si personne ne l'a
     *                          encore pris en charge
     */
    private static function assign(int $tickets_id, array $former = []): void
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id) || !self::isOpen($ticket)) {
            return;
        }
        $wanted = self::getActiveForContracts(self::getContractIds($ticket));
        self::addAssignees($ticket, $wanted, true);
        if ($wanted !== [] && !$ticket->isAlreadyTakenIntoAccount()) {
            self::removeAssignees($ticket, array_values(array_diff($former, $wanted)));
        }
    }

    private static function isOpen(Ticket $ticket): bool
    {
        return empty($ticket->fields['is_deleted'])
            && in_array((int) $ticket->fields['status'], Ticket::getNotSolvedStatusArray(), true);
    }

    /**
     * @return array<int, int> utilisateurs assignés : identifiant => identifiant du lien
     */
    private static function getAssignees(int $tickets_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $assignees = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'users_id'],
                'FROM'   => Ticket_User::getTable(),
                'WHERE'  => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::ASSIGN, 'users_id' => ['>', 0]],
            ]) as $row
        ) {
            $assignees[(int) $row['users_id']] = (int) $row['id'];
        }
        return $assignees;
    }

    /**
     * @param list<int> $users_ids
     *
     * @return bool quelqu'un a été ajouté
     */
    private static function addAssignees(Ticket $ticket, array $users_ids, bool $notify): bool
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $tickets_id = $ticket->getID();
        $added      = false;
        foreach (array_diff($users_ids, array_keys(self::getAssignees($tickets_id))) as $users_id) {
            // Assignation d'office : ni prise en charge, ni une notification par ingénieur.
            $added = (new Ticket_User())->add([
                'tickets_id'                      => $tickets_id,
                'users_id'                        => $users_id,
                'type'                            => CommonITILActor::ASSIGN,
                '_do_not_compute_takeintoaccount' => true,
                '_from_object'                    => true,
                '_disablenotif'                   => true,
            ]) !== false || $added;
        }
        if (!$added) {
            return false;
        }

        if (in_array((int) $ticket->fields['status'], $ticket->getNewStatusArray(), true)) {
            // Au nom du système : un demandeur n'a pas le droit de modifier le ticket, et GLPI
            // retirerait de sa demande les deux dernières consignes.
            $update = static fn(): bool => (new Ticket())->update([
                'id'                              => $tickets_id,
                'status'                          => CommonITILObject::ASSIGNED,
                '_from_assignment'                => true,
                '_do_not_compute_takeintoaccount' => true,
                '_disablenotif'                   => true,
            ]);
            Session::isRightChecksDisabled() ? $update() : Session::callAsSystem($update);
        }
        if ($notify && !empty($CFG_GLPI['use_notifications']) && $ticket->getFromDB($tickets_id)) {
            NotificationEvent::raiseEvent('assign_user', $ticket);
        }
        return true;
    }

    /**
     * Retire des ingénieurs d'un ticket, sauf s'il ne resterait personne.
     *
     * @param list<int> $users_ids
     *
     * @return bool quelqu'un a été retiré
     */
    private static function removeAssignees(Ticket $ticket, array $users_ids): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $assignees = self::getAssignees($ticket->getID());
        $leaving   = array_intersect_key($assignees, array_flip($users_ids));
        if ($leaving === [] || count($leaving) === count($assignees)) {
            return false;
        }

        // GLPI compte le retrait d'un assigné comme une prise en charge du ticket par celui qui le
        // fait. Un ticket qui paraît déjà pris en charge n'est pas touché.
        $is_untaken = !$ticket->isAlreadyTakenIntoAccount();
        $where      = ['id' => $ticket->getID()];
        if ($is_untaken) {
            $DB->update(Ticket::getTable(), ['takeintoaccount_delay_stat' => 1], $where);
        }
        try {
            foreach ($leaving as $links_id) {
                (new Ticket_User())->delete(['id' => $links_id, '_disablenotif' => true]);
            }
        } finally {
            if ($is_untaken) {
                $DB->update(Ticket::getTable(), ['takeintoaccount_delay_stat' => 0], $where);
            }
        }
        return true;
    }

    /**
     * Tickets non résolus qu'un changement d'ingénieurs peut concerner : ceux du contrat, et ceux de
     * ses entités qui n'ont pas de contrat lié.
     *
     * @return list<int>
     */
    private static function getOpenTicketIds(int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $contract = new Contract();
        if (!$contract->getFromDB($contracts_id) || !empty($contract->fields['is_template'])) {
            return [];
        }
        $entities_id = (int) $contract->fields['entities_id'];
        $entities    = empty($contract->fields['is_recursive']) ? [$entities_id] : getSonsOf('glpi_entities', $entities_id);

        $ids  = [];
        $rows = $DB->request([
            'SELECT'    => 'glpi_tickets.id',
            'DISTINCT'  => true,
            'FROM'      => 'glpi_tickets',
            'LEFT JOIN' => ['glpi_tickets_contracts' => ['ON' => ['glpi_tickets_contracts' => 'tickets_id', 'glpi_tickets' => 'id']]],
            'WHERE'     => [
                'glpi_tickets.is_deleted' => 0,
                'glpi_tickets.status'     => Ticket::getNotSolvedStatusArray(),
                'OR'                      => [
                    ['glpi_tickets_contracts.contracts_id' => $contracts_id],
                    ['glpi_tickets_contracts.id' => null, 'glpi_tickets.entities_id' => array_values($entities)],
                ],
            ],
            'ORDER'     => 'glpi_tickets.id',
        ]);
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    // ---------------------------------------------------------------------
    // Liste des contrats
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public static function getSearchOption(): array
    {
        return [
            'id'            => self::SEARCH_ENGINEERS,
            'table'         => User::getTable(),
            'field'         => 'name',
            'linkfield'     => 'users_id',
            'name'          => __('Responsable', 'formule'),
            'datatype'      => 'dropdown',
            'right'         => 'own_ticket',
            'forcegroupby'  => true,
            'massiveaction' => false,
            'nometa'        => true,
            'joinparams'    => ['beforejoin' => ['table' => self::TABLE, 'joinparams' => ['jointype' => 'child']]],
        ];
    }
}
