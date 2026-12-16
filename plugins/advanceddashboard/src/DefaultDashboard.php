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

use Glpi\Dashboard\Dashboard;
use Glpi\Dashboard\Item;
use Plugin;

/**
 * Tableau de bord « Pilotage – Direction », créé à l'installation.
 *
 * Il est public (visible par tout profil ayant le droit de voir les tableaux de bord) ;
 * chaque carte ne montre que les tickets que l'utilisateur a le droit de voir.
 * Il apparaît aussi dans « Réinitialiser » des tableaux de bord (hook dashboard_defaults).
 */
final class DefaultDashboard
{
    public const KEY = 'advdash-direction';

    /**
     * Hook « dashboard_defaults ».
     *
     * @param array<int, array<string, mixed>>|null $defaults
     *
     * @return array<int, array<string, mixed>>
     */
    public static function registerDefaults(?array $defaults = null): array
    {
        $defaults ??= [];
        $defaults[] = [
            'key'     => self::KEY,
            'name'    => self::getName(),
            'context' => 'core',
            'items'   => self::getItems(),
        ];
        // Un seul point d'accroche par plugin : on y ajoute les tableaux par profil.
        return ProfileDashboards::registerDefaults($defaults);
    }

    public static function getName(): string
    {
        return __('Pilotage – Direction', 'advanceddashboard');
    }

    /**
     * Cartes du tableau de bord (grille de 26 colonnes).
     *
     * @return list<array<string, mixed>>
     */
    public static function getItems(): array
    {
        $white = '#ffffff';
        $items = [];
        $add   = static function (string $card_id, int $x, int $y, int $width, int $height, string $widgettype, array $options = []) use (&$items, $white): void {
            $items[] = [
                'x'            => $x,
                'y'            => $y,
                'width'        => $width,
                'height'       => $height,
                'gridstack_id' => $card_id . '_' . self::KEY,
                'card_id'      => $card_id,
                'card_options' => $options + [
                    'color'        => $white,
                    'widgettype'   => $widgettype,
                    'use_gradient' => '0',
                    'limit'        => '10',
                ],
            ];
        };

        // Volumes et délais.
        $add('advdash_kpi_created', 0, 0, 5, 3, Cards::TYPE_KPI);
        $add('advdash_kpi_solved', 5, 0, 5, 3, Cards::TYPE_KPI);
        $add('advdash_kpi_backlog', 10, 0, 5, 3, Cards::TYPE_KPI);
        $add('advdash_kpi_mtta', 15, 0, 5, 3, Cards::TYPE_KPI);
        $add('advdash_kpi_mttr', 20, 0, 6, 3, Cards::TYPE_KPI);

        // Qualité de service.
        $add('advdash_kpi_sla_ttr', 0, 3, 5, 4, Cards::TYPE_GAUGE);
        $add('advdash_kpi_sla_tto', 5, 3, 5, 4, Cards::TYPE_GAUGE);
        $add('advdash_kpi_reopen', 10, 3, 5, 4, Cards::TYPE_GAUGE);
        $add('advdash_kpi_direct', 15, 3, 5, 4, Cards::TYPE_GAUGE);
        $add('advdash_backlog_age', 20, 3, 6, 4, 'bar', ['color' => '#4a87e0', 'use_gradient' => '1']);

        // Clients et équipe.
        $add('advdash_ranking_clients', 0, 7, 13, 5, Cards::TYPE_TABLE);
        $add('advdash_ranking_technicians', 13, 7, 13, 5, Cards::TYPE_TABLE);

        // Tendances.
        $add('advdash_sla_trend', 0, 12, 13, 5, 'lines', ['legend' => '1']);
        $add('advdash_heatmap', 13, 12, 13, 5, Cards::TYPE_HEATMAP);

        // Rapports d'intervention (plugin Rapport).
        if (Plugin::isPluginActive('rapport')) {
            $add('advdash_rapport_status', 0, 17, 13, 3, 'summaryNumbers');
            $add('advdash_rapport_causes', 13, 17, 13, 4, 'hbar', ['color' => '#f59f00', 'use_gradient' => '1']);
        }

        return $items;
    }

    /** Crée le tableau de bord s'il n'existe pas (jamais écrasé : il a pu être personnalisé). */
    public static function install(): void
    {
        global $DB;

        $table = Dashboard::getTable();
        if (countElementsInTable($table, ['key' => self::KEY]) > 0) {
            return;
        }

        // Écriture directe : Dashboard::saveNew() attribuerait le tableau à l'utilisateur
        // connecté (privé) et n'est pas utilisable en ligne de commande.
        $DB->insert($table, [
            'key'           => self::KEY,
            'name'          => self::getName(),
            'context'       => 'core',
            'users_id'      => 0,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'date_mod'      => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
        Item::addForDashboard((int) $DB->insertId(), self::getItems());
    }

    public static function uninstall(): void
    {
        // Comme la suppression depuis l'interface (ajax/dashboard.php).
        $dashboard = new Dashboard(self::KEY);
        if ($dashboard->getFromDB(self::KEY)) {
            $dashboard->delete(['key' => self::KEY]);
        }
    }
}
