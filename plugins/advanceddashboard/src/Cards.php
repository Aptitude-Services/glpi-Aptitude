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

        return $cards;
    }

    private static function picsUrl(): string
    {
        global $CFG_GLPI;
        // GLPI sert le dossier « public/ » du plugin à la racine de son URL.
        return $CFG_GLPI['root_doc'] . '/plugins/advanceddashboard/pics';
    }
}
