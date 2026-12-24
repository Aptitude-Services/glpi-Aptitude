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
     * @return void
     */
    public static function send(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        $data = self::isActive() ? self::getData() : ['count' => 0, 'groups' => [], 'texts' => []];
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array{
     *     count: int,
     *     groups: list<array{title: string, icon: string, count: int, url: string, items: list<array{title: string, details: string, url: string}>}>,
     *     texts: array<string, string>
     * }
     */
    public static function getData(): array
    {
        $groups = [];
        $ids    = [];
        foreach (Session::getCurrentInterface() === 'helpdesk' ? self::clientGroups() : self::teamGroups() as $group) {
            $rows = self::getTickets($group['where']);
            if ($rows === []) {
                continue;
            }
            $ids += array_flip(array_column($rows, 'id'));
            $groups[] = [
                'title' => $group['title'],
                'icon'  => $group['icon'],
                'count' => count($rows),
                'url'   => $group['url'],
                'items' => array_map([self::class, 'describe'], array_slice($rows, 0, self::MAX_ITEMS)),
            ];
        }

        $count = count($ids);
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
            ],
        ];
    }

    /**
     * @return list<array{title: string, icon: string, url: string, where: array}>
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
            'title' => __('New tickets', 'custombranding'),
            'icon'  => 'ti-inbox',
            'url'   => self::listUrl([['field' => 12, 'searchtype' => 'equals', 'value' => CommonITILObject::INCOMING]]),
            'where' => [$table . '.status' => CommonITILObject::INCOMING],
        ]];
        if ($waiting !== []) {
            $groups[] = [
                'title' => __('Assigned to you, to take into account', 'custombranding'),
                'icon'  => 'ti-user-check',
                'url'   => $mine,
                'where' => [$table . '.id' => $waiting],
            ];
        }
        if ($replies !== []) {
            $groups[] = [
                'title' => __('Client replies', 'custombranding'),
                'icon'  => 'ti-message-circle',
                'url'   => $mine,
                'where' => [$table . '.id' => $replies],
            ];
        }
        return $groups;
    }

    /**
     * @return list<array{title: string, icon: string, url: string, where: array}>
     */
    private static function clientGroups(): array
    {
        return [[
            'title' => __('Pending tickets', 'custombranding'),
            'icon'  => 'ti-clock',
            'url'   => self::listUrl([['field' => 12, 'searchtype' => 'equals', 'value' => CommonITILObject::WAITING]]),
            'where' => [Ticket::getTable() . '.status' => CommonITILObject::WAITING],
        ]];
    }

    /**
     * Tickets non résolus assignés à l'utilisateur ou à l'un de ses groupes.
     *
     * @return array<int, array{status: int|string, takeintoaccount_delay_stat: int|string}> par identifiant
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
                'SELECT'     => [$table . '.id', $table . '.status', $table . '.takeintoaccount_delay_stat'],
                'DISTINCT'   => true,
                'FROM'       => $table,
                'INNER JOIN' => [$link => ['ON' => [$link => 'tickets_id', $table => 'id']]],
                'WHERE'      => [
                    $table . '.is_deleted'    => 0,
                    $table . '.status'        => Ticket::getNotSolvedStatusArray(),
                    $link . '.type'           => CommonITILActor::ASSIGN,
                    $link . '.' . key($who)   => reset($who),
                ] + getEntitiesRestrictCriteria($table),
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
     * @return int[]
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
            'SELECT'     => $followups . '.items_id',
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

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['items_id'];
        }
        return $ids;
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
        $criteria = PluginCustombrandingPortal::getBaseCriteria(['id', 'name', 'entities_id', 'date', 'date_mod'], $where);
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
