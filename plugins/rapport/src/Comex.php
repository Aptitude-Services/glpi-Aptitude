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
use Html;
use Session;

/**
 * Synthèse COMEX : vue de direction consolidée sur toutes les entités.
 *
 * Accès (Comex::canUse()), les trois conditions sont obligatoires :
 *  1. le profil actif a le droit « plugin_rapport_comex » › Lire ;
 *  2. ce profil est attribué à l'utilisateur sur l'entité racine (id 0), en récursif ;
 *  3. l'entité racine fait partie des entités actives.
 * Sinon le COMEX est masqué : pas d'entrée de menu, page et exports en 404.
 *
 * Le COMEX n'est pas enregistré dans la table des rapports : il est calculé à la
 * demande à partir des trimestriels validés de la période. Aucune ligne ne peut
 * donc apparaître dans une liste, une recherche ou une notification.
 */
class Comex extends CommonGLPI
{
    public static string $rightname = 'plugin_rapport_comex';

    public const ROOT_ENTITY = 0;

    /** Statuts d'un trimestriel pris en compte (contenu figé). */
    public const SOURCE_STATUSES = [Report::STATUS_VALIDATED, Report::STATUS_SENT];

    public static function getTypeName($nb = 0)
    {
        return __('COMEX', 'rapport');
    }

    public static function getIcon()
    {
        return 'ti ti-presentation-analytics';
    }

    // ------------------------------------------------------------------
    // Accès
    // ------------------------------------------------------------------

    /**
     * Profil actif attribué sur l'entité racine en récursif, et racine comprise
     * dans les entités actives (l'utilisateur ne s'est pas restreint à une sous-entité).
     */
    public static function isRootEntityUser(): bool
    {
        if (!isset($_SESSION['glpiactiveprofile']['entities'])) {
            return false;
        }
        return (bool) Session::haveRecursiveAccessToEntity(self::ROOT_ENTITY)
            && Session::haveAccessToEntity(self::ROOT_ENTITY);
    }

    /** Seule règle d'accès au COMEX : menu, page et exports l'appellent. */
    public static function canUse(): bool
    {
        return Session::haveRight(self::$rightname, READ) && self::isRootEntityUser();
    }

    public static function canView(): bool
    {
        return self::canUse();
    }

    public static function getPageURL(bool $full = true): string
    {
        return self::getSearchURL($full);
    }

    /**
     * Le trimestriel peut-il être exporté en présentation COMEX ? Trimestriel validé ou
     * envoyé, dans les entités actives. À combiner avec canUse() (accès au COMEX).
     */
    public static function canExport(Report $report): bool
    {
        return !$report->isNewItem()
            && $report->fields['type'] === Report::TYPE_TRIMESTRIEL
            && in_array((int) $report->fields['status'], self::SOURCE_STATUSES, true)
            && Session::haveAccessToEntity((int) $report->fields['entities_id']);
    }

    /** Adresse de téléchargement de la présentation PowerPoint d'un trimestriel. */
    public static function pptxURL(int $reports_id): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/rapport/front/comex.pptx.php?id=' . $reports_id;
    }

    // ------------------------------------------------------------------
    // Données
    // ------------------------------------------------------------------

    /**
     * Trimestriels validés ou envoyés dont la période commence dans [$begin, $end].
     * La restriction d'entité de GLPI s'applique (toutes les entités à la racine).
     *
     * @return list<array<string, mixed>>
     */
    public static function sourceReports(string $begin, string $end): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = Report::getTable();
        $rows  = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'reference', 'name', 'status', 'contracts_id', 'entities_id_esn', 'entities_id_client', 'date_validation'],
                'FROM'   => $table,
                'WHERE'  => [
                    'type'   => Report::TYPE_TRIMESTRIEL,
                    'status' => self::SOURCE_STATUSES,
                    ['date_begin' => ['>=', $begin]],
                    ['date_begin' => ['<=', $end]],
                    getEntitiesRestrictCriteria($table, '', '', true),
                ],
                'ORDER'  => ['reference ASC'],
            ]) as $row
        ) {
            $rows[] = $row;
        }
        return $rows;
    }

    // ------------------------------------------------------------------
    // Affichage
    // ------------------------------------------------------------------

    /**
     * Page COMEX : choix du trimestre et trimestriels validés ou envoyés de la
     * période, chacun avec sa présentation PowerPoint (ComexDeck). Les indicateurs
     * consolidés s'appuieront sur ces mêmes sources.
     *
     * @param string $period « année-trimestre », ex. « 2026-3 » (trimestre précédent par défaut)
     */
    public static function showPage(string $period): void
    {
        $quarters = Builder::selectableQuarters();
        $selected = $quarters[1];
        foreach ($quarters as $quarter) {
            if ($period === $quarter['year'] . '-' . $quarter['quarter']) {
                $selected = $quarter;
            }
        }
        [$begin, $end] = Builder::quarterBounds($selected['year'], $selected['quarter']);
        $sources = self::sourceReports($begin, $end);

        echo '<div class="container-fluid p-3">';

        // Période (formulaire GET : aucune donnée modifiée).
        echo '<form method="get" action="' . htmlescape(self::getPageURL()) . '" class="card mb-3">'
            . '<div class="card-body d-flex flex-wrap align-items-end gap-3">'
            . '<div><label class="form-label" for="comex-period">' . htmlescape(__('Période', 'rapport')) . '</label>'
            . '<select class="form-select" id="comex-period" name="period">';
        foreach ($quarters as $quarter) {
            $value = $quarter['year'] . '-' . $quarter['quarter'];
            echo '<option value="' . htmlescape($value) . '"' . ($quarter === $selected ? ' selected' : '') . '>'
                . htmlescape($quarter['label']) . '</option>';
        }
        echo '</select></div>'
            . '<button type="submit" class="btn btn-primary"><i class="ti ti-refresh me-1"></i>' . htmlescape(__('Afficher', 'rapport')) . '</button>'
            . '<div class="ms-auto text-muted small"><i class="ti ti-lock me-1"></i>'
            . htmlescape(__('Périmètre : toutes les entités (accès réservé à l\'entité racine)', 'rapport')) . '</div>'
            . '</div></form>';

        // Chiffres de base. Un trimestriel sans client final compte pour son ESN.
        $clients   = array_unique(array_map(
            static fn($r) => (int) $r['entities_id_client'] > 0 ? 'c' . $r['entities_id_client'] : 'e' . $r['entities_id_esn'],
            $sources
        ));
        $contracts = array_unique(array_map(static fn($r) => (int) $r['contracts_id'], $sources));
        echo '<div class="row g-3 mb-3">';
        foreach (
            [
                [__('Trimestriels validés', 'rapport'), count($sources)],
                [__('Clients couverts', 'rapport'), count($clients)],
                [__('Contrats couverts', 'rapport'), count($contracts)],
            ] as [$label, $value]
        ) {
            echo '<div class="col-sm-4"><div class="card"><div class="card-body">'
                . '<div class="subheader">' . htmlescape($label) . '</div>'
                . '<div class="h1 mb-0">' . (int) $value . '</div>'
                . '</div></div></div>';
        }
        echo '</div>';

        // Sources.
        echo '<div class="card"><div class="card-header"><h3 class="card-title">'
            . htmlescape(sprintf(__('Trimestriels validés – %s', 'rapport'), $selected['label'])) . '</h3></div>';
        if ($sources === []) {
            echo '<div class="card-body text-muted">' . htmlescape(__('Aucun trimestriel validé sur cette période.', 'rapport')) . '</div>';
        } else {
            echo '<div class="table-responsive"><table class="table table-sm table-hover card-table mb-0"><thead><tr>';
            foreach ([__('Référence', 'rapport'), __('ESN', 'rapport'), __('Client final', 'rapport'), __('Contrat', 'rapport'), __('Validé le', 'rapport'), __('Statut', 'rapport'), __('Présentation', 'rapport')] as $header) {
                echo '<th>' . htmlescape($header) . '</th>';
            }
            echo '</tr></thead><tbody>';
            $report = new Report();
            foreach ($sources as $row) {
                $esn    = (int) $row['entities_id_esn'];
                $client = (int) $row['entities_id_client'];
                $label  = htmlescape((string) ($row['reference'] ?: $row['name']));
                // Lien seulement si l'utilisateur peut ouvrir le rapport : un profil sans
                // droit de rédaction ne voit que les rapports envoyés au client.
                $cell = $report->getFromDB((int) $row['id']) && $report->canViewItem()
                    ? '<a href="' . htmlescape(Report::getFormURLWithID((int) $row['id'])) . '">' . $label . '</a>'
                    : $label;
                echo '<tr>'
                    . '<td>' . $cell . '</td>'
                    . '<td>' . htmlescape($esn > 0 ? EntityConfig::entityName($esn) : __('Vente directe', 'rapport')) . '</td>'
                    . '<td>' . htmlescape($client > 0 ? EntityConfig::entityName($client) : __('Général (tous)', 'rapport')) . '</td>'
                    . '<td>' . htmlescape(Builder::contractName((int) $row['contracts_id'])) . '</td>'
                    . '<td>' . htmlescape((string) Html::convDateTime($row['date_validation'])) . '</td>'
                    . '<td>' . Report::statusBadge((int) $row['status']) . '</td>'
                    . '<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="' . htmlescape(self::pptxURL((int) $row['id'])) . '">'
                    . '<i class="ti ti-presentation me-1"></i>' . htmlescape(__('PowerPoint', 'rapport')) . '</a></td>'
                    . '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '<div class="card-footer text-muted small">'
            . htmlescape(__('Seuls les trimestriels validés ou envoyés sont pris en compte. PowerPoint : présentation au comité de direction du client, construite sur le modèle COMEX à partir du contenu figé du trimestriel.', 'rapport'))
            . '</div></div>';

        echo '</div>';
    }
}
