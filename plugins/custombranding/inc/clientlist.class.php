<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Clients d'un ingénieur, pour « Un client à la fois » (PluginCustombrandingClientspace).
 *
 * Un client est une entité où l'ingénieur est responsable d'un contrat (plugin formule), ou, à
 * défaut, où un ticket non clos lui est assigné (à lui ou à l'un de ses groupes) :
 *  - ses sous-entités (des sites) en font partie, sauf si l'une d'elles a son propre contrat :
 *    c'est alors un autre client, et chacune se visite à part ;
 *  - l'entité racine est à part, sans ses sous-entités.
 *
 * Chaque client garde la même couleur partout et pour tout le monde. Les couleurs sont dans
 * public/css/clientspace.css ; la clé « client_tones » de la configuration retient le numéro de
 * chacun : {"<id de l'entité>": numéro}.
 */
class PluginCustombrandingClientlist
{
    public const TONES_KEY = 'client_tones';

    /** Nombre de couleurs de public/css/clientspace.css (« data-tone » de 1 à 10). */
    private const TONES = 10;

    /** Un contrat qui se termine dans ce délai est signalé, comme sur le tableau de bord. */
    private const ENDING_DAYS = 60;

    /** Mots qui commencent le nom de beaucoup de clients : l'initiale est celle du mot suivant. */
    private const COMMON_WORDS = '/^(?:client|soci[ée]t[ée]|entreprise|groupe|sarl|sas|sa|ste)\s+(?=\S)/iu';

    /** @var array<int, array{id: int, recursive: bool, name: string, letter: string, tone: int, contracts: list<array{name: string, days: int|null}>}>|null */
    private static $clients = null;

    /** @var list<array{name: string, contracts: list<string>}> rempli par getAll() */
    private static $unreachable = [];

    // ---------------------------------------------------------------------------------------
    // Clients
    // ---------------------------------------------------------------------------------------

    /**
     * Clients de l'utilisateur connecté, par nom.
     *
     * « days » : jours avant la fin du contrat (négatif s'il est terminé), null s'il n'a pas de
     * fin ou s'il est reconduit.
     *
     * @return array<int, array{id: int, recursive: bool, name: string, letter: string, tone: int, contracts: list<array{name: string, days: int|null}>}>
     */
    public static function getAll(): array
    {
        if (self::$clients !== null) {
            return self::$clients;
        }

        $contracts = self::getContracts();
        $spaces    = [];
        if ($contracts !== []) {
            $with_contract = self::getEntitiesWithContract();
            foreach (array_keys($contracts) as $id) {
                $others      = array_diff(self::getEntities($id, true), [$id]);
                $spaces[$id] = $id !== 0 && array_intersect($others, $with_contract) === [];
            }
        }
        foreach (self::getTicketEntities() as $id) {
            if (!isset($spaces[$id]) && !self::isCovered($id, $spaces)) {
                $spaces[$id] = false;
            }
        }

        $clients = [];
        $names   = self::getNames(array_keys($spaces));
        foreach ($spaces as $id => $recursive) {
            $recursive = $recursive && self::isAllowed($id, true);
            if (isset($names[$id]) && ($recursive || self::isAllowed($id, false))) {
                $clients[$id] = [
                    'id'        => $id,
                    'recursive' => $recursive,
                    'name'      => $names[$id],
                    'letter'    => self::getLetter($names[$id]),
                    'tone'      => 1,
                    'contracts' => $contracts[$id] ?? [],
                ];
            } elseif (isset($names[$id], $contracts[$id])) {
                self::$unreachable[] = ['name' => $names[$id], 'contracts' => array_column($contracts[$id], 'name')];
            }
        }
        uasort($clients, static function (array $a, array $b): int {
            return strnatcasecmp($a['name'], $b['name']);
        });
        foreach (self::getTones(array_keys($clients)) as $id => $tone) {
            $clients[$id]['tone'] = $tone;
        }

        return self::$clients = $clients;
    }

    /**
     * Clients dont l'utilisateur est responsable d'un contrat, mais où son profil n'est pas habilité :
     * le champ « Responsable » d'un contrat ne donne aucun droit.
     *
     * @return list<array{name: string, contracts: list<string>}>
     */
    public static function getUnreachable(): array
    {
        self::getAll();
        return self::$unreachable;
    }

    /**
     * @param int $entities_id
     *
     * @return array|null client dont fait partie cette entité (voir getAll()), null si aucun
     */
    public static function findFor(int $entities_id): ?array
    {
        $clients = self::getAll();
        if (isset($clients[$entities_id])) {
            return $clients[$entities_id];
        }
        foreach ($clients as $id => $client) {
            if ($client['recursive'] && in_array($entities_id, self::getEntities($id, true), true)) {
                return $client;
            }
        }
        return null;
    }

    /**
     * Contrats dont l'utilisateur est responsable, par entité.
     *
     * @return array<int, list<array{name: string, days: int|null}>>
     */
    private static function getContracts(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = Contract::getTable();
        $links = PluginCustombrandingTeamcontracts::getEngineersTable();
        $rows  = $DB->request([
            'SELECT'     => [
                $table . '.id',
                $table . '.name',
                $table . '.entities_id',
                $table . '.renewal',
                new \Glpi\DBAL\QueryExpression(
                    'DATEDIFF(DATE_ADD(' . $DB->quoteName($table . '.begin_date') . ', INTERVAL ' . $DB->quoteName($table . '.duration') . ' MONTH), CURDATE())',
                    'days'
                ),
                $table . '.duration',
            ],
            'FROM'       => $table,
            'INNER JOIN' => [$links => ['ON' => [$links => 'contracts_id', $table => 'id']]],
            'WHERE'      => [
                $links . '.users_id'    => (int) Session::getLoginUserID(),
                $table . '.is_deleted'  => 0,
                $table . '.is_template' => 0,
            ],
            'ORDER'      => [$table . '.name', $table . '.id'],
        ]);

        $contracts = [];
        foreach ($rows as $row) {
            $name = trim((string) $row['name']);
            $ends = $row['days'] !== null && (int) $row['duration'] > 0
                && (int) $row['renewal'] !== Contract::RENEWAL_TACIT;
            $contracts[(int) $row['entities_id']][] = [
                'name' => $name !== '' ? $name : sprintf(__('%1$s (%2$s)'), Contract::getTypeName(1), (int) $row['id']),
                'days' => $ends ? (int) $row['days'] : null,
            ];
        }
        return $contracts;
    }

    /**
     * @return int[] entités qui ont leur propre contrat, quel qu'en soit le responsable
     */
    private static function getEntitiesWithContract(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT'   => 'entities_id',
            'DISTINCT' => true,
            'FROM'     => Contract::getTable(),
            'WHERE'    => ['is_deleted' => 0, 'is_template' => 0],
        ]);
        return array_map('intval', array_column(iterator_to_array($rows, false), 'entities_id'));
    }

    /**
     * @return int[] entités où un ticket non clos est assigné à l'utilisateur ou à l'un de ses groupes
     */
    private static function getTicketEntities(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table  = Ticket::getTable();
        $actors = [
            Ticket_User::getTable()  => ['users_id' => (int) Session::getLoginUserID()],
            Group_Ticket::getTable() => ['groups_id' => $_SESSION['glpigroups'] ?? []],
        ];

        $ids = [];
        foreach ($actors as $link => $who) {
            if (reset($who) === []) {
                continue;
            }
            $rows = $DB->request([
                'SELECT'     => $table . '.entities_id',
                'DISTINCT'   => true,
                'FROM'       => $table,
                'INNER JOIN' => [$link => ['ON' => [$link => 'tickets_id', $table => 'id']]],
                'WHERE'      => [
                    $table . '.is_deleted'  => 0,
                    ['NOT' => [$table . '.status' => Ticket::getClosedStatusArray()]],
                    $link . '.type'         => CommonITILActor::ASSIGN,
                    $link . '.' . key($who) => reset($who),
                ],
            ]);
            foreach ($rows as $row) {
                $ids[(int) $row['entities_id']] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * @param int              $entities_id
     * @param array<int, bool> $spaces      entité => avec ses sous-entités
     *
     * @return bool l'entité est un site d'un client déjà connu
     */
    private static function isCovered(int $entities_id, array $spaces): bool
    {
        foreach (getAncestorsOf('glpi_entities', $entities_id) as $parent) {
            if (!empty($spaces[(int) $parent])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Même contrôle que GLPI au changement d'entité (Session::changeActiveEntities()).
     *
     * @param int  $entities_id
     * @param bool $recursive
     *
     * @return bool
     */
    private static function isAllowed(int $entities_id, bool $recursive): bool
    {
        $parents = array_map('intval', getAncestorsOf('glpi_entities', $entities_id));
        foreach ($_SESSION['glpiactiveprofile']['entities'] ?? [] as $right) {
            $id = (int) $right['id'];
            if (
                ($id === $entities_id && (!$recursive || $right['is_recursive']))
                || ($right['is_recursive'] && in_array($id, $parents, true))
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int  $entities_id
     * @param bool $recursive
     *
     * @return int[]
     */
    private static function getEntities(int $entities_id, bool $recursive): array
    {
        return $recursive
            ? array_map('intval', array_values(getSonsOf('glpi_entities', $entities_id)))
            : [$entities_id];
    }

    // ---------------------------------------------------------------------------------------
    // Nom, initiale, couleur
    // ---------------------------------------------------------------------------------------

    /**
     * Nom de chaque entité. Deux entités du même nom (le « Siège » de deux clients) sont précédées
     * de celui de leur entité parente.
     *
     * @param int[] $ids
     *
     * @return array<int, string>
     */
    private static function getNames(array $ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($ids === []) {
            return [];
        }
        $names = [];
        $paths = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'completename'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $names[(int) $row['id']] = trim((string) $row['name']);
            $paths[(int) $row['id']] = implode(' – ', array_slice(explode(' > ', (string) $row['completename']), -2));
        }
        $counts = array_count_values(array_map('mb_strtolower', $names));
        foreach ($names as $id => $name) {
            if ($counts[mb_strtolower($name)] > 1) {
                $names[$id] = $paths[$id];
            }
        }
        return $names;
    }

    /**
     * @param string $name
     *
     * @return string
     */
    private static function getLetter(string $name): string
    {
        $name = (string) preg_replace(self::COMMON_WORDS, '', $name);
        return preg_match('/[\p{L}\p{N}]/u', $name, $match) === 1 ? mb_strtoupper($match[0]) : '?';
    }

    /**
     * Numéro de couleur de chaque client. Un nouveau client reçoit la couleur la moins portée par
     * les autres clients de l'utilisateur, puis par tous.
     *
     * @param int[] $ids
     *
     * @return array<int, int> entité => numéro, de 1 à TONES
     */
    private static function getTones(array $ids): array
    {
        $stored = json_decode(PluginCustombrandingConfig::get(self::TONES_KEY), true);
        $stored = is_array($stored)
            ? array_filter(array_map('intval', $stored), static function (int $tone): bool {
                return $tone >= 1 && $tone <= self::TONES;
            })
            : [];

        $new = array_diff($ids, array_keys($stored));
        if ($new !== []) {
            $free = array_fill(1, self::TONES, 0);
            $used = array_count_values($stored) + $free;
            $mine = array_count_values(array_intersect_key($stored, array_flip($ids))) + $free;
            foreach ($new as $id) {
                $best = 1;
                foreach (array_keys($free) as $tone) {
                    if ([$mine[$tone], $used[$tone]] < [$mine[$best], $used[$best]]) {
                        $best = $tone;
                    }
                }
                $stored[$id] = $best;
                $mine[$best]++;
                $used[$best]++;
            }
            PluginCustombrandingConfig::setValues([self::TONES_KEY => (string) json_encode((object) $stored)]);
        }
        return array_intersect_key($stored, array_flip($ids));
    }

    // ---------------------------------------------------------------------------------------
    // Ce que montre la page de choix : des nombres, jamais les tickets
    // ---------------------------------------------------------------------------------------

    /**
     * Tickets non résolus de chaque client, tels que l'utilisateur les verra une fois entré.
     *
     * @return array<int, array{open: int, late: int}> par client
     */
    public static function getTicketCounts(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $owners = [];
        $counts = [];
        foreach (self::getAll() as $id => $client) {
            $counts[$id] = ['open' => 0, 'late' => 0];
            foreach (self::getEntities($id, $client['recursive']) as $entities_id) {
                $owners[$entities_id] = $id;
            }
        }
        if ($owners === []) {
            return [];
        }

        $table = Ticket::getTable();
        $now   = $DB->quoteValue((string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s')));
        $rows  = $DB->request([
            'SELECT'  => [
                'entities_id',
                new \Glpi\DBAL\QueryExpression('COUNT(*)', 'open'),
                new \Glpi\DBAL\QueryExpression(
                    'SUM(' . $DB->quoteName('status') . ' <> ' . CommonITILObject::WAITING
                    . ' AND ' . $DB->quoteName('time_to_resolve') . ' IS NOT NULL'
                    . ' AND ' . $DB->quoteName('time_to_resolve') . ' < ' . $now . ')',
                    'late'
                ),
            ],
            'FROM'    => $table,
            'WHERE'   => ['id' => self::visibleTickets([
                $table . '.entities_id' => array_keys($owners),
                $table . '.status'      => Ticket::getNotSolvedStatusArray(),
            ])],
            'GROUPBY' => 'entities_id',
        ]);
        foreach ($rows as $row) {
            $id = $owners[(int) $row['entities_id']];
            $counts[$id]['open'] += (int) $row['open'];
            $counts[$id]['late'] += (int) $row['late'];
        }
        return $counts;
    }

    /**
     * @param int $tickets_id
     *
     * @return bool ticket que l'utilisateur verrait chez son client
     */
    public static function seesTicket(int $tickets_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = Ticket::getTable();
        return count($DB->request([
            'SELECT' => 'id',
            'FROM'   => $table,
            'WHERE'  => ['id' => self::visibleTickets([$table . '.id' => $tickets_id])],
        ])) > 0;
    }

    /**
     * Tickets que voit l'utilisateur selon les droits de son profil, sans la limite des entités
     * actives.
     *
     * @param array $where
     *
     * @return \Glpi\DBAL\QuerySubQuery
     */
    private static function visibleTickets(array $where)
    {
        $table = Ticket::getTable();
        return new \Glpi\DBAL\QuerySubQuery(array_merge_recursive(
            [
                'SELECT'   => [$table . '.id'],
                'DISTINCT' => true,
                'FROM'     => $table,
                'WHERE'    => [$table . '.is_deleted' => 0] + $where,
            ],
            Ticket::getCriteriaFromProfile()
        ));
    }

    /**
     * Fin de contrat la plus proche à signaler.
     *
     * @param list<array{name: string, days: int|null}> $contracts
     *
     * @return int|null jours restants, négatif si le contrat est terminé ; null si rien à signaler
     */
    public static function getEndingDays(array $contracts): ?int
    {
        $days = array_filter(array_column($contracts, 'days'), static function ($days): bool {
            return $days !== null && $days < self::ENDING_DAYS;
        });
        return $days === [] ? null : min($days);
    }

    /**
     * Contrats liés à des tickets : chez un client, une ligne de ticket nomme son contrat à la
     * place du client (« Ma journée », plugin advanceddashboard).
     *
     * @param int[] $tickets_ids
     *
     * @return array<int, string> ticket => noms des contrats
     */
    public static function getTicketContracts(array $tickets_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($tickets_ids === []) {
            return [];
        }
        $links = Ticket_Contract::getTable();
        $table = Contract::getTable();
        $names = [];
        foreach (
            $DB->request([
                'SELECT'     => [$links . '.tickets_id', $table . '.name'],
                'FROM'       => $links,
                'INNER JOIN' => [$table => ['ON' => [$links => 'contracts_id', $table => 'id']]],
                'WHERE'      => [$links . '.tickets_id' => array_map('intval', $tickets_ids), $table . '.is_deleted' => 0],
                'ORDER'      => $table . '.name',
            ]) as $row
        ) {
            $names[(int) $row['tickets_id']][] = (string) $row['name'];
        }
        return array_map(static function (array $list): string {
            return implode(', ', array_filter($list));
        }, $names);
    }

    /**
     * Entité supprimée définitivement : sa couleur est libérée.
     *
     * @param int $entities_id
     *
     * @return void
     */
    public static function onPurge(int $entities_id): void
    {
        $stored = json_decode(PluginCustombrandingConfig::get(self::TONES_KEY), true);
        if (is_array($stored) && isset($stored[$entities_id])) {
            unset($stored[$entities_id]);
            PluginCustombrandingConfig::setValues([self::TONES_KEY => (string) json_encode((object) $stored)]);
        }
    }
}
