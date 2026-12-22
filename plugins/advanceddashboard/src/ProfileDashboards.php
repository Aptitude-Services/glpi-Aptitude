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

use Config as GlpiConfig;
use Glpi\Dashboard\Dashboard;
use Glpi\Dashboard\Item;
use Glpi\Dashboard\Right;
use Plugin;
use Profile;
use Toolbox;

/**
 * Tableaux par profil, créés à l'installation :
 *  - « Vue générale » : administrateurs (Super-Admin, Admin, superviseurs) ;
 *  - « Ma journée » : ingénieurs et techniciens ;
 *  - « Mes demandes et mon parc » : administrateurs d'une entité cliente (interface standard).
 *
 * Chaque tableau est partagé avec les profils dont le nom correspond (bouton « Partager »
 * du tableau pour ajuster). Un profil sans le droit « Tableau de bord » ne voit que les
 * tableaux partagés avec lui. Chaque carte ne montre que ce que l'utilisateur peut voir.
 */
final class ProfileDashboards
{
    public const KEY_GENERAL = 'advdash-general';
    public const KEY_MYDAY   = 'advdash-myday';
    public const KEY_CLIENT  = 'advdash-client';

    /** Version de la disposition de la « Vue générale », gardée dans la configuration du plugin. */
    public const GENERAL_LAYOUT_KEY = 'general_layout';
    private const GENERAL_LAYOUT    = 2;

    /** @return list<string> */
    public static function getKeys(): array
    {
        return [self::KEY_GENERAL, self::KEY_MYDAY, self::KEY_CLIENT];
    }

    /** @return array<string, string> clé => nom */
    public static function getNames(): array
    {
        return [
            self::KEY_GENERAL => __('Vue générale', 'advanceddashboard'),
            self::KEY_MYDAY   => __('Ma journée', 'advanceddashboard'),
            self::KEY_CLIENT  => __('Mes demandes et mon parc', 'advanceddashboard'),
        ];
    }

    /**
     * Hook « dashboard_defaults » (bouton « Réinitialiser » des tableaux de bord).
     *
     * @param array<int, array<string, mixed>>|null $defaults
     *
     * @return array<int, array<string, mixed>>
     */
    public static function registerDefaults(?array $defaults = null): array
    {
        $defaults ??= [];
        foreach (self::getNames() as $key => $name) {
            $defaults[] = [
                'key'     => $key,
                'name'    => $name,
                'context' => 'core',
                'items'   => self::getItems($key),
            ];
        }
        return $defaults;
    }

    /**
     * Cartes d'un tableau (grille de 26 colonnes).
     *
     * @return list<array<string, mixed>>
     */
    public static function getItems(string $key): array
    {
        $items = [];
        $add   = static function (string $card_id, int $x, int $y, int $width, int $height, string $widgettype, array $options = []) use (&$items, $key): void {
            $items[] = [
                'x'            => $x,
                'y'            => $y,
                'width'        => $width,
                'height'       => $height,
                'gridstack_id' => $card_id . '_' . $key,
                'card_id'      => $card_id,
                'card_options' => $options + [
                    'color'        => '#ffffff',
                    'widgettype'   => $widgettype,
                    'use_gradient' => '0',
                    'limit'        => '10',
                ],
            ];
        };
        $rapport = Plugin::isPluginActive('rapport');

        switch ($key) {
            case self::KEY_GENERAL:
                $add('advdash_ov_stats', 0, 0, 26, 3, Cards::TYPE_STATS);
                // Ce qui demande une action, puis l'activité de la période.
                $add('advdash_todo', 0, 3, 13, 5, Cards::TYPE_TODO);
                $add('advdash_ov_trend', 13, 3, 13, 5, Cards::TYPE_TREND);
                // Clients et parc.
                $add('advdash_ov_clients', 0, 8, 16, 5, Cards::TYPE_CLIENTS);
                $add('advdash_ov_assets', 16, 8, 10, 5, Cards::TYPE_ASSETS);
                break;

            case self::KEY_MYDAY:
                $add('advdash_my_tickets', 0, 0, 15, 7, Cards::TYPE_PANEL);
                $add('advdash_my_day', 15, 0, 11, 7, Cards::TYPE_PANEL);
                $add('advdash_my_open_by_priority', 0, 7, 9, 5, Cards::TYPE_DONUT);
                $add('advdash_my_open_by_status', 9, 7, 9, 5, Cards::TYPE_DONUT);
                $add('advdash_my_sla', 18, 7, 8, 5, Cards::TYPE_RING);
                $add('advdash_parc', 0, 12, $rapport ? 13 : 26, 6, Cards::TYPE_PANEL);
                if ($rapport) {
                    $add('advdash_my_reports', 13, 12, 13, 6, Cards::TYPE_PANEL);
                }
                break;

            case self::KEY_CLIENT:
                $add('advdash_my_requests', 0, 0, 14, 7, Cards::TYPE_PANEL);
                $add('advdash_parc', 14, 0, 12, 7, Cards::TYPE_PANEL);
                $add('advdash_open_by_status', 0, 7, 9, 5, Cards::TYPE_DONUT);
                $add('advdash_created_by_category', 9, 7, 9, 5, Cards::TYPE_DONUT);
                $add('advdash_kpi_sla_ttr', 18, 7, 8, 5, Cards::TYPE_RING);
                if ($rapport) {
                    $add('advdash_recent_reports', 0, 12, 26, 5, Cards::TYPE_PANEL);
                }
                break;
        }

        return $items;
    }

    /**
     * Profils de l'interface standard auxquels partager chaque tableau, d'après leur nom.
     *
     * @return array<string, list<int>> clé => identifiants de profils
     */
    public static function matchProfiles(): array
    {
        global $DB;

        $matches = array_fill_keys(self::getKeys(), []);
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Profile::getTable(), 'WHERE' => ['interface' => 'central']]) as $profile) {
            $key = self::keyForProfileName((string) $profile['name']);
            if ($key !== null) {
                $matches[$key][] = (int) $profile['id'];
            }
        }
        return $matches;
    }

    /** Tableau qui convient à un nom de profil (null : aucun). */
    public static function keyForProfileName(string $name): ?string
    {
        $slug = Toolbox::slugify($name);
        if (str_contains($slug, 'client')) {
            return self::KEY_CLIENT;
        }
        foreach (['techni', 'ingenieur', 'hotliner', 'support'] as $needle) {
            if (str_contains($slug, $needle)) {
                return self::KEY_MYDAY;
            }
        }
        // « Direction » n'en fait pas partie : ce profil a son tableau « Pilotage – Direction ».
        if (in_array($slug, ['super-admin', 'superadmin', 'admin', 'administrateur', 'supervisor', 'superviseur'], true)) {
            return self::KEY_GENERAL;
        }
        return null;
    }

    /**
     * Crée les tableaux manquants. Les tableaux existants ne sont pas touchés (ils ont pu être
     * personnalisés), sauf la « Vue générale », refaite une seule fois en version 1.2.0.
     */
    public static function install(): void
    {
        global $DB;

        $table    = Dashboard::getTable();
        $profiles = self::matchProfiles();
        $now      = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        foreach (self::getNames() as $key => $name) {
            if (countElementsInTable($table, ['key' => $key]) > 0) {
                continue;
            }
            // Écriture directe, comme DefaultDashboard : public (users_id 0), utilisable en ligne de commande.
            $DB->insert($table, [
                'key'           => $key,
                'name'          => $name,
                'context'       => 'core',
                'users_id'      => 0,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
            $id = (int) $DB->insertId();
            Item::addForDashboard($id, self::getItems($key));
            if ($profiles[$key] !== []) {
                Right::addForDashboard($id, ['profiles_id' => $profiles[$key]]);
            }
            if ($key === self::KEY_GENERAL) {
                self::storeGeneralLayout();
            }
        }

        self::updateGeneralLayout();
    }

    /** Nouvelle disposition de la « Vue générale » : une fois, les réglages faits ensuite sont gardés. */
    private static function updateGeneralLayout(): void
    {
        $stored = GlpiConfig::getConfigurationValues(Config::CONTEXT, [self::GENERAL_LAYOUT_KEY]);
        if ((int) ($stored[self::GENERAL_LAYOUT_KEY] ?? 1) >= self::GENERAL_LAYOUT) {
            return;
        }
        $dashboard = new Dashboard(self::KEY_GENERAL);
        if ($dashboard->getFromDB(self::KEY_GENERAL)) {
            $dashboard->saveItems(self::getItems(self::KEY_GENERAL));
        }
        self::storeGeneralLayout();
    }

    private static function storeGeneralLayout(): void
    {
        GlpiConfig::setConfigurationValues(Config::CONTEXT, [self::GENERAL_LAYOUT_KEY => self::GENERAL_LAYOUT]);
    }

    public static function uninstall(): void
    {
        foreach (self::getKeys() as $key) {
            $dashboard = new Dashboard($key);
            if ($dashboard->getFromDB($key)) {
                $dashboard->delete(['key' => $key]);
            }
        }
    }
}
