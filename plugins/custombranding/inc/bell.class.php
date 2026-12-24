<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/**
 * Cloche de l'en-tête, pour tous les profils (GLPI 12).
 *
 * Le portail self-service moderne a déjà la sienne (PluginCustombrandingPortal). Partout ailleurs,
 * celle-ci compte et liste ce qui attend l'utilisateur :
 *  - les nouveaux tickets, que personne n'a encore ;
 *  - ceux qui lui sont assignés (à lui ou à l'un de ses groupes) et qu'il n'a pas pris en charge ;
 *  - ses tickets où le demandeur ou un observateur a écrit le dernier.
 * Sur l'interface simplifiée, sans le portail : ses tickets en attente.
 *
 * Les tickets sont ceux que l'utilisateur voit dans la liste (mêmes droits, mêmes entités).
 *
 * Le chiffre ne compte que ce que l'utilisateur n'a pas encore vu (PluginCustombrandingBellread) :
 * ouvrir la cloche l'efface, les tickets y restent tant qu'ils attendent quelque chose.
 *
 * La page porte seulement une balise <meta> (texte et adresse) ; public/js/bell.js place la cloche
 * et demande son contenu à front/bell.php, sans ralentir l'affichage de la page.
 */
class PluginCustombrandingBell
{
    public const META_NAME = 'custombranding-bell';

    /** Tickets listés par rubrique. */
    private const MAX_ITEMS = 5;

    /** Tickets assignés examinés pour trouver les réponses des clients. */
    private const MAX_ASSIGNED = 500;

    /**
     * Balise de la page en cours (hook « add_header_tag »), vide si la cloche n'a rien à y faire.
     *
     * @return array<int, array{tag: string, properties: array<string, string>}>
     */
    public static function headerTags(): array
    {
        if (!PluginCustombrandingFormulabadge::isPageRequest() || !self::isActive()) {
            return [];
        }
        $json = json_encode([
            'url'   => PluginCustombrandingToolbox::getFrontUrl('bell.php'),
            'label' => __('Notifications'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? [] : [['tag' => 'meta', 'properties' => ['name' => self::META_NAME, 'content' => $json]]];
    }

    /**
     * @return bool utilisateur connecté qui peut voir des tickets, hors du portail moderne
     */
    public static function isActive(): bool
    {
        return PluginCustombrandingToolbox::isGlpi12OrLater()
            && Session::getLoginUserID() !== false
            && isset($_SESSION['glpiactiveprofile']['ticket'])
            && Ticket::canView()
            && !PluginCustombrandingPortal::isActive();
    }

    /**
     * Envoie le contenu de la cloche (front/bell.php).
     *
     * @param bool $read l'utilisateur vient de l'ouvrir : ce qu'elle contient est vu
     *
     * @return void
     */
    public static function send(bool $read = false): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        $data = ['count' => 0, 'groups' => [], 'texts' => []];
        if (self::isActive()) {
            $data = self::getData($read);
        } elseif ($read && PluginCustombrandingPortal::isActive()) {
            PluginCustombrandingBellread::markAsRead(PluginCustombrandingBellread::getUnread(self::getWaiting()));
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Tickets en attente d'un compte client : la cloche du portail.
     *
     * @return list<array{tickets_id: int, kind: string, state: string}>
     */
    public static function getWaiting(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $group    = self::clientGroups()[0];
        $criteria = PluginCustombrandingPortal::getBaseCriteria(['id', 'begin_waiting_date'], $group['where']);

        return self::toEntries($group, iterator_to_array($DB->request($criteria), false));
    }

    /**
     * @param array                      $group voir teamGroups() et clientGroups()
     * @param list<array<string, mixed>> $rows  tickets de la rubrique
     *
     * @return list<array{tickets_id: int, kind: string, state: string}> voir PluginCustombrandingBellread
     */
    private static function toEntries(array $group, array $rows): array
    {
        return array_map(static function (array $row) use ($group): array {
            $id    = (int) $row['id'];
            $state = $group['kind'] === 'waiting' ? $row['begin_waiting_date'] : ($group['states'][$id] ?? '');
            return ['tickets_id' => $id, 'kind' => $group['kind'], 'state' => (string) $state];
        }, array_values($rows));
    }

    /**
     * « count » : tickets pas encore vus, 0 si l'utilisateur vient d'ouvrir la cloche. « new » : ticket
     * qui n'avait pas été vu avant cette ouverture.
     *
     * @param bool $read l'utilisateur vient d'ouvrir la cloche
     *
     * @return array{
     *     count: int,
     *     groups: list<array{title: string, icon: string, count: int, url: string, items: list<array{title: string, details: string, url: string, new: bool}>}>,
     *     texts: array<string, string>
     * }
     */
    public static function getData(bool $read = false): array
    {
        $found   = [];
        $entries = [];
        foreach (Session::getCurrentInterface() === 'helpdesk' ? self::clientGroups() : self::teamGroups() as $group) {
            $rows = self::getTickets($group['where']);
            if ($rows !== []) {
                $found[] = $group + ['rows' => $rows];
                $entries = array_merge($entries, self::toEntries($group, $rows));
            }
        }

        $unread = PluginCustombrandingBellread::getUnread($entries);
        $new    = [];
        foreach ($unread as $entry) {
            $new[$entry['kind']][$entry['tickets_id']] = true;
        }
        $count = $read && PluginCustombrandingBellread::markAsRead($unread)
            ? 0
            : count(array_unique(array_column($unread, 'tickets_id')));

        $groups = [];
        foreach ($found as $group) {
            $items = [];
            foreach (array_slice($group['rows'], 0, self::MAX_ITEMS) as $row) {
                $items[] = self::describe($row) + ['new' => isset($new[$group['kind']][(int) $row['id']])];
            }
            $groups[] = [
                'title' => $group['title'],
                'icon'  => $group['icon'],
                'count' => count($group['rows']),
                'url'   => $group['url'],
                'items' => $items,
            ];
        }

        return [
            'count'  => $count,
            'groups' => $groups,
            'texts'  => [
                'title'   => __('Notifications'),
                'summary' => $count > 0
                    ? sprintf(_n('%d ticket to look at', '%d tickets to look at', $count, 'custombranding'), $count)
                    : __('Nothing new', 'custombranding'),
                'empty'   => __('Nothing to handle: you are up to date.', 'custombranding'),
                'all'     => __('Show all'),
                'new'     => __('New'),
            ],
        ];
    }

    /**
     * « kind » et « states » (par ticket) : voir PluginCustombrandingBellread.
     *
     * @return list<array{kind: string, states?: array<int, int>, title: string, icon: string, url: string, where: array}>
     */
    private static function teamGroups(): array
    {
        $table    = Ticket::getTable();
        $assigned = self::getAssigned();
        $replies  = self::getRepliedTickets(array_keys($assigned));
        $waiting  = array_keys(array_filter($assigned, static function (array $ticket): bool {
            return (int) $ticket['takeintoaccount_delay_stat'] === 0
                && in_array((int) $ticket['status'], [CommonITILObject::ASSIGNED, CommonITILObject::PLANNED], true);
        }));

        $mine = self::listUrl([
            ['field' => 5, 'searchtype' => 'equals', 'value' => Session::getLoginUserID()],
            ['field' => 12, 'searchtype' => 'equals', 'value' => 'notold'],
        ]);

        $groups = [[
            'kind'  => 'new',
            'title' => __('New tickets', 'custombranding'),
            'icon'  => 'ti-inbox',
            'url'   => self::listUrl([['field' => 12, 'searchtype' => 'equals', 'value' => CommonITILObject::INCOMING]]),
            'where' => [$table . '.status' => CommonITILObject::INCOMING],
        ]];
        if ($waiting !== []) {
            $groups[] = [
                'kind'   => 'assigned',
                'states' => array_column($assigned, 'links_id', 'id'),
                'title'  => __('Assigned to you, to take into account', 'custombranding'),
                'icon'   => 'ti-user-check',
                'url'    => $mine,
                'where'  => [$table . '.id' => $waiting],
            ];
        }
        if ($replies !== []) {
            $groups[] = [
                'kind'   => 'reply',
                'states' => $replies,
                'title'  => __('Client replies', 'custombranding'),
                'icon'   => 'ti-message-circle',
                'url'    => $mine,
                'where'  => [$table . '.id' => array_keys($replies)],
            ];
        }
        return $groups;
    }

    /**
     * @return list<array{kind: string, title: string, icon: string, url: string, where: array}>
     */
    private static function clientGroups(): array
    {
        return [[
            'kind'  => 'waiting',
            'title' => __('Pending tickets', 'custombranding'),
            'icon'  => 'ti-clock',
            'url'   => self::listUrl([['field' => 12, 'searchtype' => 'equals', 'value' => CommonITILObject::WAITING]]),
            'where' => [Ticket::getTable() . '.status' => CommonITILObject::WAITING],
        ]];
    }

    /**
     * Tickets non résolus assignés à l'utilisateur ou à l'un de ses groupes.
     *
     * « links_id » : l'attribution elle-même (la dernière), différente si le ticket est rendu puis redonné.
     *
     * @return array<int, array{id: int|string, status: int|string, takeintoaccount_delay_stat: int|string, links_id: int|string}> par identifiant
     */
    private static function getAssigned(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table  = Ticket::getTable();
        $actors = [
            'glpi_tickets_users'  => ['users_id' => (int) Session::getLoginUserID()],
            'glpi_groups_tickets' => ['groups_id' => $_SESSION['glpigroups'] ?? []],
        ];

        $tickets = [];
        foreach ($actors as $link => $who) {
            if (reset($who) === []) {
                continue;
            }
            $criteria = [
                'SELECT'     => [$table . '.id', $table . '.status', $table . '.takeintoaccount_delay_stat', 'MAX' => $link . '.id AS links_id'],
                'FROM'       => $table,
                'INNER JOIN' => [$link => ['ON' => [$link => 'tickets_id', $table => 'id']]],
                'WHERE'      => [
                    $table . '.is_deleted'    => 0,
                    $table . '.status'        => Ticket::getNotSolvedStatusArray(),
                    $link . '.type'           => CommonITILActor::ASSIGN,
                    $link . '.' . key($who)   => reset($who),
                ] + getEntitiesRestrictCriteria($table),
                'GROUPBY'    => [$table . '.id', $table . '.status', $table . '.takeintoaccount_delay_stat'],
                'ORDER'      => [$table . '.id DESC'],
                'LIMIT'      => self::MAX_ASSIGNED,
            ];
            foreach ($DB->request($criteria) as $row) {
                $tickets[(int) $row['id']] = $row;
            }
        }
        return $tickets;
    }

    /**
     * Parmi ces tickets, ceux dont le dernier suivi public vient d'un demandeur ou d'un observateur.
     *
     * @param int[] $tickets_ids
     *
     * @return array<int, int> identifiant du ticket => dernier suivi public
     */
    private static function getRepliedTickets(array $tickets_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($tickets_ids === []) {
            return [];
        }

        $last = [];
        foreach (
            $DB->request([
                'SELECT'  => ['items_id', 'MAX' => 'id AS last_id'],
                'FROM'    => ITILFollowup::getTable(),
                'WHERE'   => ['itemtype' => Ticket::class, 'items_id' => $tickets_ids, 'is_private' => 0],
                'GROUPBY' => 'items_id',
            ]) as $row
        ) {
            $last[] = (int) $row['last_id'];
        }
        if ($last === []) {
            return [];
        }

        $followups = ITILFollowup::getTable();
        $rows      = $DB->request([
            'SELECT'     => [$followups . '.items_id', $followups . '.id'],
            'DISTINCT'   => true,
            'FROM'       => $followups,
            'INNER JOIN' => [
                'glpi_tickets_users' => [
                    'ON' => ['glpi_tickets_users' => 'tickets_id', $followups => 'items_id'],
                ],
            ],
            'WHERE'      => [
                $followups . '.id'        => $last,
                'glpi_tickets_users.type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER],
                ['NOT' => [$followups . '.users_id' => (int) Session::getLoginUserID()]],
                new \Glpi\DBAL\QueryExpression(
                    $DB->quoteName('glpi_tickets_users.users_id') . ' = ' . $DB->quoteName($followups . '.users_id')
                ),
            ],
        ]);

        $replies = [];
        foreach ($rows as $row) {
            $replies[(int) $row['items_id']] = (int) $row['id'];
        }
        return $replies;
    }

    /**
     * Tickets que l'utilisateur voit, les plus récemment modifiés d'abord.
     *
     * @param array $where
     *
     * @return list<array<string, mixed>>
     */
    private static function getTickets(array $where): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table    = Ticket::getTable();
        $criteria = PluginCustombrandingPortal::getBaseCriteria(['id', 'name', 'entities_id', 'date', 'date_mod', 'begin_waiting_date'], $where);
        $criteria['ORDER'] = [$table . '.date_mod DESC', $table . '.id DESC'];
        $criteria['LIMIT'] = self::MAX_ASSIGNED;

        return array_values(iterator_to_array($DB->request($criteria), false));
    }

    /**
     * @param array<string, mixed> $ticket
     *
     * @return array{title: string, details: string, url: string}
     */
    private static function describe(array $ticket): array
    {
        $id        = (int) $ticket['id'];
        $reference = PluginCustombrandingTicketref::get($id);
        $title     = trim((string) $ticket['name']);

        $details = [$reference !== '' ? $reference : '#' . $id];
        // Notre équipe suit plusieurs clients : elle a besoin de savoir lequel.
        if (!PluginCustombrandingClientaccount::seesClientView()) {
            $entity    = Entity::getById((int) $ticket['entities_id']);
            $details[] = $entity instanceof Entity ? (string) $entity->fields['name'] : '';
        }
        $details[] = (string) Html::convDateTime((string) $ticket['date_mod']);

        return [
            'title'   => $title !== '' ? $title : sprintf(__('Ticket %s', 'custombranding'), $details[0]),
            'details' => implode(' · ', array_filter($details)),
            'url'     => Ticket::getFormURLWithID($id),
        ];
    }

    /**
     * Liste des tickets de GLPI, avec ces critères.
     *
     * @param array<int, array{field: int, searchtype: string, value: mixed}> $criteria
     *
     * @return string
     */
    private static function listUrl(array $criteria): string
    {
        foreach ($criteria as &$criterion) {
            $criterion['link'] = 'AND';
        }
        unset($criterion);

        return Ticket::getSearchURL() . '?' . http_build_query(['reset' => 'reset', 'criteria' => $criteria], '', '&', PHP_QUERY_RFC3986);
    }
}
