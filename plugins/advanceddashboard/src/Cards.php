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

use Computer;
use Glpi\Dashboard\Filter;
use GlpiPlugin\Rapport\Report;
use Plugin;
use Session;
use Ticket;

/**
 * Catalogue des cartes et des types de widgets déclarés au moteur natif.
 */
final class Cards
{
    public const TYPE_KPI     = 'advdashKpi';
    public const TYPE_GAUGE   = 'advdashGauge';
    public const TYPE_HEATMAP = 'advdashHeatmap';
    public const TYPE_TABLE   = 'advdashTable';
    public const TYPE_PANEL   = 'advdashPanel';
    public const TYPE_DONUT   = 'advdashDonut';
    public const TYPE_RING    = 'advdashRing';

    /** Blocs de la « Vue générale ». */
    public const TYPE_STATS         = 'advdashOvStats';
    public const TYPE_TODO          = 'advdashOvTodo';
    public const TYPE_TREND         = 'advdashOvTrend';
    public const TYPE_CLIENTS       = 'advdashOvClients';
    public const TYPE_ASSETS        = 'advdashOvAssets';

    /** Widgets natifs qui savent aussi afficher une répartition simple. */
    private const NATIVE_SPLIT_TYPES = ['pie', 'donut', 'halfdonut', 'hbar', 'bar'];

    /**
     * Hook « dashboard_types ».
     *
     * @param array<string, mixed>|null $types types déjà ajoutés par d'autres plugins
     *
     * @return array<string, mixed>
     */
    public static function registerTypes(?array $types = null): array
    {
        $types ??= [];
        $pics = self::picsUrl();

        return array_merge($types, [
            self::TYPE_KPI => [
                'label'    => __('Indicateur avec tendance', 'advanceddashboard'),
                'function' => Widget::class . '::kpi',
                'image'    => "$pics/kpi.svg",
                'width'    => 4,
                'height'   => 3,
            ],
            self::TYPE_GAUGE => [
                'label'    => __('Jauge', 'advanceddashboard'),
                'function' => Widget::class . '::gauge',
                'image'    => "$pics/gauge.svg",
                'width'    => 4,
                'height'   => 4,
            ],
            self::TYPE_HEATMAP => [
                'label'    => __('Carte de chaleur', 'advanceddashboard'),
                'function' => Widget::class . '::heatmap',
                'image'    => "$pics/heatmap.svg",
                'width'    => 8,
                'height'   => 5,
            ],
            self::TYPE_TABLE => [
                'label'    => __('Classement', 'advanceddashboard'),
                'function' => Widget::class . '::table',
                'image'    => "$pics/table.svg",
                'limit'    => true,
                'width'    => 9,
                'height'   => 5,
            ],
            self::TYPE_PANEL => [
                'label'    => __('Panneau : actions et chiffres', 'advanceddashboard'),
                'function' => GeneralWidget::class . '::panel',
                'image'    => "$pics/panel.svg",
                'width'    => 9,
                'height'   => 6,
            ],
            self::TYPE_DONUT => [
                'label'    => __('Anneau avec légende', 'advanceddashboard'),
                'function' => GeneralWidget::class . '::donut',
                'image'    => "$pics/donut.svg",
                'width'    => 8,
                'height'   => 5,
            ],
            self::TYPE_RING => [
                'label'    => __('Anneau de pourcentage', 'advanceddashboard'),
                'function' => GeneralWidget::class . '::ring',
                'image'    => "$pics/ring.svg",
                'width'    => 6,
                'height'   => 4,
            ],
            self::TYPE_STATS => [
                'label'    => __('Chiffres clés', 'advanceddashboard'),
                'function' => OverviewWidget::class . '::stats',
                'image'    => "$pics/kpi.svg",
                'width'    => 26,
                'height'   => 3,
            ],
            self::TYPE_TODO => [
                'label'    => __('Liste d\'actions avec boutons', 'advanceddashboard'),
                'function' => OverviewWidget::class . '::todo',
                'image'    => "$pics/panel.svg",
                'width'    => 13,
                'height'   => 5,
            ],
            self::TYPE_TREND => [
                'label'    => __('Courbes créés et résolus', 'advanceddashboard'),
                'function' => OverviewWidget::class . '::trend',
                'image'    => "$pics/trend.svg",
                'width'    => 13,
                'height'   => 5,
            ],
            self::TYPE_CLIENTS => [
                'label'    => __('Tableau des clients avec logo', 'advanceddashboard'),
                'function' => OverviewWidget::class . '::clients',
                'image'    => "$pics/table.svg",
                'limit'    => true,
                'width'    => 16,
                'height'   => 5,
            ],
            self::TYPE_ASSETS => [
                'label'    => __('Parc : connectés et opérationnels', 'advanceddashboard'),
                'function' => OverviewWidget::class . '::assets',
                'image'    => "$pics/gauge.svg",
                'width'    => 10,
                'height'   => 5,
            ],
        ]);
    }

    /**
     * Hook « dashboard_cards ».
     *
     * @param array<string, mixed>|null $cards cartes déjà ajoutées par d'autres plugins
     *
     * @return array<string, mixed>
     */
    public static function registerCards(?array $cards = null): array
    {
        $cards ??= [];
        return array_merge($cards, self::getCards());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function getCards(): array
    {
        $group    = __('Pilotage avancé', 'advanceddashboard');
        $provider = Provider::class;
        $filters  = Filter::getAppliableFilters(Ticket::getTable());

        $cards = [];
        foreach (Metrics::getDefinitions() as $metric => $definition) {
            $types = [self::TYPE_KPI];
            if ($definition['kind'] === Metrics::KIND_PERCENT) {
                $types[] = self::TYPE_GAUGE;
                $types[] = self::TYPE_RING;
            }
            $cards["advdash_kpi_$metric"] = [
                'widgettype' => $types,
                'itemtype'   => '\\' . Ticket::class,
                'group'      => $group,
                'label'      => $definition['label'],
                'provider'   => "$provider::kpi",
                'args'       => ['metric' => $metric],
                'filters'    => $filters,
            ];
        }

        $cards['advdash_backlog_age'] = [
            'widgettype' => ['hbar', 'bar', 'pie', 'donut', 'halfdonut', 'multipleNumber', 'summaryNumbers'],
            'itemtype'   => '\\' . Ticket::class,
            'group'      => $group,
            'label'      => __('Âge des tickets en cours', 'advanceddashboard'),
            'provider'   => "$provider::backlogAge",
            'filters'    => $filters,
        ];
        $cards['advdash_heatmap'] = [
            'widgettype' => [self::TYPE_HEATMAP],
            'itemtype'   => '\\' . Ticket::class,
            'group'      => $group,
            'label'      => __('Créations de tickets par jour et par heure', 'advanceddashboard'),
            'provider'   => "$provider::heatmap",
            'filters'    => $filters,
        ];
        $cards['advdash_ranking_technicians'] = [
            'widgettype' => [self::TYPE_TABLE],
            'itemtype'   => '\\' . Ticket::class,
            'group'      => $group,
            'label'      => __('Charge et performance par technicien', 'advanceddashboard'),
            'provider'   => "$provider::rankingTechnicians",
            'filters'    => $filters,
        ];
        $cards['advdash_ranking_clients'] = [
            'widgettype' => [self::TYPE_TABLE],
            'itemtype'   => '\\' . Ticket::class,
            'group'      => $group,
            'label'      => __('Activité et SLA par client', 'advanceddashboard'),
            'provider'   => "$provider::rankingClients",
            'filters'    => $filters,
        ];
        $cards['advdash_sla_trend'] = [
            'widgettype' => ['lines', 'bars', 'areas'],
            'itemtype'   => '\\' . Ticket::class,
            'group'      => $group,
            'label'      => __('Respect des SLA sur 12 mois', 'advanceddashboard'),
            'provider'   => "$provider::slaTrend",
            'filters'    => $filters,
        ];

        // Plugin Rapport : seulement s'il est actif et que l'utilisateur voit les rapports.
        if (
            Plugin::isPluginActive('rapport')
            && class_exists(Report::class)
            && Session::haveRight(Report::$rightname, READ)
        ) {
            $rapport_filters = array_values(array_intersect(
                Filter::getAppliableFilters(Report::getTable()),
                Provider::RAPPORT_FILTERS
            ));
            $cards['advdash_rapport_status'] = [
                'widgettype' => ['summaryNumbers', 'multipleNumber', 'pie', 'donut', 'halfdonut', 'hbar', 'bar'],
                'itemtype'   => '\\' . Report::class,
                'group'      => $group,
                'label'      => __('Rapports d\'intervention par statut', 'advanceddashboard'),
                'provider'   => "$provider::rapportStatus",
                'filters'    => $rapport_filters,
            ];
            $cards['advdash_rapport_causes'] = [
                'widgettype' => ['pie', 'donut', 'halfdonut', 'hbar', 'bar', 'multipleNumber'],
                'itemtype'   => '\\' . Report::class,
                'group'      => $group,
                'label'      => __('Causes des incidents (rapports curatifs)', 'advanceddashboard'),
                'provider'   => "$provider::rapportCauses",
                'filters'    => $rapport_filters,
            ];
        }

        return array_merge($cards, self::getProfileCards($filters));
    }

    /**
     * Cartes des tableaux par profil (Vue générale, Ma journée, Mes demandes et mon parc).
     *
     * @param list<string> $filters filtres applicables aux tickets
     *
     * @return array<string, array<string, mixed>>
     */
    private static function getProfileCards(array $filters): array
    {
        $group    = __('Tableaux par profil', 'advanceddashboard');
        $provider = GeneralProvider::class;
        $ticket   = '\\' . Ticket::class;
        $split    = array_merge([self::TYPE_DONUT], self::NATIVE_SPLIT_TYPES);

        $card = static fn(string $label, string $method, array $types, array $extra = []) => $extra + [
            'widgettype' => $types,
            'itemtype'   => $ticket,
            'group'      => $group,
            'label'      => $label,
            'provider'   => "$provider::$method",
            'filters'    => $filters,
        ];

        $overview = static fn(string $method) => ['provider' => OverviewProvider::class . "::$method"];

        $cards = [
            // Vue générale (administrateurs).
            'advdash_ov_stats'   => $card(__('Chiffres clés', 'advanceddashboard'), 'stats', [self::TYPE_STATS], $overview('stats')),
            'advdash_todo'       => $card(__('À traiter', 'advanceddashboard'), 'todo', [self::TYPE_TODO, self::TYPE_PANEL]),
            'advdash_ov_trend'   => $card(__('Tendances & Activité', 'advanceddashboard'), 'trend', [self::TYPE_TREND], $overview('trend')),
            'advdash_ov_clients' => $card(__('Performances par client', 'advanceddashboard'), 'clients', [self::TYPE_CLIENTS], $overview('clients')),
            'advdash_ov_assets'  => $card(__('État du parc informatique', 'advanceddashboard'), 'assets', [self::TYPE_ASSETS], $overview('assets') + ['itemtype' => '\\' . Computer::class, 'filters' => []]),

            // Autres cartes générales (ancienne « Vue générale »), à ajouter au choix.
            'advdash_activity'  => $card(__('Activité', 'advanceddashboard'), 'activity', [self::TYPE_PANEL]),
            'advdash_open_by_status' => $card(__('Tickets en cours par statut', 'advanceddashboard'), 'openByStatus', $split, ['args' => ['scope' => 'all']]),
            'advdash_open_by_priority' => $card(__('Tickets en cours par priorité', 'advanceddashboard'), 'openByPriority', $split, ['args' => ['scope' => 'all']]),
            'advdash_created_by_category' => $card(__('Tickets créés par catégorie', 'advanceddashboard'), 'createdByCategory', $split, ['args' => ['scope' => 'all']]),
            'advdash_assets_by_state' => $card(__('État du parc', 'advanceddashboard'), 'assetsByState', $split, ['itemtype' => '\\' . Computer::class, 'filters' => []]),
            'advdash_parc'      => $card(__('Parc', 'advanceddashboard'), 'parc', [self::TYPE_PANEL], ['itemtype' => '\\' . Computer::class, 'filters' => []]),

            // Ma journée (ingénieurs).
            'advdash_my_tickets' => $card(__('Mes tickets', 'advanceddashboard'), 'myTickets', [self::TYPE_PANEL]),
            'advdash_my_day'     => $card(__('Aujourd\'hui', 'advanceddashboard'), 'myDay', [self::TYPE_PANEL], ['filters' => []]),
            'advdash_my_open_by_priority' => $card(__('Mes tickets en cours par priorité', 'advanceddashboard'), 'openByPriority', $split, ['args' => ['scope' => 'mine']]),
            'advdash_my_open_by_status' => $card(__('Mes tickets en cours par statut', 'advanceddashboard'), 'openByStatus', $split, ['args' => ['scope' => 'mine']]),
            'advdash_my_sla'     => $card(__('Mes délais respectés', 'advanceddashboard'), 'mySla', [self::TYPE_RING, self::TYPE_KPI, self::TYPE_GAUGE]),

            // Mes demandes et mon parc (clients).
            'advdash_my_requests' => $card(__('Mes demandes', 'advanceddashboard'), 'myRequests', [self::TYPE_PANEL]),
        ];

        // Déclarées même sans le droit « Rapports » : ces cartes sont dans les tableaux par
        // profil, et disent alors simplement que les rapports ne sont pas ouverts au profil.
        if (Plugin::isPluginActive('rapport') && class_exists(Report::class)) {
            $report = '\\' . Report::class;
            $cards['advdash_my_reports'] = $card(__('Mes rapports', 'advanceddashboard'), 'myReports', [self::TYPE_PANEL], ['itemtype' => $report, 'filters' => []]);
            $cards['advdash_recent_reports'] = $card(__('Rapports d\'intervention', 'advanceddashboard'), 'recentReports', [self::TYPE_PANEL], ['itemtype' => $report, 'filters' => []]);
        }

        return $cards;
    }

    private static function picsUrl(): string
    {
        global $CFG_GLPI;
        // GLPI sert le dossier « public/ » du plugin à la racine de son URL.
        return $CFG_GLPI['root_doc'] . '/plugins/advanceddashboard/pics';
    }
}
