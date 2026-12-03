<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use Html;

/**
 * Rendu HTML d'un contenu de rapport (tableau issu de Report::buildSnapshot()).
 *
 * Le même rendu sert à l'écran (lecture seule) et au PDF : le HTML reste donc
 * volontairement simple (tableaux, styles en ligne) pour être compris par TCPDF.
 */
class Renderer
{
    private static bool $pdf = false;

    public static function html(array $c, bool $pdf): string
    {
        self::$pdf = $pdf;

        $html = '';
        if ($pdf) {
            $html .= '<h1 style="font-size:16pt;color:#1f3864;">' . self::e($c['name'] ?? '') . '</h1>';
        }

        $meta = [
            __('Type', 'rapport')   => $c['type_label'] ?? '',
            __('Client', 'rapport') => $c['entity'] ?? '',
            __('Contrat', 'rapport') => $c['contract'] ?? '',
            __('Rédacteur', 'rapport') => $c['author'] ?? '',
        ];
        if (!empty($c['validator'])) {
            $meta[__('Validé par', 'rapport')] = sprintf(
                __('%1$s le %2$s', 'rapport'),
                $c['validator'],
                Html::convDateTime($c['date_validation'] ?? '')
            );
        }
        $html .= self::keyValues($meta);

        switch ($c['type'] ?? '') {
            case Report::TYPE_CURATIF:
                $html .= self::curatif($c);
                break;
            case Report::TYPE_PREVENTIF:
                $html .= self::preventif($c['preventif'] ?? []);
                break;
            case Report::TYPE_TRIMESTRIEL:
                $t = $c['trimestriel'] ?? [];
                $html .= self::trimestrielStats($t['stats'] ?? [], $pdf);
                $html .= self::section(__('Plan d\'action – commentaires', 'rapport'), $t['action_plan'] ?? '');
                $html .= self::section(__('Synthèse du trimestre', 'rapport'), $t['conclusion'] ?? '');
                break;
        }

        return $html;
    }

    private static function curatif(array $c): string
    {
        $t   = $c['ticket'] ?? [];
        $cur = $c['curatif'] ?? [];

        $html = self::keyValues([
            __('Ticket', 'rapport')            => sprintf('#%d – %s', $t['id'] ?? 0, $t['title'] ?? ''),
            __('Priorité', 'rapport')          => $t['priority'] ?? '',
            __('Ouvert le', 'rapport')         => Html::convDateTime($t['date'] ?? ''),
            __('Résolu le', 'rapport')         => Html::convDateTime($t['solved'] ?? ''),
            __('Prise en charge (TTO)', 'rapport') => self::sla($cur['sla_tto_respected'] ?? null, $t['tto_due'] ?? ''),
            __('Résolution (TTR)', 'rapport')  => self::sla($cur['sla_ttr_respected'] ?? null, $t['ttr_due'] ?? ''),
            __('Interruption de service', 'rapport') => self::duration((int) ($cur['interruption_minutes'] ?? 0)),
            __('Catégorie de cause', 'rapport') => $cur['cause_category'] ?? '',
            __('Correction définitive', 'rapport') => $cur['fix_status'] ?? '',
        ]);

        $html .= self::section(__('Description de l\'incident', 'rapport'), $cur['description'] ?? '');
        $html .= self::section(__('Chronologie', 'rapport'), $cur['chronology'] ?? '');
        $html .= self::section(__('Impact', 'rapport'), $cur['impact'] ?? '');
        $html .= self::section(__('Cause', 'rapport'), $cur['cause'] ?? '');
        $html .= self::section(__('Solution apportée', 'rapport'), $cur['solution'] ?? '');
        $html .= self::section(__('Tests réalisés', 'rapport'), $cur['tests'] ?? '');
        $html .= self::section(__('Actions de suivi', 'rapport'), $cur['follow_up_actions'] ?? '');

        return $html;
    }

    private static function preventif(array $p): string
    {
        $html = self::keyValues([__('Date de la visite', 'rapport') => Html::convDateTime($p['visit_date'] ?? '')]);

        $html .= self::title(__('Équipements', 'rapport'));
        $html .= self::table(
            [__('Équipement', 'rapport'), __('N° de série', 'rapport'), __('État', 'rapport'), __('Commentaire', 'rapport')],
            array_map(static fn($e) => [$e['name'], $e['serial'], $e['result'], $e['comment']], $p['equipments'] ?? []),
            __('Aucun équipement.', 'rapport')
        );

        $html .= self::title(__('Contrôles', 'rapport'));
        $i = 0;
        $html .= self::table(
            ['#', __('Contrôle', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')],
            array_map(static function ($ctl) use (&$i) {
                return [(string) ++$i, $ctl['name'], $ctl['result'], $ctl['comment']];
            }, $p['controls'] ?? []),
            __('Aucun contrôle.', 'rapport')
        );

        $html .= self::title(__('Recommandations', 'rapport'));
        $html .= self::table(
            [__('Priorité', 'rapport'), __('Recommandation', 'rapport')],
            array_map(static fn($r) => [$r['priority'], $r['content']], $p['recommendations'] ?? []),
            __('Aucune recommandation.', 'rapport')
        );

        $html .= self::section(__('Conclusion de la visite', 'rapport'), $p['conclusion'] ?? '');
        return $html;
    }

    /** Indicateurs du trimestriel (utilisé aussi pour l'aperçu en brouillon). */
    public static function trimestrielStats(array $s, bool $pdf): string
    {
        self::$pdf = $pdf;

        $pct = static function (array $r): string {
            return ($r['total'] ?? 0) > 0
                ? sprintf('%s %% (%d / %d)', number_format(100 * $r['ok'] / $r['total'], 1, ',', ' '), $r['ok'], $r['total'])
                : __('Sans objet', 'rapport');
        };

        $html = self::keyValues([
            __('Période', 'rapport') => sprintf(
                __('du %1$s au %2$s', 'rapport'),
                Html::convDate($s['period']['begin'] ?? ''),
                Html::convDate($s['period']['end'] ?? '')
            ),
            __('Incidents (rapports validés)', 'rapport') => (string) ($s['incidents_count'] ?? 0),
            __('Prise en charge dans les délais', 'rapport') => $pct($s['tto'] ?? []),
            __('Résolution dans les délais', 'rapport') => $pct($s['ttr'] ?? []),
            __('Interruption cumulée', 'rapport') => self::duration((int) ($s['downtime'] ?? 0)),
            __('Disponibilité', 'rapport') => isset($s['availability']) && $s['availability'] !== null
                ? number_format((float) $s['availability'], 3, ',', ' ') . ' %'
                : __('Sans objet', 'rapport'),
            __('Visites préventives', 'rapport') => (string) count($s['visits'] ?? []),
        ]);

        $html .= self::title(__('Incidents par priorité', 'rapport'));
        $html .= self::counts($s['by_priority'] ?? []);

        $html .= self::title(__('Causes', 'rapport'));
        $html .= self::counts($s['causes'] ?? []);

        $html .= self::title(__('Corrections définitives', 'rapport'));
        $html .= self::counts($s['fixes'] ?? []);

        $html .= self::title(__('Détail des incidents', 'rapport'));
        $yes_no = static fn($v) => $v === null ? '—' : ((int) $v === 1 ? __('Tenu', 'rapport') : __('Dépassé', 'rapport'));
        $html .= self::table(
            [__('Ticket', 'rapport'), __('Date', 'rapport'), __('Priorité', 'rapport'), __('Cause', 'rapport'), __('Interruption', 'rapport'), 'TTO', 'TTR', __('Correction', 'rapport')],
            array_map(static fn($i) => [
                sprintf('#%d – %s', $i['ticket'], $i['title']),
                Html::convDate($i['date']),
                $i['priority'],
                $i['cause'],
                self::duration((int) $i['interruption']),
                $yes_no($i['tto']),
                $yes_no($i['ttr']),
                $i['fix'],
            ], $s['incidents'] ?? []),
            __('Aucun incident avec rapport validé sur la période.', 'rapport')
        );

        $html .= self::title(__('Résultats des contrôles préventifs', 'rapport'));
        $html .= self::counts($s['controls'] ?? []);

        $html .= self::title(__('Points à surveiller et non-conformités', 'rapport'));
        $html .= self::table(
            [__('Visite', 'rapport'), __('Contrôle', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')],
            array_map(static fn($i) => [Html::convDate($i['date']), $i['control'], $i['result'], $i['comment']], $s['issues'] ?? []),
            __('Aucun point relevé.', 'rapport')
        );

        $html .= self::title(__('État du parc (dernière visite)', 'rapport'));
        $html .= self::counts($s['park_summary'] ?? []);
        $html .= self::table(
            [__('Équipement', 'rapport'), __('N° de série', 'rapport'), __('État', 'rapport'), __('Commentaire', 'rapport')],
            array_map(static fn($e) => [$e['name'], $e['serial'], $e['result'], $e['comment']], $s['park'] ?? []),
            __('Aucun équipement contrôlé sur la période.', 'rapport')
        );

        $html .= self::title(__('Plan d\'action', 'rapport'));
        $html .= self::table(
            [__('Priorité', 'rapport'), __('Action', 'rapport'), __('Origine', 'rapport'), __('Date', 'rapport')],
            array_map(static fn($a) => [$a['priority'], $a['content'], $a['source'], Html::convDate($a['date'])], $s['actions'] ?? []),
            __('Aucune action ouverte.', 'rapport')
        );

        return $html;
    }

    // ------------------------------------------------------------------
    // Briques
    // ------------------------------------------------------------------

    private static function e(?string $value): string
    {
        return htmlescape((string) $value);
    }

    private static function title(string $title): string
    {
        return self::$pdf
            ? '<h3 style="font-size:11pt;color:#1f3864;">' . self::e($title) . '</h3>'
            : '<h4 class="mt-3">' . self::e($title) . '</h4>';
    }

    private static function section(string $title, ?string $text): string
    {
        $text = trim((string) $text);
        return self::title($title)
            . '<p>' . ($text === '' ? '<i>—</i>' : nl2br(self::e($text))) . '</p>';
    }

    /** @param array<string, string> $pairs */
    private static function keyValues(array $pairs): string
    {
        $html = self::$pdf
            ? '<table border="1" cellpadding="4" cellspacing="0" style="width:100%;">'
            : '<table class="table table-sm table-bordered mb-3">';
        foreach ($pairs as $label => $value) {
            $th = self::$pdf ? '<td width="35%" style="background-color:#e8edf5;"><b>' : '<th style="width:30%" class="bg-light">';
            $th_end = self::$pdf ? '</b></td>' : '</th>';
            $html .= '<tr>' . $th . self::e($label) . $th_end . '<td>' . self::e((string) $value) . '</td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * @param list<string>       $headers
     * @param list<list<string>> $rows
     */
    private static function table(array $headers, array $rows, string $empty): string
    {
        if ($rows === []) {
            return '<p><i>' . self::e($empty) . '</i></p>';
        }
        $html = self::$pdf
            ? '<table border="1" cellpadding="3" cellspacing="0" style="width:100%;"><tr style="background-color:#e8edf5;">'
            : '<div class="table-responsive"><table class="table table-sm table-striped table-bordered"><thead><tr>';
        foreach ($headers as $header) {
            $html .= (self::$pdf ? '<td><b>' : '<th>') . self::e($header) . (self::$pdf ? '</b></td>' : '</th>');
        }
        $html .= self::$pdf ? '</tr>' : '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . nl2br(self::e((string) $cell)) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . (self::$pdf ? '</table>' : '</tbody></table></div>');
    }

    /** @param array<string, int> $counts */
    private static function counts(array $counts): string
    {
        return self::table(
            [__('Valeur', 'rapport'), __('Nombre', 'rapport')],
            array_map(static fn($k, $v) => [(string) $k, (string) $v], array_keys($counts), array_values($counts)),
            __('Aucune donnée.', 'rapport')
        );
    }

    private static function sla(?int $respected, string $due): string
    {
        if ($respected === null) {
            return __('Pas de SLA', 'rapport');
        }
        $label = $respected === 1 ? __('Tenu', 'rapport') : __('Dépassé', 'rapport');
        return $due !== '' ? sprintf(__('%1$s (échéance %2$s)', 'rapport'), $label, Html::convDateTime($due)) : $label;
    }

    private static function duration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 min';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h > 0 ? sprintf('%d h %02d min', $h, $m) : sprintf('%d min', $m);
    }
}
