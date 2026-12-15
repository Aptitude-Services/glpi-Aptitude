<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonGLPI;
use Session;

/**
 * Rubrique de menu principale « Rapports » :
 *   Curatif · Préventif · Trimestriel (listes filtrées par type) · COMEX (entité racine).
 *
 * GLPI nomme une rubrique ajoutée par un plugin d'après le premier élément qui s'y
 * inscrit. getMenuContent() renvoie donc les quatre entrées en une fois
 * (`is_multi_entries`), plus le titre de la rubrique. GLPI ignore les clés qui ne
 * sont pas des entrées (sans `page`), comme il le fait déjà pour `is_multi_entries`.
 */
class Menu extends CommonGLPI
{
    /** Clé de la rubrique dans le menu (secteur passé à Html::header()). */
    public const SECTOR = 'rapports';

    /** Clé de l'entrée COMEX. */
    public const COMEX = 'comex';

    private const ICONS = [
        Report::TYPE_CURATIF     => 'ti ti-tool',
        Report::TYPE_PREVENTIF   => 'ti ti-calendar-check',
        Report::TYPE_TRIMESTRIEL => 'ti ti-chart-bar',
    ];

    public static function getTypeName($nb = 0)
    {
        return Report::getTypeName(2);
    }

    public static function getIcon()
    {
        return Report::getIcon();
    }

    /** Au moins une entrée visible : la rubrique est ajoutée au menu. */
    public static function canView(): bool
    {
        return Session::haveRight(Report::$rightname, READ) || Comex::canUse();
    }

    /** Icône d'un type de rapport. */
    public static function typeIcon(string $type): string
    {
        return self::ICONS[$type] ?? Report::getIcon();
    }

    /** Liste des rapports d'un type ($type vide : tous les types). */
    public static function listURL(string $type = '', bool $full = true): string
    {
        return Report::getSearchURL($full) . ($type !== '' ? '?type=' . rawurlencode($type) : '');
    }

    /** Page de création d'un rapport du type donné ($type vide : choix du type). */
    public static function createURL(string $type = '', bool $full = true): string
    {
        return Report::getFormURL($full) . ($type !== '' ? '?type=' . rawurlencode($type) : '');
    }

    /**
     * @return array<string, mixed>|false
     */
    public static function getMenuContent()
    {
        $entries = [];

        if (Session::haveRight(Report::$rightname, READ)) {
            foreach (Report::getTypes() as $type => $label) {
                $entry = [
                    'title' => $label,
                    'page'  => self::listURL($type, false),
                    'icon'  => self::typeIcon($type),
                    'links' => ['search' => self::listURL($type, false)],
                ];
                // « Ajouter » ouvre le formulaire de ce type seulement.
                if (Report::canCreate()) {
                    $entry['links']['add'] = self::createURL($type, false);
                }
                $entries[$type] = $entry;
            }
        }

        if (Comex::canUse()) {
            $entries[self::COMEX] = [
                'title' => Comex::getTypeName(),
                'page'  => Comex::getPageURL(false),
                'icon'  => Comex::getIcon(),
                'links' => ['search' => Comex::getPageURL(false)],
            ];
        }

        if ($entries === []) {
            return false;
        }
        return $entries + [
            'title'            => self::getTypeName(2),
            'is_multi_entries' => true,
        ];
    }

    /** Types proposés au client dans sa rubrique « Rapports ». */
    public const CLIENT_TYPES = [Report::TYPE_CURATIF, Report::TYPE_PREVENTIF, Report::TYPE_TRIMESTRIEL];

    /**
     * Interface simplifiée (clients) : rubrique « Rapports » avec Curatif, Préventif et
     * Trimestriel (hook « redefine_menus »). Les listes n'affichent que les rapports
     * envoyés (plugin_rapport_addDefaultWhere). L'interface standard n'est pas touchée.
     *
     * @param array<string, mixed> $menu
     *
     * @return array<string, mixed>
     */
    public static function redefineHelpdeskMenu(array $menu): array
    {
        if (Session::getCurrentInterface() !== 'helpdesk' || !Session::haveRight(Report::$rightname, READ)) {
            return $menu;
        }
        $types   = Report::getTypes();
        $content = [];
        foreach (self::CLIENT_TYPES as $type) {
            $content[$type] = [
                'title' => $types[$type],
                'page'  => self::listURL($type, false),
                'icon'  => self::typeIcon($type),
            ];
        }
        $menu[self::SECTOR] = [
            'title'   => self::getTypeName(2),
            'icon'    => self::getIcon(),
            'content' => $content,
        ];
        return $menu;
    }

    /**
     * Le menu est mis en cache dans la session et GLPI ne le recalcule pas quand
     * l'utilisateur change d'entité active. Si la visibilité du COMEX ne correspond
     * plus (passage de la racine à une sous-entité, ou l'inverse), le cache est vidé.
     */
    public static function refreshSessionCache(): void
    {
        if (!isset($_SESSION['glpimenu']) || !is_array($_SESSION['glpimenu'])) {
            return;
        }
        $shown = isset($_SESSION['glpimenu'][self::SECTOR]['content'][self::COMEX]);
        if ($shown !== Comex::canUse()) {
            unset($_SESSION['glpimenu']);
        }
    }
}
