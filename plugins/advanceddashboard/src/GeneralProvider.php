<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Advanceddashboard;

use CommonITILActor;
use CommonITILObject;
use Computer;
use Contract;
use CronTask;
use DateTimeImmutable;
use DBConnection;
use DBmysql;
use Dropdown;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\Dashboard\Provider as GlpiProvider;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Search\Provider\SQLProvider;
use GlpiPlugin\Rapport\Report;
use Group_Ticket;
use Html;
use Infocom;
use Monitor;
use NetworkEquipment;
use NetworkEquipmentType;
use Peripheral;
use Phone;
use Planning;
use Plugin;
use PluginCustombrandingClientlist;
use PluginCustombrandingClientspace;
use Printer;
use QueuedNotification;
use Session;
use Ticket;
use Ticket_User;
use TicketTask;
use Toolbox;

/**
 * Fournisseurs des tableaux par profil : « Vue générale » (administrateurs),
 * « Ma journée » (ingénieurs) et « Mes demandes et mon parc » (clients).
 *
 * Toutes les requêtes passent par les droits de l'utilisateur : tickets visibles
 * (Metrics::visibleTicketsCriteria), entités actives, droits de lecture par type.
 * Les cartes « mine » portent sur les tickets dont l'utilisateur est technicien.
 */
final class GeneralProvider
{
    private const SEARCH_NAME          = 1;
    private const SEARCH_PRIORITY      = 3;
    private const SEARCH_ASSET_TYPE    = 4;
    private const SEARCH_ASSIGNED_TECH = 5;
    private const SEARCH_CATEGORY      = 7;
    private const SEARCH_ASSIGNED_GRP  = 8;
    private const SEARCH_STATUS        = 12;
    private const SEARCH_OPENING_DATE  = 15;
    private const SEARCH_SOLVE_DATE    = 17;
    private const SEARCH_TTR           = 18;
    private const SEARCH_ENTITY        = 80;

    /** Préfixe des tickets créés par la supervision (media type Zabbix → GLPI). */
    public const ZABBIX_PREFIX = '[Zabbix] ';

    /** Délai au-delà duquel un nouveau ticket non attribué est signalé. */
    private const UNASSIGNED_DELAY = 2 * HOUR_TIMESTAMP;

    /** Nombre minimum de tickets résolus pour juger un client sur ses délais. */
    private const MIN_SLA_SAMPLE = 5;

    /** Types d'équipements natifs du parc, dans l'ordre d'affichage ; les types ajoutés à GLPI suivent. */
    public const ASSET_TYPES = [
        Computer::class         => 'ti ti-device-laptop',
        NetworkEquipment::class => 'ti ti-network',
        Printer::class          => 'ti ti-printer',
        Phone::class            => 'ti ti-phone',
        Monitor::class          => 'ti ti-device-desktop',
        Peripheral::class       => 'ti ti-usb',
    ];

    // ------------------------------------------------------------------
    // Vue générale (administrateurs)
    // ------------------------------------------------------------------

    /**
     * « À traiter » : ce qui demande une action maintenant, du plus urgent au moins urgent.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function todo(array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $t       = Ticket::getTable();
        $now     = new DateTimeImmutable();
        $horizon = $now->modify('+1 hour');
        $old     = $now->modify('-' . self::UNASSIGNED_DELAY . ' seconds');

        $q_now     = DBmysql::quoteValue(Period::sql($now));
        $q_horizon = DBmysql::quoteValue(Period::sql($horizon));
        $q_old     = DBmysql::quoteValue(Period::sql($old));
        $waiting   = CommonITILObject::WAITING;
        $incoming  = CommonITILObject::INCOMING;

        $row = DBConnection::getReadConnection()->request([
            'SELECT' => [
                new QueryExpression("SUM(CASE WHEN `$t`.`status` <> $waiting AND `$t`.`time_to_resolve` < $q_now THEN 1 ELSE 0 END)", 'late'),
                new QueryExpression("SUM(CASE WHEN `$t`.`status` <> $waiting AND `$t`.`time_to_resolve` >= $q_now AND `$t`.`time_to_resolve` < $q_horizon THEN 1 ELSE 0 END)", 'soon'),
                new QueryExpression("SUM(CASE WHEN `$t`.`status` = $incoming AND `$t`.`date` < $q_old THEN 1 ELSE 0 END)", 'unassigned'),
            ],
            'FROM'   => $t,
            'WHERE'  => [
                "$t.id"     => Metrics::visibleTicketsCriteria($filters),
                "$t.status" => Ticket::getNotSolvedStatusArray(),
            ],
        ])->current() ?? [];

        $rows = [];
        $not_waiting = self::criterion(self::SEARCH_STATUS, 'notequals', $waiting);
        if (($late = (int) ($row['late'] ?? 0)) > 0) {
            $rows[] = [
                'tone'  => 'bad',
                'lead'  => self::int($late),
                'label' => _n('ticket en retard sur son délai de résolution', 'tickets en retard sur leur délai de résolution', $late, 'advanceddashboard'),
                'meta'  => __('hors tickets en attente', 'advanceddashboard'),
                'url'   => self::ticketUrl([self::notOld(), $not_waiting, self::criterion(self::SEARCH_TTR, 'lessthan', Period::sql($now))], $filters),
                'action_label' => __('Traiter', 'advanceddashboard'),
            ];
        }
        if (($soon = (int) ($row['soon'] ?? 0)) > 0) {
            $rows[] = [
                'tone'  => 'bad',
                'lead'  => self::int($soon),
                'label' => sprintf(
                    _n('ticket dépassera son délai avant %s', 'tickets dépasseront leur délai avant %s', $soon, 'advanceddashboard'),
                    $horizon->format('H:i')
                ),
                'url'   => self::ticketUrl([
                    self::notOld(),
                    $not_waiting,
                    self::criterion(self::SEARCH_TTR, 'morethan', Period::sql($now)),
                    self::criterion(self::SEARCH_TTR, 'lessthan', Period::sql($horizon)),
                ], $filters),
                'action_label' => __('Traiter', 'advanceddashboard'),
            ];
        }
        if (($unassigned = (int) ($row['unassigned'] ?? 0)) > 0) {
            $rows[] = [
                'tone'  => 'warn',
                'lead'  => self::int($unassigned),
                'label' => _n('nouveau ticket non attribué depuis > 2 h', 'nouveaux tickets non attribués depuis > 2 h', $unassigned, 'advanceddashboard'),
                'meta'  => __('en attente d\'attribution', 'advanceddashboard'),
                'url'   => self::ticketUrl([
                    self::criterion(self::SEARCH_STATUS, 'equals', $incoming),
                    self::criterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($old)),
                ], $filters),
                'action_label' => __('Assigner', 'advanceddashboard'),
            ];
        }

        if (($clients = self::clientsUnderTarget($filters)) !== null) {
            $rows[] = $clients;
        }
        if (($reports = self::reportsToReview()) !== null) {
            $rows[] = $reports;
        }
        if (($contracts = self::contractsEnding()) !== null) {
            $rows[] = $contracts;
        }

        // Santé des outils : seulement pour qui peut les réparer.
        $ok_note = '';
        if (Session::haveRight('config', UPDATE)) {
            $tools = self::toolsHealth();
            array_push($rows, ...$tools);
            if ($tools === []) {
                $ok_note = __('Notifications et actions automatiques : OK', 'advanceddashboard');
            }
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($rows, static fn(array $a, array $b) => ($order[$a['tone']] ?? 9) <=> ($order[$b['tone']] ?? 9));

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-checklist',
            'badge'   => count($rows),
            'updated' => $now->format('H:i'),
            'rows'    => $rows,
            'empty'   => __('Rien d\'urgent : aucun ticket en retard ni en attente d\'attribution.', 'advanceddashboard'),
            'ok_note' => $ok_note,
        ];
    }

    /**
     * « Activité » : les quatre chiffres de la période, chacun avec son détail.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function activity(array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();
        $now     = new DateTimeImmutable();

        $begin   = DBmysql::quoteValue(Period::sql($period->begin));
        $end     = DBmysql::quoteValue(Period::sql($period->end));
        $q_now   = DBmysql::quoteValue(Period::sql($now));
        $q_month = DBmysql::quoteValue(Period::sql($now->modify('-30 days')));
        $open    = implode(',', array_map('intval', Ticket::getNotSolvedStatusArray()));
        $solved  = implode(',', array_map('intval', Ticket::getSolvedStatusArray()));
        $closed  = implode(',', array_map('intval', Ticket::getClosedStatusArray()));
        $waiting = CommonITILObject::WAITING;
        $zabbix  = DBmysql::quoteValue(self::likePrefix(self::ZABBIX_PREFIX));
        $is_solved = "`$t`.`status` IN ($solved,$closed) AND `$t`.`solvedate` >= $begin AND `$t`.`solvedate` < $end";

        $row = DBConnection::getReadConnection()->request([
            'SELECT' => [
                new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($open) THEN 1 ELSE 0 END)", 'open'),
                new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($open) AND `$t`.`date` < $q_month THEN 1 ELSE 0 END)", 'open_old'),
                new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($open) AND `$t`.`status` <> $waiting AND `$t`.`time_to_resolve` < $q_now THEN 1 ELSE 0 END)", 'late'),
                new QueryExpression("SUM(CASE WHEN `$t`.`date` >= $begin AND `$t`.`date` < $end THEN 1 ELSE 0 END)", 'created'),
                new QueryExpression("SUM(CASE WHEN $is_solved THEN 1 ELSE 0 END)", 'solved'),
                new QueryExpression("SUM(CASE WHEN $is_solved AND `$t`.`time_to_resolve` IS NOT NULL THEN 1 ELSE 0 END)", 'sla_den'),
                new QueryExpression("SUM(CASE WHEN $is_solved AND `$t`.`time_to_resolve` IS NOT NULL AND `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)", 'sla_num'),
                new QueryExpression("SUM(CASE WHEN `$t`.`name` LIKE $zabbix AND `$t`.`date` >= $begin AND `$t`.`date` < $end THEN 1 ELSE 0 END)", 'zbx'),
                new QueryExpression("SUM(CASE WHEN `$t`.`name` LIKE $zabbix AND `$t`.`status` IN ($open) THEN 1 ELSE 0 END)", 'zbx_open'),
            ],
            'FROM'   => $t,
            'WHERE'  => ["$t.id" => Metrics::visibleTicketsCriteria($filters)],
        ])->current() ?? [];

        $n = static fn(string $key): int => (int) ($row[$key] ?? 0);
        $period_criteria = [
            self::criterion(self::SEARCH_OPENING_DATE, 'morethan', Period::sql($period->begin)),
            self::criterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($period->end)),
        ];

        $target = Config::getTarget('target_sla_ttr');
        $sla    = $n('sla_den') > 0 ? round(100 * $n('sla_num') / $n('sla_den'), 1) : null;
        $tone   = Widget::status(Metrics::KIND_PERCENT, 'up', $sla, $target) ?? '';

        $sla_detail = [sprintf(_n('%d en retard', '%d en retard', $n('late'), 'advanceddashboard'), $n('late'))];
        if ($target !== null) {
            $sla_detail[] = sprintf(__('objectif ≥ %s', 'advanceddashboard'), Widget::format(Metrics::KIND_PERCENT, $target));
        }

        $stats = [
            [
                'label'  => __('En cours', 'advanceddashboard'),
                'value'  => self::int($n('open')),
                'detail' => sprintf(__('dont %d depuis plus de 30 j', 'advanceddashboard'), $n('open_old')),
                'tone'   => $n('open_old') > 0 ? 'warn' : '',
                'url'    => self::ticketUrl([self::notOld()], $filters),
            ],
            [
                'label'  => __('Créés', 'advanceddashboard'),
                'value'  => self::int($n('created')),
                'detail' => sprintf(_n('%d résolu', '%d résolus', $n('solved'), 'advanceddashboard'), $n('solved')),
                'url'    => self::ticketUrl($period_criteria, $filters),
            ],
            [
                'label'  => __('Délais respectés', 'advanceddashboard'),
                'value'  => $sla === null ? '—' : Widget::format(Metrics::KIND_PERCENT, $sla),
                'detail' => implode(' · ', $sla_detail),
                'tone'   => $tone,
                'url'    => self::ticketUrl([
                    self::criterion(self::SEARCH_SOLVE_DATE, 'morethan', Period::sql($period->begin)),
                    self::criterion(self::SEARCH_SOLVE_DATE, 'lessthan', Period::sql($period->end)),
                ], $filters),
            ],
            [
                'label'  => __('Alertes supervision', 'advanceddashboard'),
                'value'  => self::int($n('zbx')),
                'detail' => $n('zbx_open') > 0
                    ? sprintf(_n('%d encore ouverte', '%d encore ouvertes', $n('zbx_open'), 'advanceddashboard'), $n('zbx_open'))
                    : __('aucune ouverte', 'advanceddashboard'),
                'tone'   => $n('zbx_open') > 0 ? 'warn' : ($n('zbx') > 0 ? 'good' : ''),
                'url'    => self::ticketUrl(array_merge(
                    [self::criterion(self::SEARCH_NAME, 'contains', trim(self::ZABBIX_PREFIX))],
                    $period_criteria
                ), $filters),
            ],
        ];

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-activity',
            'summary' => $period->label(),
            'stats'   => $stats,
        ];
    }

    /**
     * Tickets en cours par statut (anneau). Portée : « all » ou « mine ».
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function openByStatus(string $scope = 'all', array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $t       = Ticket::getTable();

        $counts = [];
        foreach (
            DBConnection::getReadConnection()->request([
                'SELECT'  => ["$t.status", new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $t,
                'WHERE'   => array_merge(self::scopeWhere($scope, $filters), ["$t.status" => Ticket::getNotSolvedStatusArray()]),
                'GROUPBY' => ["$t.status"],
            ]) as $row
        ) {
            $counts[(int) $row['status']] = (int) $row['nb'];
        }

        // Couleur attachée au statut (jamais au rang) : ordre du cycle de vie.
        $data = [];
        foreach (array_values(Ticket::getNotSolvedStatusArray()) as $i => $status) {
            $data[] = [
                'label'  => (string) Ticket::getStatus($status),
                'number' => $counts[$status] ?? 0,
                'color'  => GeneralWidget::CATEGORICAL[$i % count(GeneralWidget::CATEGORICAL)],
                'url'    => self::ticketUrl(array_merge(
                    self::scopeCriteria($scope),
                    [self::criterion(self::SEARCH_STATUS, 'equals', $status)]
                ), $filters),
            ];
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-progress',
            'unit'  => __('en cours', 'advanceddashboard'),
            'data'  => $data,
            'empty' => __('Aucun ticket en cours.', 'advanceddashboard'),
        ];
    }

    /**
     * Tickets en cours par priorité, de la plus urgente à la plus basse (anneau).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function openByPriority(string $scope = 'all', array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $t       = Ticket::getTable();

        $counts = [];
        foreach (
            DBConnection::getReadConnection()->request([
                'SELECT'  => ["$t.priority", new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $t,
                'WHERE'   => array_merge(self::scopeWhere($scope, $filters), ["$t.status" => Ticket::getNotSolvedStatusArray()]),
                'GROUPBY' => ["$t.priority"],
            ]) as $row
        ) {
            $counts[(int) $row['priority']] = (int) $row['nb'];
        }

        $buckets = [
            [__('Très haute ou majeure', 'advanceddashboard'), [6, 5]],
            [(string) Ticket::getPriorityName(4), [4]],
            [(string) Ticket::getPriorityName(3), [3]],
            [__('Basse ou très basse', 'advanceddashboard'), [2, 1]],
        ];
        $data = [];
        foreach ($buckets as $i => [$label, $priorities]) {
            $group = [];
            foreach ($priorities as $k => $priority) {
                $group[] = ['link' => $k === 0 ? 'AND' : 'OR', 'field' => self::SEARCH_PRIORITY, 'searchtype' => 'equals', 'value' => $priority];
            }
            $data[] = [
                'label'  => $label,
                'number' => array_sum(array_map(static fn(int $p) => $counts[$p] ?? 0, $priorities)),
                'color'  => GeneralWidget::PRIORITY[$i],
                'url'    => self::ticketUrl(array_merge(self::scopeCriteria($scope), [self::notOld(), ['link' => 'AND', 'criteria' => $group]]), $filters),
            ];
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-flag',
            'unit'  => __('en cours', 'advanceddashboard'),
            'data'  => $data,
            'empty' => __('Aucun ticket en cours.', 'advanceddashboard'),
        ];
    }

    /**
     * Tickets créés sur la période par catégorie : les 4 premières, puis « Autres » (anneau).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function createdByCategory(string $scope = 'all', array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();
        $db      = DBConnection::getReadConnection();

        $counts = [];
        foreach (
            $db->request([
                'SELECT'  => ["$t.itilcategories_id", new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $t,
                'WHERE'   => array_merge(self::scopeWhere($scope, $filters), [
                    ["$t.date" => ['>=', Period::sql($period->begin)]],
                    ["$t.date" => ['<', Period::sql($period->end)]],
                ]),
                'GROUPBY' => ["$t.itilcategories_id"],
                'ORDER'   => ['nb DESC'],
            ]) as $row
        ) {
            $counts[(int) $row['itilcategories_id']] = (int) $row['nb'];
        }

        $top  = array_slice($counts, 0, 4, true);
        $rest = array_sum(array_slice($counts, 4, null, true));
        $names = [];
        $ids   = array_filter(array_keys($top));
        if ($ids !== []) {
            foreach ($db->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['id' => $ids]]) as $category) {
                $names[(int) $category['id']] = (string) $category['name'];
            }
        }

        $period_criteria = [
            self::criterion(self::SEARCH_OPENING_DATE, 'morethan', Period::sql($period->begin)),
            self::criterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($period->end)),
        ];
        $data = [];
        $i    = 0;
        foreach ($top as $id => $number) {
            $data[] = [
                'label'  => $id === 0 ? __('Sans catégorie', 'advanceddashboard') : ($names[$id] ?? (string) $id),
                'number' => $number,
                'color'  => GeneralWidget::CATEGORICAL[$i++],
                'url'    => $id === 0 ? '' : self::ticketUrl(array_merge(
                    self::scopeCriteria($scope),
                    $period_criteria,
                    [self::criterion(self::SEARCH_CATEGORY, 'equals', $id)]
                ), $filters),
            ];
        }
        if ($rest > 0) {
            $data[] = ['label' => __('Autres', 'advanceddashboard'), 'number' => $rest, 'color' => GeneralWidget::CATEGORICAL[4], 'url' => ''];
        }

        return [
            'label'        => $params['label'],
            'icon'         => 'ti ti-category',
            'unit'         => __('créés', 'advanceddashboard'),
            'period_label' => $period->label(),
            'data'         => $data,
            'empty'        => __('Aucun ticket créé sur la période.', 'advanceddashboard'),
        ];
    }

    /**
     * Équipements par statut, tous types confondus : les 4 premiers, puis « Autres » (anneau).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function assetsByState(array $params = []): array
    {
        $params = self::params($params);
        $db     = DBConnection::getReadConnection();

        $counts = [];
        foreach (self::viewableAssetTypes() as $itemtype) {
            $table = $itemtype::getTable();
            foreach (
                $db->request([
                    'SELECT'  => ["$table.states_id", new QueryExpression('COUNT(*)', 'nb')],
                    'FROM'    => $table,
                    'WHERE'   => self::assetWhere($itemtype),
                    'GROUPBY' => ["$table.states_id"],
                ]) as $row
            ) {
                $state = (int) $row['states_id'];
                $counts[$state] = ($counts[$state] ?? 0) + (int) $row['nb'];
            }
        }
        arsort($counts);

        $top  = array_slice($counts, 0, 4, true);
        $rest = array_sum(array_slice($counts, 4, null, true));
        $names = [];
        $ids   = array_filter(array_keys($top));
        if ($ids !== []) {
            foreach ($db->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_states', 'WHERE' => ['id' => $ids]]) as $state) {
                $names[(int) $state['id']] = (string) $state['name'];
            }
        }

        $data = [];
        $i    = 0;
        foreach ($top as $id => $number) {
            $data[] = [
                'label'  => $id === 0 ? __('Sans statut', 'advanceddashboard') : ($names[$id] ?? (string) $id),
                'number' => $number,
                'color'  => GeneralWidget::CATEGORICAL[$i++],
            ];
        }
        if ($rest > 0) {
            $data[] = ['label' => __('Autres', 'advanceddashboard'), 'number' => $rest, 'color' => GeneralWidget::CATEGORICAL[4]];
        }

        return [
            'label' => $params['label'],
            'icon'  => 'ti ti-heartbeat',
            'unit'  => __('équipements', 'advanceddashboard'),
            'data'  => $data,
            'empty' => __('Aucun équipement.', 'advanceddashboard'),
        ];
    }

    /**
     * « Parc » : total, une tuile par type (assetFamilies), puis ce qui est à surveiller.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function parc(array $params = []): array
    {
        $params = self::params($params);
        $db     = DBConnection::getReadConnection();
        $now    = new DateTimeImmutable();
        $stale  = Period::sql($now->modify('-30 days'));

        $tiles = [];
        $rows  = [];
        $total = 0;
        $types = [];
        foreach (self::assetFamilies() as $family) {
            if ($family['count'] === 0) {
                continue;
            }
            $total  += $family['count'];
            $tiles[] = [
                'label' => $family['label'],
                'value' => $family['count'],
                'icon'  => $family['icon'],
                'url'   => $family['url'],
            ];
            $types[$family['itemtype']] = true;
        }

        foreach (array_keys($types) as $itemtype) {
            $table = $itemtype::getTable();

            // Équipements remontés par l'inventaire, mais plus vus depuis 30 jours.
            if ($db->fieldExists($table, 'last_inventory_update') && $db->fieldExists($table, 'is_dynamic')) {
                $not_seen = (int) ($db->request([
                    'COUNT' => 'cpt',
                    'FROM'  => $table,
                    'WHERE' => array_merge(self::assetWhere($itemtype), [
                        "$table.is_dynamic" => 1,
                        ["$table.last_inventory_update" => ['<', $stale]],
                    ]),
                ])->current()['cpt'] ?? 0);
                if ($not_seen > 0) {
                    $rows[] = [
                        'tone'  => 'warn',
                        'lead'  => self::int($not_seen),
                        'label' => sprintf(
                            __('%s non inventorié(s) depuis 30 jours', 'advanceddashboard'),
                            mb_strtolower($itemtype::getTypeName($not_seen))
                        ),
                        // L'adresse des types ajoutés à GLPI porte déjà un paramètre.
                        'url'   => $itemtype::getSearchURL() . (str_contains($itemtype::getSearchURL(), '?') ? '&' : '?') . Toolbox::append_params([
                            'criteria' => [self::criterion(9, 'lessthan', $stale)],
                            'reset'    => 'reset',
                        ]),
                    ];
                }
            }
        }

        if (($warranty = self::warrantiesEnding()) !== null) {
            $rows[] = $warranty;
        }
        array_push($rows, ...self::supervisionAlerts());

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-devices',
            'total'   => ['value' => $total, 'label' => _n('équipement', 'équipements', $total, 'advanceddashboard')],
            'tiles'   => $tiles,
            'section' => $rows !== [] ? __('À surveiller', 'advanceddashboard') : '',
            'rows'    => $rows,
            'empty'   => $tiles === [] ? __('Aucun équipement visible.', 'advanceddashboard') : '',
            'ok_note' => $tiles !== [] && $rows === [] ? __('Rien à signaler sur le parc.', 'advanceddashboard') : '',
        ];
    }

    // ------------------------------------------------------------------
    // Ma journée (ingénieurs)
    // ------------------------------------------------------------------

    /**
     * « Mes tickets » : à traiter, en retard, en attente du client, non attribués de mes groupes.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function myTickets(array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $t       = Ticket::getTable();
        $now     = new DateTimeImmutable();
        $waiting = CommonITILObject::WAITING;
        $visible = ["$t.id" => Metrics::visibleTicketsCriteria($filters)];
        $open    = ["$t.status" => Ticket::getNotSolvedStatusArray()];
        $myself  = self::criterion(self::SEARCH_ASSIGNED_TECH, 'equals', 'myself');
        $not_waiting = self::criterion(self::SEARCH_STATUS, 'notequals', $waiting);

        $sets = [
            'todo' => [
                'label'  => __('À traiter', 'advanceddashboard'),
                'where'  => [$visible, $open, ["$t.id" => self::assignedToMe()], ["$t.status" => ['<>', $waiting]]],
                'url'    => self::ticketUrl([$myself, self::notOld(), $not_waiting], $filters),
                'footer' => ['Voir mon ticket à traiter', 'Voir mes %d tickets à traiter'],
            ],
            'late' => [
                'label'  => __('En retard', 'advanceddashboard'),
                'tone'   => 'bad',
                'where'  => [$visible, $open, ["$t.id" => self::assignedToMe()], ["$t.status" => ['<>', $waiting]], ["$t.time_to_resolve" => ['<', Period::sql($now)]]],
                'url'    => self::ticketUrl([$myself, self::notOld(), $not_waiting, self::criterion(self::SEARCH_TTR, 'lessthan', Period::sql($now))], $filters),
                'footer' => ['Voir mon ticket en retard', 'Voir mes %d tickets en retard'],
            ],
            'waiting' => [
                'label'  => __('En attente du client', 'advanceddashboard'),
                'where'  => [$visible, ["$t.id" => self::assignedToMe()], ["$t.status" => $waiting]],
                'url'    => self::ticketUrl([$myself, self::criterion(self::SEARCH_STATUS, 'equals', $waiting)], $filters),
                'footer' => ['Voir mon ticket en attente', 'Voir mes %d tickets en attente'],
            ],
        ];

        $groups = array_values(array_filter(array_map('intval', $_SESSION['glpigroups'] ?? [])));
        if ($groups !== []) {
            $sets['group'] = [
                'label'  => __('Non attribués de mes groupes', 'advanceddashboard'),
                'tone'   => 'warn',
                'where'  => [
                    $visible,
                    $open,
                    ["$t.id" => new QuerySubQuery([
                        'SELECT' => 'tickets_id',
                        'FROM'   => Group_Ticket::getTable(),
                        'WHERE'  => ['type' => CommonITILActor::ASSIGN, 'groups_id' => $groups],
                    ])],
                    ['NOT' => ["$t.id" => new QuerySubQuery([
                        'SELECT' => 'tickets_id',
                        'FROM'   => Ticket_User::getTable(),
                        'WHERE'  => ['type' => CommonITILActor::ASSIGN],
                    ])]],
                ],
                'url'    => self::ticketUrl([self::criterion(self::SEARCH_ASSIGNED_GRP, 'equals', 'mygroups'), self::notOld()], $filters),
                'footer' => ['Voir le ticket de mes groupes', 'Voir les %d tickets de mes groupes'],
            ];
        }

        $db    = DBConnection::getReadConnection();
        $chips = [];
        $rows  = [];
        foreach ($sets as $key => $set) {
            $count = (int) ($db->request(['COUNT' => 'cpt', 'FROM' => $t, 'WHERE' => $set['where']])->current()['cpt'] ?? 0);
            $chips[] = [
                'key'    => $key,
                'label'  => $set['label'],
                'count'  => $count,
                'tone'   => $set['tone'] ?? '',
                'url'    => $count > 0 ? $set['url'] : '',
                'footer' => sprintf(_n($set['footer'][0], $set['footer'][1], $count, 'advanceddashboard'), $count),
            ];
            if ($count === 0) {
                continue;
            }
            $iterator = $db->request([
                'SELECT' => ["$t.id", "$t.name", "$t.status", "$t.priority", "$t.time_to_resolve", "$t.begin_waiting_date", "$t.entities_id"],
                'FROM'   => $t,
                'WHERE'  => $set['where'],
                // Échéance la plus proche d'abord (sans échéance à la fin), puis priorité.
                'ORDER'  => [new QueryExpression("`$t`.`time_to_resolve` IS NULL"), "$t.time_to_resolve ASC", "$t.priority DESC", "$t.date ASC"],
                'LIMIT'  => 6,
            ]);
            foreach ($iterator as $ticket) {
                $rows[] = self::ticketRow($ticket, $now) + ['chip' => $key, 'tickets_id' => (int) $ticket['id']];
            }
        }

        $origins = self::ticketOrigins(array_column($rows, 'entities_id', 'tickets_id'));
        foreach ($rows as &$row) {
            $parts = array_filter([$origins[$row['tickets_id']] ?? '', $row['meta']]);
            $row['meta'] = implode(' · ', $parts);
            unset($row['entities_id'], $row['tickets_id']);
        }
        unset($row);

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-ticket',
            'updated' => $now->format('H:i'),
            'chips'   => $chips,
            'rows'    => $rows,
            'empty'   => __('Aucun ticket ici.', 'advanceddashboard'),
        ];
    }

    /**
     * « Aujourd'hui » : mes interventions planifiées du jour (terminées, en cours, à venir).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function myDay(array $params = []): array
    {
        $params = self::params($params);
        $tt     = TicketTask::getTable();
        $t      = Ticket::getTable();
        $now    = new DateTimeImmutable();
        $start  = $now->setTime(0, 0);
        $end    = $start->modify('+1 day');

        $iterator = DBConnection::getReadConnection()->request([
            'SELECT'     => ["$tt.id", "$tt.begin", "$tt.end", "$tt.state", "$tt.tickets_id", "$t.name AS ticket_name", "$t.entities_id"],
            'FROM'       => $tt,
            'INNER JOIN' => [$t => ['ON' => [$tt => 'tickets_id', $t => 'id']]],
            'WHERE'      => [
                "$tt.users_id_tech" => Session::getLoginUserID(),
                ["$tt.begin" => ['<', Period::sql($end)]],
                ["$tt.end" => ['>', Period::sql($start)]],
                "$t.id" => Metrics::visibleTicketsCriteria([]),
            ],
            'ORDER'      => ["$tt.begin ASC"],
            'LIMIT'      => 12,
        ]);

        $rows   = [];
        $counts = ['done' => 0, 'now' => 0, 'next' => 0];
        $tasks  = iterator_to_array($iterator, false);
        $origins = self::ticketOrigins(array_column($tasks, 'entities_id', 'tickets_id'));
        foreach ($tasks as $task) {
            $begin = new DateTimeImmutable((string) $task['begin']);
            $stop  = new DateTimeImmutable((string) $task['end']);
            if ((int) $task['state'] === Planning::DONE || $stop <= $now) {
                $tone = 'done';
                $meta = (int) $task['state'] === Planning::DONE ? __('terminée', 'advanceddashboard') : __('créneau passé', 'advanceddashboard');
            } elseif ($begin <= $now) {
                $tone = 'now';
                $meta = sprintf(__('en cours, jusqu\'à %s', 'advanceddashboard'), $stop->format('H:i'));
            } else {
                $tone = 'next';
                $meta = sprintf(__('dans %s', 'advanceddashboard'), self::humanDelay($begin->getTimestamp() - $now->getTimestamp()));
            }
            $counts[$tone]++;
            $rows[] = [
                'tone'  => $tone,
                'lead'  => $begin < $start ? __('hier', 'advanceddashboard') : $begin->format('H:i'),
                'label' => (string) $task['ticket_name'],
                'meta'  => implode(' · ', array_filter([$origins[(int) $task['tickets_id']] ?? '', $meta])),
                'url'   => Ticket::getFormURLWithID((int) $task['tickets_id']),
            ];
        }

        $summary = [];
        if ($counts['done'] > 0) {
            $summary[] = sprintf(_n('%d terminée', '%d terminées', $counts['done'], 'advanceddashboard'), $counts['done']);
        }
        if ($counts['now'] > 0) {
            $summary[] = sprintf(__('%d en cours', 'advanceddashboard'), $counts['now']);
        }
        if ($counts['next'] > 0) {
            $summary[] = sprintf(__('%d à venir', 'advanceddashboard'), $counts['next']);
        }

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-calendar-time',
            'updated' => $now->format('H:i'),
            'summary' => implode(' · ', $summary),
            'rows'    => $rows,
            'empty'   => __('Aucune intervention planifiée aujourd\'hui.', 'advanceddashboard'),
            'footer'  => ['label' => __('Ouvrir mon planning', 'advanceddashboard'), 'url' => Planning::getSearchURL()],
        ];
    }

    /**
     * Mes délais de résolution respectés, comparés à la période précédente (anneau ou indicateur).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function mySla(array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();
        $done    = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());

        $rate = static function (DateTimeImmutable $begin, DateTimeImmutable $end) use ($t, $filters, $done): array {
            $row = DBConnection::getReadConnection()->request([
                'SELECT' => [
                    new QueryExpression('COUNT(*)', 'den'),
                    new QueryExpression("SUM(CASE WHEN `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)", 'num'),
                ],
                'FROM'   => $t,
                'WHERE'  => [
                    "$t.id" => Metrics::visibleTicketsCriteria($filters),
                    ["$t.id" => self::assignedToMe()],
                    "$t.status" => $done,
                    ['NOT' => ["$t.time_to_resolve" => null]],
                    ["$t.solvedate" => ['>=', Period::sql($begin)]],
                    ["$t.solvedate" => ['<', Period::sql($end)]],
                ],
            ])->current() ?? [];
            $den = (int) ($row['den'] ?? 0);
            return [$den > 0 ? round(100 * (int) $row['num'] / $den, 1) : null, $den];
        };

        [$current, $sample] = $rate($period->begin, $period->end);
        [$previous]         = $rate($period->previousBegin, $period->begin);

        return [
            'label'          => $params['label'],
            'icon'           => 'ti ti-clock-check',
            'alt'            => __('Part de mes tickets résolus dans leur délai de résolution', 'advanceddashboard'),
            'kind'           => Metrics::KIND_PERCENT,
            'better'         => 'up',
            'value'          => $current,
            'previous'       => $previous,
            'sample'         => $sample,
            'spark'          => [],
            'target'         => Config::getTarget('target_sla_ttr'),
            'period_label'   => $period->label(),
            'previous_label' => $period->previousLabel(),
            'url'            => self::ticketUrl([
                self::criterion(self::SEARCH_ASSIGNED_TECH, 'equals', 'myself'),
                self::criterion(self::SEARCH_SOLVE_DATE, 'morethan', Period::sql($period->begin)),
                self::criterion(self::SEARCH_SOLVE_DATE, 'lessthan', Period::sql($period->end)),
            ], $filters),
        ];
    }

    /**
     * « Mes rapports » : à corriger, à rédiger (tickets résolus sans rapport), brouillons.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function myReports(array $params = []): array
    {
        $params = self::params($params);
        $table  = self::rapportTable();
        if ($table === null) {
            return self::rapportClosed($params['label']);
        }
        $db     = DBConnection::getReadConnection();
        $me     = Session::getLoginUserID();
        $now    = new DateTimeImmutable();
        $rows   = [];

        $iterator = $db->request([
            'SELECT' => ['id', 'name', 'reference', 'status', 'rejection_comment', 'date_mod'],
            'FROM'   => $table,
            'WHERE'  => array_merge(getEntitiesRestrictCriteria($table, '', '', true), [
                'users_id' => $me,
                'status'   => [Report::STATUS_TO_FIX, Report::STATUS_DRAFT],
            ]),
            'ORDER'  => [new QueryExpression('`status` = ' . Report::STATUS_DRAFT), 'date_mod ASC'],
            'LIMIT'  => 8,
        ]);
        foreach ($iterator as $report) {
            $to_fix = (int) $report['status'] === Report::STATUS_TO_FIX;
            $name   = trim((string) ($report['name'] ?: $report['reference']));
            $rows[] = [
                'tone'  => $to_fix ? 'bad' : 'info',
                'label' => sprintf($to_fix ? __('À corriger : %s', 'advanceddashboard') : __('Brouillon : %s', 'advanceddashboard'), $name),
                'meta'  => $to_fix
                    ? mb_substr(trim((string) $report['rejection_comment']), 0, 90)
                    : sprintf(__('modifié %s', 'advanceddashboard'), self::ago((string) $report['date_mod'], $now)),
                'url'   => Report::getFormURLWithID((int) $report['id']),
            ];
        }

        // Interventions résolues ces 7 derniers jours sans rapport.
        if (Session::haveRight(Report::$rightname, CREATE)) {
            $t = Ticket::getTable();
            $iterator = $db->request([
                'SELECT' => ["$t.id", "$t.name", "$t.solvedate"],
                'FROM'   => $t,
                'WHERE'  => [
                    "$t.id" => Metrics::visibleTicketsCriteria([]),
                    ["$t.id" => self::assignedToMe()],
                    "$t.status" => array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()),
                    ["$t.solvedate" => ['>=', Period::sql($now->modify('-7 days'))]],
                    ['NOT' => ["$t.id" => new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => $table, 'WHERE' => ['tickets_id' => ['>', 0]]])]],
                ],
                'ORDER'  => ["$t.solvedate DESC"],
                'LIMIT'  => 4,
            ]);
            foreach ($iterator as $ticket) {
                $rows[] = [
                    'tone'  => 'warn',
                    'label' => sprintf(__('À rédiger : %s', 'advanceddashboard'), (string) $ticket['name']),
                    'meta'  => sprintf(__('ticket résolu %s', 'advanceddashboard'), self::ago((string) $ticket['solvedate'], $now)),
                    'url'   => Ticket::getFormURLWithID((int) $ticket['id']),
                ];
            }
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($rows, static fn(array $a, array $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return [
            'label'  => $params['label'],
            'icon'   => Report::getIcon(),
            'badge'  => count($rows),
            'rows'   => $rows,
            'empty'  => __('Aucun rapport en attente de votre part.', 'advanceddashboard'),
            'footer' => ['label' => __('Tous les rapports', 'advanceddashboard'), 'url' => Report::getSearchURL()],
        ];
    }

    // ------------------------------------------------------------------
    // Mes demandes et mon parc (clients)
    // ------------------------------------------------------------------

    /**
     * « Mes demandes » : en cours, créées, résolues, et celles qui attendent une réponse.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function myRequests(array $params = []): array
    {
        $params  = self::params($params);
        $filters = $params['apply_filters'];
        $period  = Period::fromFilters($filters);
        $t       = Ticket::getTable();
        $db      = DBConnection::getReadConnection();
        $now     = new DateTimeImmutable();

        $begin  = DBmysql::quoteValue(Period::sql($period->begin));
        $end    = DBmysql::quoteValue(Period::sql($period->end));
        $open   = implode(',', array_map('intval', Ticket::getNotSolvedStatusArray()));
        $done   = implode(',', array_map('intval', array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray())));
        $row = $db->request([
            'SELECT' => [
                new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($open) THEN 1 ELSE 0 END)", 'open'),
                new QueryExpression("SUM(CASE WHEN `$t`.`date` >= $begin AND `$t`.`date` < $end THEN 1 ELSE 0 END)", 'created'),
                new QueryExpression("SUM(CASE WHEN `$t`.`status` IN ($done) AND `$t`.`solvedate` >= $begin AND `$t`.`solvedate` < $end THEN 1 ELSE 0 END)", 'solved'),
            ],
            'FROM'   => $t,
            'WHERE'  => ["$t.id" => Metrics::visibleTicketsCriteria($filters)],
        ])->current() ?? [];

        $stats = [
            [
                'label' => __('En cours', 'advanceddashboard'),
                'value' => self::int((int) ($row['open'] ?? 0)),
                'url'   => self::ticketUrl([self::notOld()], $filters),
            ],
            [
                'label'  => __('Créées', 'advanceddashboard'),
                'value'  => self::int((int) ($row['created'] ?? 0)),
                'detail' => __('30 derniers jours', 'advanceddashboard'),
                'url'    => self::ticketUrl([
                    self::criterion(self::SEARCH_OPENING_DATE, 'morethan', Period::sql($period->begin)),
                    self::criterion(self::SEARCH_OPENING_DATE, 'lessthan', Period::sql($period->end)),
                ], $filters),
            ],
            [
                'label'  => __('Résolues', 'advanceddashboard'),
                'value'  => self::int((int) ($row['solved'] ?? 0)),
                'detail' => __('30 derniers jours', 'advanceddashboard'),
                'url'    => self::ticketUrl([
                    self::criterion(self::SEARCH_SOLVE_DATE, 'morethan', Period::sql($period->begin)),
                    self::criterion(self::SEARCH_SOLVE_DATE, 'lessthan', Period::sql($period->end)),
                ], $filters),
            ],
        ];
        if (!empty($filters['dates'])) {
            // Période choisie dans le filtre du tableau : elle n'est plus « 30 derniers jours ».
            $stats[1]['detail'] = $stats[2]['detail'] = $period->label();
        }

        // Demandes en attente d'une réponse du client.
        $rows = [];
        $iterator = $db->request([
            'SELECT' => ["$t.id", "$t.name", "$t.begin_waiting_date", "$t.date_mod"],
            'FROM'   => $t,
            'WHERE'  => [
                "$t.id"     => Metrics::visibleTicketsCriteria($filters),
                "$t.status" => CommonITILObject::WAITING,
            ],
            'ORDER'  => ["$t.begin_waiting_date ASC"],
            'LIMIT'  => 5,
        ]);
        foreach ($iterator as $ticket) {
            $url    = Ticket::getFormURLWithID((int) $ticket['id']);
            $rows[] = [
                'tone'   => 'warn',
                'label'  => (string) $ticket['name'],
                'meta'   => sprintf(__('en attente %s', 'advanceddashboard'), self::ago((string) ($ticket['begin_waiting_date'] ?: $ticket['date_mod']), $now)),
                'url'    => $url,
                'action' => ['label' => __('Répondre', 'advanceddashboard'), 'icon' => 'ti ti-message-reply', 'url' => $url],
            ];
        }

        return [
            'label'   => $params['label'],
            'icon'    => 'ti ti-message-circle',
            'stats'   => $stats,
            'section' => $rows !== [] ? __('Attendent votre réponse', 'advanceddashboard') : '',
            'rows'    => $rows,
            'ok_note' => $rows === [] ? __('Aucune demande n\'attend votre réponse.', 'advanceddashboard') : '',
            'footer'  => ['label' => __('Voir toutes les demandes', 'advanceddashboard'), 'url' => self::ticketUrl([self::notOld()], $filters)],
        ];
    }

    /**
     * Derniers rapports d'intervention, avec le PDF quand il est figé.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function recentReports(array $params = []): array
    {
        global $CFG_GLPI;

        $params = self::params($params);
        $table  = self::rapportTable();
        if ($table === null) {
            return self::rapportClosed($params['label']);
        }
        $now    = new DateTimeImmutable();
        $types  = Report::getTypes();
        $statuses = Report::getStatuses();
        $team   = Report::isTeamMember();

        $where = getEntitiesRestrictCriteria($table, '', '', true);
        if (!$team) {
            $where["$table.status"] = Report::CLIENT_VISIBLE_STATUSES;
        }

        $rows = [];
        foreach (
            DBConnection::getReadConnection()->request([
                'SELECT' => ['id', 'name', 'reference', 'type', 'status', 'date_sent', 'date_validation', 'date_mod', 'date_received'],
                'FROM'   => $table,
                'WHERE'  => $where,
                'ORDER'  => [new QueryExpression('COALESCE(`date_sent`, `date_validation`, `date_mod`) DESC')],
                'LIMIT'  => 6,
            ]) as $report
        ) {
            $status = (int) $report['status'];
            $frozen = in_array($status, [Report::STATUS_VALIDATED, Report::STATUS_SENT], true);
            $date   = (string) ($report['date_sent'] ?: $report['date_validation'] ?: $report['date_mod']);
            $meta   = [(string) ($types[$report['type']] ?? $report['type'])];
            if ($team) {
                $meta[] = (string) ($statuses[$status] ?? '');
            }
            $meta[] = self::ago($date, $now);
            if (!$team && $status === Report::STATUS_SENT && empty($report['date_received'])) {
                $meta[] = __('réception à confirmer', 'advanceddashboard');
            }
            $rows[] = [
                'tone'   => 'info',
                'label'  => trim((string) ($report['name'] ?: $report['reference'])),
                'meta'   => implode(' · ', array_filter($meta)),
                'url'    => Report::getFormURLWithID((int) $report['id']),
                'action' => $frozen ? [
                    'label'   => __('PDF', 'advanceddashboard'),
                    'icon'    => 'ti ti-file-type-pdf',
                    // Version imprimable : le navigateur l'enregistre en PDF, comme depuis la fiche du rapport.
                    'url'     => $CFG_GLPI['root_doc'] . '/plugins/rapport/front/report.print.php?id=' . (int) $report['id'],
                    'new_tab' => true,
                ] : null,
            ];
        }

        return [
            'label'  => $params['label'],
            'icon'   => Report::getIcon(),
            'rows'   => $rows,
            'empty'  => __('Aucun rapport pour le moment.', 'advanceddashboard'),
            'footer' => ['label' => __('Tous les rapports', 'advanceddashboard'), 'url' => Report::getSearchURL()],
        ];
    }

    // ------------------------------------------------------------------
    // Lignes « À traiter »
    // ------------------------------------------------------------------

    /**
     * Clients sous l'objectif de délai de résolution sur la période (au moins 5 tickets résolus).
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>|null
     */
    private static function clientsUnderTarget(array $filters): ?array
    {
        $target = Config::getTarget('target_sla_ttr');
        if ($target === null) {
            return null;
        }
        $period = Period::fromFilters($filters);
        $t      = Ticket::getTable();
        $db     = DBConnection::getReadConnection();

        $iterator = $db->request([
            'SELECT'  => [
                "$t.entities_id",
                new QueryExpression('COUNT(*)', 'den'),
                new QueryExpression("SUM(CASE WHEN `$t`.`solvedate` <= `$t`.`time_to_resolve` THEN 1 ELSE 0 END)", 'num'),
            ],
            'FROM'    => $t,
            'WHERE'   => [
                "$t.id"     => Metrics::visibleTicketsCriteria($filters),
                "$t.status" => array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()),
                ['NOT' => ["$t.time_to_resolve" => null]],
                ["$t.solvedate" => ['>=', Period::sql($period->begin)]],
                ["$t.solvedate" => ['<', Period::sql($period->end)]],
            ],
            'GROUPBY' => ["$t.entities_id"],
            'HAVING'  => ['den' => ['>=', self::MIN_SLA_SAMPLE]],
        ]);

        $under = [];
        foreach ($iterator as $row) {
            $rate = round(100 * (int) $row['num'] / (int) $row['den'], 1);
            if ($rate < $target) {
                $under[(int) $row['entities_id']] = $rate;
            }
        }
        if ($under === []) {
            return null;
        }
        asort($under);
        $names = self::entityNames(array_keys($under));
        $worst = (float) reset($under);
        $tone  = Widget::status(Metrics::KIND_PERCENT, 'up', $worst, $target) === 'bad' ? 'bad' : 'warn';
        $objective = sprintf(__('objectif ≥ %s', 'advanceddashboard'), OverviewWidget::percent($target));

        if (count($under) === 1) {
            $id = (int) array_key_first($under);
            return [
                'tone'  => $tone,
                'label' => sprintf(__('%1$s sous l\'objectif de délai : %2$s', 'advanceddashboard'), $names[$id] ?? (string) $id, OverviewWidget::percent($worst)),
                'meta'  => $objective . ' · ' . $period->label(),
                'url'   => self::ticketUrl([
                    self::criterion(self::SEARCH_ENTITY, 'equals', $id),
                    self::criterion(self::SEARCH_SOLVE_DATE, 'morethan', Period::sql($period->begin)),
                    self::criterion(self::SEARCH_SOLVE_DATE, 'lessthan', Period::sql($period->end)),
                ], $filters),
                'action_label' => __('Voir', 'advanceddashboard'),
            ];
        }

        $list = [];
        foreach (array_slice($under, 0, 3, true) as $id => $rate) {
            $list[] = ($names[$id] ?? (string) $id) . ' ' . OverviewWidget::percent($rate);
        }
        return [
            'tone'  => $tone,
            'lead'  => self::int(count($under)),
            'label' => __('clients sous l\'objectif de délai', 'advanceddashboard'),
            'meta'  => implode(', ', $list) . (count($under) > 3 ? '…' : '') . ' · ' . $objective,
            'url'   => '',
        ];
    }

    /** @return array<string, mixed>|null */
    private static function reportsToReview(): ?array
    {
        if (
            !Plugin::isPluginActive('rapport')
            || !class_exists(Report::class)
            || !Session::haveRight(Report::$rightname, Report::VALIDATE)
        ) {
            return null;
        }
        $table = Report::getTable();
        $row = DBConnection::getReadConnection()->request([
            'SELECT' => [
                new QueryExpression('SUM(CASE WHEN `status` = ' . Report::STATUS_SUBMITTED . ' THEN 1 ELSE 0 END)', 'submitted'),
                new QueryExpression('SUM(CASE WHEN `status` = ' . Report::STATUS_TO_FIX . ' THEN 1 ELSE 0 END)', 'to_fix'),
                new QueryExpression('MIN(CASE WHEN `status` = ' . Report::STATUS_SUBMITTED . ' THEN `date_submit` END)', 'oldest'),
            ],
            'FROM'   => $table,
            'WHERE'  => getEntitiesRestrictCriteria($table, '', '', true),
        ])->current() ?? [];

        $submitted = (int) ($row['submitted'] ?? 0);
        $to_fix    = (int) ($row['to_fix'] ?? 0);
        if ($submitted + $to_fix === 0) {
            return null;
        }
        $meta = [];
        if ($submitted > 0 && $to_fix > 0) {
            $meta[] = sprintf(_n('%d à corriger par son auteur', '%d à corriger par leurs auteurs', $to_fix, 'advanceddashboard'), $to_fix);
        }
        if (!empty($row['oldest'])) {
            $meta[] = sprintf(__('le plus ancien attend depuis %s', 'advanceddashboard'), self::humanDelay(max(0, time() - (int) strtotime((string) $row['oldest']))));
        }

        return [
            'tone'  => 'warn',
            'lead'  => self::int($submitted > 0 ? $submitted : $to_fix),
            'label' => $submitted > 0
                ? _n('rapport d\'intervention à valider', 'rapports d\'intervention à valider', $submitted, 'advanceddashboard')
                : _n('rapport renvoyé pour correction', 'rapports renvoyés pour correction', $to_fix, 'advanceddashboard'),
            'meta'  => implode(' · ', $meta),
            'url'   => Report::getSearchURL(),
            'action_label' => $submitted > 0 ? __('Valider', 'advanceddashboard') : __('Voir', 'advanceddashboard'),
        ];
    }

    /** Contrats sans reconduction tacite qui arrivent à échéance dans les 60 jours. */
    private static function contractsEnding(): ?array
    {
        if (!Contract::canView()) {
            return null;
        }
        $table = Contract::getTable();
        $today = new DateTimeImmutable('today');
        $limit = $today->modify('+60 days');
        $end   = "DATE_ADD(`$table`.`begin_date`, INTERVAL `$table`.`duration` MONTH)";

        $iterator = DBConnection::getReadConnection()->request([
            'SELECT' => ["$table.id", "$table.name", "$table.entities_id", new QueryExpression($end, 'end_date')],
            'FROM'   => $table,
            'WHERE'  => array_merge(getEntitiesRestrictCriteria($table, '', '', true), [
                "$table.is_deleted"  => 0,
                "$table.is_template" => 0,
                ['NOT' => ["$table.begin_date" => null]],
                ["$table.duration" => ['>', 0]],
                ["$table.renewal" => ['<>', 1]],
                new QueryExpression("$end >= " . DBmysql::quoteValue($today->format('Y-m-d'))),
                new QueryExpression("$end < " . DBmysql::quoteValue($limit->format('Y-m-d'))),
                // Comme la liste des contrats : restrictions posées par les autres plugins.
                ...array_values(array_filter([SQLProvider::getDefaultWhereCriteria(Contract::class)])),
            ]),
            'ORDER'  => [new QueryExpression("$end ASC")],
        ]);
        $contracts = iterator_to_array($iterator, false);
        if ($contracts === []) {
            return null;
        }
        $first    = $contracts[0];
        $days     = (int) $today->diff((new DateTimeImmutable((string) $first['end_date']))->setTime(0, 0))->days;
        $in_days  = $days === 0
            ? __('aujourd\'hui', 'advanceddashboard')
            : sprintf(__('dans %d j', 'advanceddashboard'), $days);
        $end_date = (string) Html::convDate((string) $first['end_date']);

        if (count($contracts) === 1) {
            // Le client si le contrat est rangé dans son entité, sinon le nom du contrat.
            $entities_id = (int) $first['entities_id'];
            $who = $entities_id > 0 ? (self::entityNames([$entities_id])[$entities_id] ?? '') : '';
            return [
                'tone'  => 'warn',
                'lead'  => self::int(1),
                'label' => sprintf(__('contrat de %s arrive à échéance', 'advanceddashboard'), $who !== '' ? $who : (string) $first['name']),
                'meta'  => sprintf(__('échéance le %1$s (%2$s)', 'advanceddashboard'), $end_date, $in_days),
                'title' => (string) $first['name'],
                'url'   => Contract::getFormURLWithID((int) $first['id']),
                'action_label' => __('Renouveler', 'advanceddashboard'),
            ];
        }

        return [
            'tone'  => 'warn',
            'lead'  => self::int(count($contracts)),
            'label' => _n('contrat arrive à échéance dans les 60 jours', 'contrats arrivent à échéance dans les 60 jours', count($contracts), 'advanceddashboard'),
            'meta'  => sprintf(__('le premier : %1$s, le %2$s (%3$s)', 'advanceddashboard'), (string) $first['name'], $end_date, $in_days),
            'action_label' => __('Renouveler', 'advanceddashboard'),
            'url'   => Contract::getSearchURL() . '?' . Toolbox::append_params([
                'criteria' => [
                    self::criterion(20, 'morethan', $today->format('Y-m-d')),
                    self::criterion(20, 'lessthan', $limit->format('Y-m-d')),
                ],
                'reset'    => 'reset',
            ]),
        ];
    }

    /**
     * Notifications qui n'arrivent pas à partir, actions automatiques bloquées.
     *
     * @return list<array<string, mixed>>
     */
    private static function toolsHealth(): array
    {
        $db   = DBConnection::getReadConnection();
        $rows = [];

        $failed = (int) ($db->request([
            'COUNT' => 'cpt',
            'FROM'  => QueuedNotification::getTable(),
            'WHERE' => ['is_deleted' => 0, 'sent_try' => ['>', 0]],
        ])->current()['cpt'] ?? 0);
        if ($failed > 0) {
            $rows[] = [
                'tone'  => 'bad',
                'lead'  => self::int($failed),
                'label' => _n('notification en échec d\'envoi', 'notifications en échec d\'envoi', $failed, 'advanceddashboard'),
                'meta'  => __('vérifier la configuration des courriels', 'advanceddashboard'),
                'url'   => QueuedNotification::getSearchURL(),
                'action_label' => __('Résoudre', 'advanceddashboard'),
            ];
        }

        $stuck = (int) ($db->request([
            'COUNT' => 'cpt',
            'FROM'  => CronTask::getTable(),
            'WHERE' => [
                'state' => CronTask::STATE_RUNNING,
                ['lastrun' => ['<', Period::sql(new DateTimeImmutable('-2 hours'))]],
            ],
        ])->current()['cpt'] ?? 0);
        if ($stuck > 0) {
            $rows[] = [
                'tone'  => 'warn',
                'lead'  => self::int($stuck),
                'label' => _n('action automatique bloquée depuis plus de 2 h', 'actions automatiques bloquées depuis plus de 2 h', $stuck, 'advanceddashboard'),
                'url'   => CronTask::getSearchURL(),
                'action_label' => __('Résoudre', 'advanceddashboard'),
            ];
        }

        return $rows;
    }

    /** Garanties qui expirent dans les 90 jours. */
    private static function warrantiesEnding(): ?array
    {
        if (!Infocom::canView()) {
            return null;
        }
        $types = self::viewableAssetTypes();
        if ($types === []) {
            return null;
        }
        $table = Infocom::getTable();
        $today = new DateTimeImmutable('today');
        $end   = "DATE_ADD(`$table`.`warranty_date`, INTERVAL `$table`.`warranty_duration` MONTH)";

        $count = (int) (DBConnection::getReadConnection()->request([
            'COUNT' => 'cpt',
            'FROM'  => $table,
            'WHERE' => array_merge(getEntitiesRestrictCriteria($table, '', '', true), [
                "$table.itemtype" => $types,
                ['NOT' => ["$table.warranty_date" => null]],
                ["$table.warranty_duration" => ['>', 0]],
                new QueryExpression("$end >= " . DBmysql::quoteValue($today->format('Y-m-d'))),
                new QueryExpression("$end < " . DBmysql::quoteValue($today->modify('+90 days')->format('Y-m-d'))),
            ]),
        ])->current()['cpt'] ?? 0);
        if ($count === 0) {
            return null;
        }
        return [
            'tone'  => 'info',
            'lead'  => self::int($count),
            'label' => _n('garantie expire dans les 90 jours', 'garanties expirent dans les 90 jours', $count, 'advanceddashboard'),
            'url'   => '',
        ];
    }

    /**
     * Alertes de supervision encore ouvertes (les 3 plus urgentes).
     *
     * @return list<array<string, mixed>>
     */
    private static function supervisionAlerts(): array
    {
        if (!Ticket::canView()) {
            return [];
        }
        $t    = Ticket::getTable();
        $rows = [];
        foreach (
            DBConnection::getReadConnection()->request([
                'SELECT' => ["$t.id", "$t.name", "$t.priority", "$t.date"],
                'FROM'   => $t,
                'WHERE'  => [
                    "$t.id"     => Metrics::visibleTicketsCriteria([]),
                    "$t.status" => Ticket::getNotSolvedStatusArray(),
                    ["$t.name" => ['LIKE', self::likePrefix(self::ZABBIX_PREFIX)]],
                ],
                'ORDER'  => ["$t.priority DESC", "$t.date DESC"],
                'LIMIT'  => 3,
            ]) as $ticket
        ) {
            $name = substr((string) $ticket['name'], strlen(self::ZABBIX_PREFIX));
            $rows[] = [
                'tone'  => (int) $ticket['priority'] >= 4 ? 'bad' : 'warn',
                'label' => $name,
                'meta'  => sprintf(__('alerte supervision %s', 'advanceddashboard'), self::ago((string) $ticket['date'], new DateTimeImmutable())),
                'url'   => Ticket::getFormURLWithID((int) $ticket['id']),
            ];
        }
        return $rows;
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /**
     * Ligne d'un ticket : échéance en clair, état tiré de l'échéance.
     *
     * @param array<string, mixed> $ticket
     *
     * @return array<string, mixed>
     */
    private static function ticketRow(array $ticket, DateTimeImmutable $now): array
    {
        $tone = 'info';
        $meta = '';
        if ((int) $ticket['status'] === CommonITILObject::WAITING) {
            $meta = sprintf(__('en attente %s', 'advanceddashboard'), self::ago((string) ($ticket['begin_waiting_date'] ?? ''), $now));
        } elseif (!empty($ticket['time_to_resolve'])) {
            $due   = new DateTimeImmutable((string) $ticket['time_to_resolve']);
            $delay = $due->getTimestamp() - $now->getTimestamp();
            if ($delay < 0) {
                $tone = 'bad';
                $meta = sprintf(__('en retard de %s', 'advanceddashboard'), self::humanDelay(-$delay));
            } else {
                $tone = $delay < 4 * HOUR_TIMESTAMP ? 'warn' : 'info';
                $meta = $due->format('Y-m-d') === $now->format('Y-m-d')
                    ? sprintf(__('échéance aujourd\'hui à %s', 'advanceddashboard'), $due->format('H:i'))
                    : sprintf(__('échéance le %s', 'advanceddashboard'), Html::convDateTime($due->format('Y-m-d H:i:s')));
            }
        }
        if ((int) $ticket['priority'] >= 5) {
            $meta = implode(' · ', array_filter([(string) Ticket::getPriorityName((int) $ticket['priority']), $meta]));
        }

        return [
            'tone'        => $tone,
            'label'       => sprintf('#%d · %s', (int) $ticket['id'], (string) $ticket['name']),
            'meta'        => $meta,
            'url'         => Ticket::getFormURLWithID((int) $ticket['id']),
            'entities_id' => (int) $ticket['entities_id'],
        ];
    }

    /** Tickets dont l'utilisateur connecté est technicien. */
    private static function assignedToMe(): QuerySubQuery
    {
        return new QuerySubQuery([
            'SELECT' => 'tickets_id',
            'FROM'   => Ticket_User::getTable(),
            'WHERE'  => ['type' => CommonITILActor::ASSIGN, 'users_id' => Session::getLoginUserID()],
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<mixed>
     */
    private static function scopeWhere(string $scope, array $filters): array
    {
        $t     = Ticket::getTable();
        $where = ["$t.id" => Metrics::visibleTicketsCriteria($filters)];
        if ($scope === 'mine') {
            $where[] = ["$t.id" => self::assignedToMe()];
        }
        return $where;
    }

    /** @return list<array<string, mixed>> */
    private static function scopeCriteria(string $scope): array
    {
        return $scope === 'mine' ? [self::criterion(self::SEARCH_ASSIGNED_TECH, 'equals', 'myself')] : [];
    }

    /**
     * @internal partagé avec OverviewProvider
     *
     * @return list<class-string>
     */
    public static function viewableAssetTypes(): array
    {
        $types = array_keys(self::ASSET_TYPES);
        foreach (AssetDefinitionManager::getInstance()->getDefinitions(true) as $definition) {
            $types[] = $definition->getAssetClassName();
        }
        return array_values(array_filter($types, static fn(string $itemtype) => $itemtype::canView()));
    }

    /**
     * Lignes du parc : une par type d'équipement. Le matériel réseau en a une par type renseigné sur
     * les fiches (Switch, Pare-feu…), ou une seule si aucune fiche n'a de type.
     *
     * Noms et types sont lus en base à chaque affichage : renommer, ajouter ou supprimer un type dans
     * GLPI suffit, rien n'est à changer ici.
     *
     * @internal partagé avec OverviewProvider
     *
     * @return list<array{itemtype: class-string, label: string, named: bool, icon: string, count: int, where: array<mixed>, url: string}>
     *         « named » : le nom est un intitulé, sans pluriel
     */
    public static function assetFamilies(): array
    {
        $db       = DBConnection::getReadConnection();
        $families = [];
        foreach (self::viewableAssetTypes() as $itemtype) {
            $table = $itemtype::getTable();
            $where = self::assetWhere($itemtype);
            $icon  = self::ASSET_TYPES[$itemtype] ?? (string) $itemtype::getIcon();

            $kinds = $itemtype === NetworkEquipment::class ? self::networkFamilies($where, $icon) : [];
            if ($kinds !== []) {
                array_push($families, ...$kinds);
                continue;
            }
            $count = (int) ($db->request(['COUNT' => 'cpt', 'FROM' => $table, 'WHERE' => $where])->current()['cpt'] ?? 0);

            $families[] = [
                'itemtype' => $itemtype,
                'label'    => (string) $itemtype::getTypeName($count === 0 ? Session::getPluralNumber() : $count),
                'named'    => false,
                'icon'     => $icon,
                'count'    => $count,
                'where'    => $where,
                'url'      => (string) $itemtype::getSearchURL(),
            ];
        }
        return $families;
    }

    /**
     * Matériel réseau par type, le plus nombreux d'abord ; les fiches sans type à la fin.
     *
     * @param array<mixed> $where fiches comptées
     *
     * @return list<array<string, mixed>> lignes d'assetFamilies ; vide si aucune fiche n'a de type
     */
    private static function networkFamilies(array $where, string $icon): array
    {
        $table  = NetworkEquipment::getTable();
        $field  = $table . '.' . NetworkEquipmentType::getForeignKeyField();
        $family = static fn(string $label, int $count, array $ids) => [
            'itemtype' => NetworkEquipment::class,
            'label'    => $label,
            'named'    => true,
            'icon'     => $icon,
            'count'    => $count,
            'where'    => array_merge($where, [$field => $ids]),
            'url'      => NetworkEquipment::getSearchURL() . '?' . Toolbox::append_params([
                'criteria' => [self::criterion(self::SEARCH_ASSET_TYPE, 'equals', $ids[0])],
                'reset'    => 'reset',
            ]),
        ];

        $families = [];
        $untyped  = [];
        foreach (
            DBConnection::getReadConnection()->request([
                'SELECT'  => [$field, new QueryExpression('COUNT(*)', 'nb')],
                'FROM'    => $table,
                'WHERE'   => $where,
                'GROUPBY' => [$field],
            ]) as $row
        ) {
            $id   = (int) $row[NetworkEquipmentType::getForeignKeyField()];
            $name = $id === 0 ? '' : trim((string) Dropdown::getDropdownName(NetworkEquipmentType::getTable(), $id, false, true, false, ''));
            if ($name === '' || $name === '&nbsp;') {
                $untyped[$id] = (int) $row['nb'];
                continue;
            }
            $families[] = $family($name, (int) $row['nb'], [$id]);
        }
        if ($families === []) {
            return [];
        }
        usort($families, static fn(array $a, array $b) => ($b['count'] <=> $a['count']) ?: strnatcasecmp($a['label'], $b['label']));
        if ($untyped !== []) {
            ksort($untyped);
            $families[] = $family(__('Réseau sans type', 'advanceddashboard'), array_sum($untyped), array_keys($untyped));
        }
        return $families;
    }

    /**
     * @internal partagé avec OverviewProvider
     *
     * @param class-string $itemtype
     *
     * @return array<mixed>
     */
    public static function assetWhere(string $itemtype): array
    {
        $table = $itemtype::getTable();
        return array_merge(getEntitiesRestrictCriteria($table, '', '', (new $itemtype())->maybeRecursive()), [
            "$table.is_deleted"  => 0,
            "$table.is_template" => 0,
        ], $itemtype::getSystemSQLCriteria($table)); // les types ajoutés à GLPI partagent une même table
    }

    /**
     * D'où vient un ticket : son client. Quand l'ingénieur travaille chez un client à la fois (plugin
     * custombranding), tous les tickets sont du même : son contrat, s'il en a un.
     *
     * @param array<int, int|string> $tickets identifiant du ticket => entité
     *
     * @return array<int, string> identifiant du ticket => nom
     */
    private static function ticketOrigins(array $tickets): array
    {
        if (
            Plugin::isPluginActive('custombranding')
            && class_exists(PluginCustombrandingClientspace::class)
            && PluginCustombrandingClientspace::getCurrent() !== null
        ) {
            return PluginCustombrandingClientlist::getTicketContracts(array_keys($tickets));
        }

        $names = self::entityNames($tickets);
        return array_map(static fn($entities_id): string => $names[(int) $entities_id] ?? '', $tickets);
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int, string>
     */
    private static function entityNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach (DBConnection::getReadConnection()->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $ids]]) as $entity) {
            $names[(int) $entity['id']] = (string) $entity['name'];
        }
        return $names;
    }

    /** « il y a 3 j », « hier », « il y a 2 h ». */
    private static function ago(string $date, DateTimeImmutable $now): string
    {
        if ($date === '') {
            return '';
        }
        $seconds = $now->getTimestamp() - (new DateTimeImmutable($date))->getTimestamp();
        if ($seconds < 0) {
            return '';
        }
        if ($seconds >= DAY_TIMESTAMP && $seconds < 2 * DAY_TIMESTAMP) {
            return __('hier', 'advanceddashboard');
        }
        return sprintf(__('il y a %s', 'advanceddashboard'), self::humanDelay($seconds));
    }

    /** « 25 min », « 1 h 40 », « 3 j ». */
    private static function humanDelay(int $seconds): string
    {
        if ($seconds < HOUR_TIMESTAMP) {
            return sprintf(__('%d min', 'advanceddashboard'), max(1, intdiv($seconds, MINUTE_TIMESTAMP)));
        }
        if ($seconds < DAY_TIMESTAMP) {
            $hours   = intdiv($seconds, HOUR_TIMESTAMP);
            $minutes = intdiv($seconds % HOUR_TIMESTAMP, MINUTE_TIMESTAMP);
            return $minutes > 0
                ? sprintf(__('%1$d h %2$02d', 'advanceddashboard'), $hours, $minutes)
                : sprintf(__('%d h', 'advanceddashboard'), $hours);
        }
        return sprintf(__('%d j', 'advanceddashboard'), intdiv($seconds, DAY_TIMESTAMP));
    }

    private static function int(int $value): string
    {
        return Html::formatNumber($value, false, 0);
    }

    /** Motif LIKE « commence par » (les jokers du préfixe sont échappés). */
    private static function likePrefix(string $prefix): string
    {
        return addcslashes($prefix, '\\%_') . '%';
    }

    /** Table des rapports, ou null si l'utilisateur ne peut pas les voir. */
    private static function rapportTable(): ?string
    {
        if (
            !Plugin::isPluginActive('rapport')
            || !class_exists(Report::class)
            || !Session::haveRight(Report::$rightname, READ)
        ) {
            return null;
        }
        return Report::getTable();
    }

    /**
     * Panneau sans données quand les rapports ne sont pas ouverts au profil.
     *
     * @return array<string, mixed>
     */
    private static function rapportClosed(string $label): array
    {
        return [
            'label' => $label,
            'icon'  => 'ti ti-file-text',
            'empty' => __('Les rapports d\'intervention ne sont pas ouverts à votre profil.', 'advanceddashboard'),
        ];
    }

    /**
     * @internal partagé avec OverviewProvider
     *
     * @param array<string, mixed> $params
     *
     * @return array{label: string, apply_filters: array<string, mixed>}
     */
    public static function params(array $params): array
    {
        return [
            'label'         => (string) ($params['label'] ?? ''),
            'apply_filters' => is_array($params['apply_filters'] ?? null) ? $params['apply_filters'] : [],
        ];
    }

    /**
     * @internal partagé avec OverviewProvider
     *
     * @return array<string, mixed>
     */
    public static function notOld(): array
    {
        return self::criterion(self::SEARCH_STATUS, 'equals', 'notold');
    }

    /**
     * @internal partagé avec OverviewProvider
     *
     * @return array<string, mixed>
     */
    public static function criterion(int $field, string $searchtype, int|string $value): array
    {
        return ['link' => 'AND', 'field' => $field, 'searchtype' => $searchtype, 'value' => $value];
    }

    /**
     * Lien vers la recherche des tickets, filtres du tableau de bord compris (sauf les dates).
     *
     * @internal partagé avec OverviewProvider
     *
     * @param list<array<string, mixed>> $criteria
     * @param array<string, mixed>       $filters
     */
    public static function ticketUrl(array $criteria, array $filters): string
    {
        unset($filters['dates']);
        $base = GlpiProvider::getSearchFiltersCriteria(Ticket::getTable(), $filters)['criteria'] ?? [];

        return Ticket::getSearchURL() . '?' . Toolbox::append_params([
            'criteria' => array_merge($base, $criteria),
            'reset'    => 'reset',
        ]);
    }
}
