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

use Html;
use Toolbox;

/**
 * Types de widgets ajoutés au moteur natif : indicateur avec tendance, jauge,
 * carte de chaleur, classement. Chaque fonction reçoit les données du fournisseur
 * fusionnées avec les options de la carte (couleur, limite, filtres…).
 */
final class Widget
{
    public const STATUS_COLORS = [
        'good' => '#2fb344',
        'warn' => '#f59f00',
        'bad'  => '#d63939',
    ];

    /** Dégradé séquentiel de la carte de chaleur (lisible en thème clair et sombre). */
    private const HEAT_COLORS = ['#eef4fd', '#cfe0fb', '#8fb7f2', '#4a87e0', '#1d5bbf'];

    /**
     * Indicateur : valeur, écart avec la période précédente, courbe de tendance, objectif.
     *
     * @param array<string, mixed> $params
     */
    public static function kpi(array $params = []): string
    {
        $p = array_merge([
            'label'          => '',
            'icon'           => '',
            'alt'            => '',
            'kind'           => Metrics::KIND_COUNT,
            'better'         => null,
            'value'          => null,
            'previous'       => null,
            'spark'          => [],
            'target'         => null,
            'period_label'   => '',
            'previous_label' => '',
            'url'            => '',
            'color'          => '',
            'filters'        => [],
        ], $params);

        $id     = self::domId('advdash-kpi', $p);
        $value  = self::number($p['value']);
        $prev   = self::number($p['previous']);
        $status = self::status($p['kind'], $p['better'], $value, self::number($p['target']));
        $trend  = self::trend($value, $prev, $p['better']);

        $tooltip = trim(implode("\n", array_filter([
            (string) $p['alt'],
            $p['period_label'] !== '' ? sprintf(__('Période : %s', 'advanceddashboard'), $p['period_label']) : '',
            $p['previous_label'] !== '' ? sprintf(__('Comparée à : %s', 'advanceddashboard'), $p['previous_label']) : '',
        ])));

        $foot = [];
        if ($prev !== null) {
            $foot[] = sprintf(__('avant : %s', 'advanceddashboard'), self::format($p['kind'], $prev));
        }
        if (($target = self::number($p['target'])) !== null) {
            $foot[] = sprintf(
                $p['better'] === 'down' ? __('objectif ≤ %s', 'advanceddashboard') : __('objectif ≥ %s', 'advanceddashboard'),
                self::format($p['kind'], $target)
            );
        }

        $delta_html = '';
        if ($value !== null && $prev !== null) {
            $arrow = $value > $prev ? '▲' : ($value < $prev ? '▼' : '■');
            $delta_html = '<span class="advdash-kpi-delta advdash-trend-' . $trend . '">'
                . $arrow . ' ' . htmlescape(self::delta($p['kind'], $value, $prev)) . '</span>';
        }

        $classes = 'card advdash-kpi' . self::filterClasses($p['filters']) . ($status !== null ? " advdash-status-$status" : '');
        $url     = self::safeUrl($p['url']);
        $tag     = $url !== '' ? 'a href="' . htmlescape($url) . '"' : 'div';
        $end_tag = $url !== '' ? 'a' : 'div';

        $html = self::colorStyle($id, (string) $p['color'], '#ffffff') . self::kpiStyle();
        $html .= '<' . $tag . ' id="' . $id . '" class="' . htmlescape($classes) . '" data-testid="dashboard-widget"'
            . ' title="' . htmlescape($tooltip) . '">';
        $html .= '<div class="advdash-kpi-label"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label']) . '</div>';
        $html .= '<div class="advdash-kpi-main"><span class="advdash-kpi-value">'
            . ($value === null ? '—' : htmlescape(self::format($p['kind'], $value))) . '</span>' . $delta_html . '</div>';
        $html .= self::sparkline(is_array($p['spark']) ? $p['spark'] : []);
        $html .= '<div class="advdash-kpi-foot">'
            . htmlescape($value === null ? __('Aucune donnée sur la période', 'advanceddashboard') : implode(' · ', $foot)) . '</div>';
        $html .= '</' . $end_tag . '>';

        return $html;
    }

    /**
     * Jauge de 0 à 100 % avec zones vert / orange / rouge tirées de l'objectif.
     *
     * @param array<string, mixed> $params
     */
    public static function gauge(array $params = []): string
    {
        $p = array_merge([
            'label'          => '',
            'icon'           => '',
            'alt'            => '',
            'kind'           => Metrics::KIND_PERCENT,
            'better'         => 'up',
            'value'          => null,
            'previous'       => null,
            'target'         => null,
            'period_label'   => '',
            'url'            => '',
            'color'          => '',
            'filters'        => [],
        ], $params);

        $id     = self::domId('advdash-gauge', $p);
        $value  = self::number($p['value']);
        $prev   = self::number($p['previous']);
        $target = self::number($p['target']);
        [$fg]   = self::colors((string) $p['color'], '#ffffff');

        $sub = '';
        if ($value !== null && $prev !== null) {
            $trend = self::trend($value, $prev, $p['better']);
            $sub   = '<span class="advdash-kpi-delta advdash-trend-' . $trend . '">'
                . htmlescape(self::delta($p['kind'], $value, $prev)) . '</span> '
                . htmlescape(sprintf(__('avant : %s', 'advanceddashboard'), self::format($p['kind'], $prev)));
        } elseif ($value === null) {
            $sub = htmlescape(__('Aucune donnée sur la période', 'advanceddashboard'));
        }

        $html = self::colorStyle($id, (string) $p['color'], '#ffffff') . self::kpiStyle();
        $html .= '<div id="' . $id . '" class="card g-chart advdash-gauge' . htmlescape(self::filterClasses($p['filters'])) . '"'
            . ' data-testid="dashboard-widget" title="' . htmlescape(trim($p['alt'] . "\n" . $p['period_label'])) . '">';
        $html .= '<span class="main-label"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label']) . '</span>';
        $html .= '<div class="chart"></div>';
        $html .= '<div class="advdash-gauge-sub">' . $sub . '</div>';
        $html .= '</div>';

        if ($value === null) {
            return $html;
        }

        // Zones de couleur (fractions de l'axe 0–100).
        if ($target === null) {
            $bands = [[1, self::STATUS_COLORS['good']]];
        } elseif ($p['better'] === 'down') {
            $bands = [
                [min(1, $target / 100), self::STATUS_COLORS['good']],
                [min(1, 1.5 * $target / 100), self::STATUS_COLORS['warn']],
                [1, self::STATUS_COLORS['bad']],
            ];
        } else {
            $bands = [
                [max(0, ($target - 10) / 100), self::STATUS_COLORS['bad']],
                [min(1, $target / 100), self::STATUS_COLORS['warn']],
                [1, self::STATUS_COLORS['good']],
            ];
        }

        $options = [
            'series' => [[
                'type'       => 'gauge',
                'min'        => 0,
                'max'        => 100,
                'startAngle' => 200,
                'endAngle'   => -20,
                'radius'     => '92%',
                'center'     => ['50%', '58%'],
                'axisLine'   => ['lineStyle' => ['width' => 12, 'color' => $bands]],
                'pointer'    => ['length' => '58%', 'width' => 5, 'itemStyle' => ['color' => $fg]],
                'anchor'     => ['show' => true, 'size' => 10, 'itemStyle' => ['color' => $fg]],
                'axisTick'   => ['show' => false],
                'splitLine'  => ['show' => false],
                'axisLabel'  => ['show' => false],
                'title'      => ['show' => false],
                'detail'     => [
                    'valueAnimation' => true,
                    'offsetCenter'   => [0, '48%'],
                    'fontSize'       => 18,
                    'fontWeight'     => 'bold',
                    'color'          => $fg,
                    'formatter'      => '{value} %',
                ],
                'data'       => [['value' => round($value, 1)]],
            ]],
        ];

        return $html . self::echartsScript($id, $options, (string) $p['url']);
    }

    /**
     * Carte de chaleur jour de la semaine × heure.
     *
     * @param array<string, mixed> $params
     */
    public static function heatmap(array $params = []): string
    {
        $p = array_merge([
            'label'        => '',
            'icon'         => '',
            'period_label' => '',
            'data'         => [],
            'color'        => '',
            'filters'      => [],
        ], $params);

        $id     = self::domId('advdash-heatmap', $p);
        $data   = is_array($p['data']) ? $p['data'] : [];
        $values = is_array($data['values'] ?? null) ? $data['values'] : [];
        $days   = is_array($data['days'] ?? null) ? array_values($data['days']) : [];
        [$fg]   = self::colors((string) $p['color'], '#ffffff');

        $max = 0;
        foreach ($values as $cell) {
            $max = max($max, (int) ($cell[2] ?? 0));
        }

        $html = self::colorStyle($id, (string) $p['color'], '#ffffff') . self::kpiStyle();
        $html .= '<div id="' . $id . '" class="card g-chart advdash-heatmap' . htmlescape(self::filterClasses($p['filters'])) . '" data-testid="dashboard-widget">';
        $html .= '<span class="main-label">' . htmlescape((string) $p['label'])
            . ($p['period_label'] !== '' ? ' <small class="advdash-muted">' . htmlescape((string) $p['period_label']) . '</small>' : '')
            . '</span>';
        $html .= '<div class="chart">' . ($max === 0 ? '<span class="empty-card no-data"><div>' . __s('No data found') . '</div></span>' : '') . '</div>';
        $html .= '<i class="main-icon ' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i>';
        $html .= '</div>';

        if ($max === 0) {
            return $html;
        }

        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = sprintf('%02dh', $h);
        }

        $options = [
            'tooltip'   => ['position' => 'top', 'appendToBody' => true],
            'grid'      => ['top' => 8, 'bottom' => 24, 'left' => 8, 'right' => 8, 'containLabel' => true],
            'xAxis'     => [
                'type'      => 'category',
                'data'      => $hours,
                'splitArea' => ['show' => true],
                'axisLabel' => ['color' => $fg, 'interval' => 2],
            ],
            'yAxis'     => [
                'type'      => 'category',
                'data'      => $days,
                'inverse'   => true,
                'splitArea' => ['show' => true],
                'axisLabel' => ['color' => $fg],
            ],
            'visualMap' => [
                'min'     => 0,
                'max'     => $max,
                'show'    => false,
                'inRange' => ['color' => self::HEAT_COLORS],
            ],
            'series'    => [[
                'type'     => 'heatmap',
                'data'     => $values,
                'emphasis' => ['itemStyle' => ['shadowBlur' => 6, 'shadowColor' => 'rgba(0, 0, 0, 0.4)']],
            ]],
        ];

        // Infobulle : « lundi 09h : 12 tickets ».
        $tooltip = 'function (p) { var d = ' . self::json($days) . '; var h = ' . self::json($hours) . ';'
            . ' return d[p.value[1]] + " " + h[p.value[0]] + " : " + p.value[2] + " " + ' . self::json(__('ticket(s)', 'advanceddashboard')) . '; }';

        return $html . self::echartsScript($id, $options, '', $tooltip);
    }

    /**
     * Classement : tableau trié, une ligne par technicien ou par client.
     * Les colonnes « durée » et « pourcentage » sont colorées selon l'objectif.
     *
     * @param array<string, mixed> $params
     */
    public static function table(array $params = []): string
    {
        $p = array_merge([
            'label'        => '',
            'icon'         => '',
            'period_label' => '',
            'data'         => [],
            'limit'        => 0,
            'color'        => '',
            'filters'      => [],
        ], $params);

        $id      = self::domId('advdash-table', $p);
        $columns = is_array($p['data']['columns'] ?? null) ? $p['data']['columns'] : [];
        $rows    = is_array($p['data']['rows'] ?? null) ? $p['data']['rows'] : [];
        if ((int) $p['limit'] > 0) {
            $rows = array_slice($rows, 0, (int) $p['limit']);
        }

        $html = self::colorStyle($id, (string) $p['color'], '#ffffff') . self::kpiStyle();
        $html .= '<div id="' . $id . '" class="card advdash-table' . htmlescape(self::filterClasses($p['filters'])) . '" data-testid="dashboard-widget">';
        $html .= '<div class="advdash-table-head"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label'])
            . ($p['period_label'] !== '' ? ' <small class="advdash-muted">' . htmlescape((string) $p['period_label']) . '</small>' : '')
            . '</div>';

        if ($rows === []) {
            $html .= '<span class="empty-card no-data"><div>' . __s('No data found') . '</div></span></div>';
            return $html . self::fitScript($id);
        }

        $html .= '<div class="advdash-table-scroll"><table><thead><tr>';
        foreach ($columns as $column) {
            $numeric = ($column['type'] ?? 'text') !== 'text';
            $html   .= '<th' . ($numeric ? ' class="advdash-num"' : '') . '>' . htmlescape((string) ($column['label'] ?? '')) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $cells = is_array($row['cells'] ?? null) ? array_values($row['cells']) : [];
            $url   = self::safeUrl($row['url'] ?? '');
            $html .= '<tr>';
            foreach ($columns as $index => $column) {
                $type  = (string) ($column['type'] ?? 'text');
                $value = $cells[$index] ?? null;

                if ($type === 'text') {
                    $text  = htmlescape((string) $value);
                    $html .= '<td>' . ($index === 0 && $url !== '' ? '<a href="' . htmlescape($url) . '">' . $text . '</a>' : $text) . '</td>';
                    continue;
                }

                $number = self::number($value);
                $status = self::status($type, $column['better'] ?? null, $number, self::number($column['target'] ?? null));
                $text   = $number === null ? '—' : htmlescape(self::format($type, $number));
                $html  .= '<td class="advdash-num">'
                    . ($status !== null ? '<span class="advdash-pill advdash-pill-' . $status . '">' . $text . '</span>' : $text)
                    . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div></div>';

        return $html . self::fitScript($id);
    }

    // ------------------------------------------------------------------
    // Mise en forme
    // ------------------------------------------------------------------

    public static function format(string $kind, float $value): string
    {
        return match ($kind) {
            Metrics::KIND_PERCENT  => Html::formatNumber($value, false, 1) . ' %',
            Metrics::KIND_DURATION => self::duration($value),
            default                => Html::formatNumber($value, false, 0),
        };
    }

    /** Durée lisible : minutes sous l'heure, heures sous 48 h, jours au-delà. */
    public static function duration(float $seconds): string
    {
        $seconds = abs($seconds);
        if ($seconds < HOUR_TIMESTAMP) {
            return sprintf(__('%s min', 'advanceddashboard'), Html::formatNumber(round($seconds / MINUTE_TIMESTAMP), false, 0));
        }
        if ($seconds < 2 * DAY_TIMESTAMP) {
            return sprintf(__('%s h', 'advanceddashboard'), Html::formatNumber($seconds / HOUR_TIMESTAMP, false, 1));
        }
        return sprintf(__('%s j', 'advanceddashboard'), Html::formatNumber($seconds / DAY_TIMESTAMP, false, 1));
    }

    /** Écart signé : « +2,1 pts », « −35 min », « +12 (+8 %) ». */
    public static function delta(string $kind, float $value, float $previous): string
    {
        $diff = $value - $previous;
        $sign = $diff > 0 ? '+' : ($diff < 0 ? '−' : '±');

        if ($kind === Metrics::KIND_PERCENT) {
            return $sign . sprintf(__('%s pts', 'advanceddashboard'), Html::formatNumber(abs($diff), false, 1));
        }
        if ($kind === Metrics::KIND_DURATION) {
            return $sign . self::duration($diff);
        }
        $text = $sign . Html::formatNumber(abs($diff), false, 0);
        if ($previous > 0) {
            $text .= ' (' . $sign . Html::formatNumber(abs(100 * $diff / $previous), false, 0) . ' %)';
        }
        return $text;
    }

    /**
     * État par rapport à l'objectif : good, warn, bad, ou null sans objectif.
     * Minimum : orange jusqu'à 10 points sous l'objectif. Maximum : orange jusqu'à 1,5 fois l'objectif.
     */
    public static function status(string $kind, ?string $better, ?float $value, ?float $target): ?string
    {
        if ($value === null || $target === null || $better === null) {
            return null;
        }
        if ($better === 'down') {
            return $value <= $target ? 'good' : ($value <= 1.5 * $target ? 'warn' : 'bad');
        }
        $margin = $kind === Metrics::KIND_PERCENT ? 10 : 0.1 * $target;
        return $value >= $target ? 'good' : ($value >= $target - $margin ? 'warn' : 'bad');
    }

    /** Sens de l'évolution : better, worse, flat (stable) ou neutral (indicateur sans sens). */
    public static function trend(?float $value, ?float $previous, ?string $better): string
    {
        if ($value === null || $previous === null) {
            return 'neutral';
        }
        if (abs($value - $previous) < 0.05) {
            return 'flat';
        }
        if ($better === null) {
            return 'neutral';
        }
        return ($value > $previous) === ($better === 'up') ? 'better' : 'worse';
    }

    /**
     * Courbe des 12 tranches : période précédente en pointillés, période analysée en trait plein.
     *
     * @param list<?float> $points
     */
    private static function sparkline(array $points): string
    {
        $values = array_values(array_filter($points, static fn($v) => $v !== null));
        if (count($values) < 2) {
            return '<div class="advdash-spark"></div>';
        }

        $min   = min($values);
        $max   = max($values);
        $range = $max - $min;
        $count = count($points);
        $width = 120;
        $height = 30;

        $coords = [];
        foreach (array_values($points) as $i => $v) {
            if ($v === null) {
                $coords[$i] = null;
                continue;
            }
            $x = $count > 1 ? $i * $width / ($count - 1) : 0;
            $y = $range > 0 ? $height - 2 - (($v - $min) / $range) * ($height - 4) : $height / 2;
            $coords[$i] = sprintf('%.1f,%.1f', $x, $y);
        }

        $half     = intdiv($count, 2);
        $previous = self::polyline(array_slice($coords, 0, $half + 1, true));
        $current  = self::polyline(array_slice($coords, $half, null, true));

        return '<svg class="advdash-spark" viewBox="0 0 ' . $width . ' ' . $height . '" preserveAspectRatio="none" aria-hidden="true">'
            . implode('', array_map(static fn($pts) => '<polyline class="advdash-spark-prev" points="' . $pts . '"/>', $previous))
            . implode('', array_map(static fn($pts) => '<polyline class="advdash-spark-cur" points="' . $pts . '"/>', $current))
            . '</svg>';
    }

    /**
     * Segments continus d'une suite de points (un point manquant coupe la ligne).
     *
     * @param array<int, ?string> $coords
     *
     * @return list<string>
     */
    private static function polyline(array $coords): array
    {
        $segments = [];
        $current  = [];
        foreach ($coords as $coord) {
            if ($coord === null) {
                if (count($current) > 1) {
                    $segments[] = implode(' ', $current);
                }
                $current = [];
                continue;
            }
            $current[] = $coord;
        }
        if (count($current) > 1) {
            $segments[] = implode(' ', $current);
        }
        return $segments;
    }

    // ------------------------------------------------------------------
    // Outils HTML / JS
    // ------------------------------------------------------------------

    /** @internal partagé avec GeneralWidget */
    public static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @internal partagé avec GeneralWidget
     *
     * @param array<string, mixed> $p
     */
    public static function domId(string $prefix, array $p): string
    {
        $seed = (string) ($p['gridstack_id'] ?? $p['cache_key'] ?? $p['rand'] ?? mt_rand());
        return Toolbox::slugify($prefix . '-' . $seed . '-' . mt_rand(), '');
    }

    /**
     * Classes « filter-… » d'une carte. GLPI ajoute aux données d'une carte les arguments reçus dans
     * l'adresse : seuls des noms de filtre sont écrits dans la page.
     *
     * @internal partagé avec GeneralWidget et OverviewWidget
     */
    public static function filterClasses(mixed $filters): string
    {
        $classes = '';
        foreach (is_array($filters) ? $filters : [] as $filter) {
            if (is_string($filter) && preg_match('/^[\w-]+$/D', $filter) === 1) {
                $classes .= ' filter-' . $filter;
            }
        }
        return $classes;
    }

    /**
     * Lien d'une carte : une page de cette application, sinon rien. Même raison que ci-dessus : un
     * lien reçu dans l'adresse pourrait lancer un script ou mener à un autre site.
     *
     * @internal partagé avec GeneralWidget et OverviewWidget
     */
    public static function safeUrl(mixed $url): string
    {
        return is_string($url) && preg_match('#^/(?![/\\\\])[^\x00-\x1F\x7F]*$#D', $url) === 1 ? $url : '';
    }

    /**
     * Couleur du texte et du fond. Même principe que les widgets natifs, avec un
     * écart de luminosité plus fort : texte lisible même sur fond blanc.
     *
     * @return array{0: string, 1: string} [texte, fond]
     */
    private static function colors(string $color, string $default): array
    {
        if (
            preg_match('/^#([A-F0-9]{6}|[A-F0-9]{8})$/i', $color) !== 1
            && preg_match('/^rgba?\((\d+),\s*(\d+),\s*(\d+),?\s*([\d\.]+)?\)$/i', $color) !== 1
        ) {
            $color = $default;
        }
        return [Toolbox::getFgColor($color, 70), $color];
    }

    /** @internal partagé avec GeneralWidget */
    public static function colorStyle(string $id, string $color, string $default): string
    {
        [$fg, $bg] = self::colors($color, $default);
        $dark_bg   = Toolbox::getFgColor($bg, 80);
        $dark_fg   = Toolbox::getFgColor($dark_bg, 70);

        return "<style>
            #{$id} { background-color: {$bg}; color: {$fg}; }
            .theme-dark #{$id} { background-color: {$dark_bg}; color: {$dark_fg}; }
        </style>";
    }

    /** Styles communes aux widgets du plugin (identiques d'une carte à l'autre). */
    private static function kpiStyle(): string
    {
        $good = self::STATUS_COLORS['good'];
        $warn = self::STATUS_COLORS['warn'];
        $bad  = self::STATUS_COLORS['bad'];

        return <<<CSS
            <style>
                .dashboard .advdash-kpi { container-type: size; display: grid; grid-template-rows: auto auto 1fr auto; gap: 2px;
                    padding: 6px 10px 6px 14px; overflow: hidden; text-decoration: none; }
                .dashboard .advdash-kpi.advdash-status-good { box-shadow: inset 6px 0 0 {$good}; }
                .dashboard .advdash-kpi.advdash-status-warn { box-shadow: inset 6px 0 0 {$warn}; }
                .dashboard .advdash-kpi.advdash-status-bad { box-shadow: inset 6px 0 0 {$bad}; }
                .dashboard .advdash-kpi-label { font-size: clamp(12px, 11cqh, 16px); font-weight: 600; white-space: nowrap;
                    overflow: hidden; text-overflow: ellipsis; opacity: .9; }
                .dashboard .advdash-kpi-main { display: flex; align-items: baseline; flex-wrap: wrap; column-gap: .5em; }
                .dashboard .advdash-kpi-value { font-size: clamp(20px, min(30cqh, 16cqw), 48px); font-weight: 700; line-height: 1.05; }
                .dashboard .advdash-kpi-delta { font-size: clamp(10px, 9cqh, 14px); font-weight: 700; border-radius: 999px;
                    padding: 0 .5em; background: rgba(255, 255, 255, .9); white-space: nowrap; }
                .dashboard .advdash-trend-better { color: {$good}; }
                .dashboard .advdash-trend-worse { color: {$bad}; }
                .dashboard .advdash-trend-flat, .dashboard .advdash-trend-neutral { color: #616876; }
                .dashboard .advdash-spark { width: 100%; height: 100%; min-height: 0; overflow: visible; }
                .dashboard .advdash-spark polyline { fill: none; stroke: currentColor; stroke-width: 2; vector-effect: non-scaling-stroke;
                    stroke-linejoin: round; stroke-linecap: round; }
                .dashboard .advdash-spark .advdash-spark-prev { stroke-dasharray: 3 3; opacity: .45; }
                .dashboard .advdash-kpi-foot { font-size: clamp(10px, 8.5cqh, 13px); opacity: .8; white-space: nowrap; overflow: hidden;
                    text-overflow: ellipsis; }
                @container (max-height: 110px) { .dashboard .advdash-spark { display: none; } }
                .dashboard .advdash-gauge .main-label { font-size: 1.05em; height: auto; margin: 2px 4px; max-width: 100%;
                    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-gauge .chart { min-height: 0; }
                .dashboard .advdash-gauge-sub { text-align: center; font-size: .85em; padding-bottom: 4px; min-height: 1.4em; }
                .dashboard .advdash-muted { font-weight: normal; opacity: .7; font-size: .7em; }
                .dashboard .advdash-table { display: flex; flex-direction: column; overflow: hidden; }
                .dashboard .advdash-table-head { font-weight: 700; font-size: 1.1em; padding: 4px 6px 6px; }
                .dashboard .advdash-table-scroll { flex: 1; min-height: 0; overflow: auto; }
                .dashboard .advdash-table table { width: 100%; border-collapse: collapse; font-size: .9em; }
                .dashboard .advdash-table th { position: sticky; top: 0; background: inherit; font-weight: 600; text-align: start;
                    padding: 4px 6px; border-bottom: 2px solid rgba(127, 127, 127, .35); }
                .dashboard .advdash-table td { padding: 3px 6px; border-bottom: 1px solid rgba(127, 127, 127, .18); }
                .dashboard .advdash-table td a { color: inherit; text-decoration: underline dotted; }
                .dashboard .advdash-table .advdash-num { text-align: end; white-space: nowrap; }
                .dashboard.advdash-fit .advdash-table { padding: 12px 14px 10px; }
                .dashboard.advdash-fit .advdash-table-scroll { flex: none; overflow-x: auto; overflow-y: hidden; }
                .dashboard.advdash-fit .advdash-table th, .dashboard.advdash-fit .advdash-table td { padding: 6px 8px; }
                .dashboard .advdash-pill { display: inline-block; min-width: 3.5em; text-align: center; border-radius: 999px;
                    padding: 0 .5em; color: #fff; font-weight: 600; }
                .dashboard .advdash-pill-good { background: {$good}; }
                .dashboard .advdash-pill-warn { background: {$warn}; }
                .dashboard .advdash-pill-bad { background: {$bad}; }
            </style>
CSS;
    }

    /**
     * Script ECharts, sur le modèle des widgets natifs (Dashboard.js charge ECharts).
     *
     * @param array<string, mixed> $options
     */
    private static function echartsScript(string $id, array $options, string $url, string $tooltip_formatter = ''): string
    {
        $js_id   = self::json($id);
        $js_opts = self::json($options);
        $js_url  = self::json(self::safeUrl($url));
        $formatter = $tooltip_formatter !== '' ? "options.tooltip.formatter = {$tooltip_formatter};" : '';

        return <<<HTML
            <script type="module">
                (async () => {
                    await import('/js/modules/Dashboard/Dashboard.js');
                    const id = {$js_id};
                    const target = GLPI.Dashboard.getActiveDashboard()
                        ? GLPI.Dashboard.getActiveDashboard().element.find('#' + id + ' .chart')
                        : $('#' + id + ' .chart');
                    if (target.length === 0) {
                        return;
                    }
                    const options = {$js_opts};
                    {$formatter}
                    const chart = echarts.init(target[0]);
                    chart.setOption(options);
                    const url = {$js_url};
                    if (url.length > 0) {
                        chart.on('click', () => { window.location.href = url; });
                        target.css('cursor', 'pointer');
                    }
                })();
            </script>
HTML;
    }

    /**
     * Tableaux par profil (Vue générale, Ma journée, Mes demandes et mon parc) :
     * chaque carte prend la hauteur de son contenu, comme sur la maquette, au lieu
     * de la hauteur fixe de la grille de GLPI (des cases carrées, donc des cartes
     * hautes et vides quand il y a peu de données ou que la page est dézoomée).
     *
     * Pendant l'affichage, la grille passe à un pas de 8 px : une rangée (cartes de
     * même ligne dans la disposition) prend la hauteur de sa carte la plus haute,
     * puis les rangées s'empilent sans trou. Seul l'affichage change : en mode
     * « Modifier », et dès que le tableau est rechargé ou remplacé, la grille et la
     * disposition enregistrée reviennent telles quelles (GLPI n'enregistre que dans
     * ce mode).
     *
     * @internal partagé avec GeneralWidget
     */
    public static function fitScript(string $id): string
    {
        $js_id   = self::json($id);
        $js_keys = self::json(array_values(ProfileDashboards::getKeys()));

        return <<<HTML
            <script>
                (() => {
                    if (!window.advdashFit) {
                        const keys = {$js_keys};
                        const UNIT = 8; // px : pas de la grille pendant l'affichage ajusté
                        const cards = '.advdash-g, .advdash-table, .advdash-ov-card';
                        const timers = new WeakMap();
                        const states = new WeakMap(); // .dashboard => disposition d'origine
                        const grids = new WeakSet();
                        const px = (value) => parseFloat(value) || 0;
                        const boardOf = (dash) => Object.values(window.GLPI?.Dashboard?.dashboards || {}).find((d) => d.elem_dom === dash);
                        // Hauteur du contenu d'une carte (ses blocs ne s'étirent pas en mode ajusté).
                        // « data-fit-height » : bloc qui s'étire (courbe), compté à cette hauteur.
                        const natural = (card) => {
                            const cs = getComputedStyle(card);
                            const blocks = [...card.children].filter((el) => {
                                const s = getComputedStyle(el);
                                return s.display !== 'none' && s.position !== 'absolute' && s.position !== 'fixed';
                            });
                            return blocks.reduce((sum, el) => {
                                const s = getComputedStyle(el);
                                return sum + (px(el.dataset.fitHeight) || el.offsetHeight) + px(s.marginTop) + px(s.marginBottom);
                            }, px(cs.paddingTop) + px(cs.paddingBottom) + px(cs.borderTopWidth) + px(cs.borderBottomWidth)
                                + Math.max(0, blocks.length - 1) * px(cs.rowGap));
                        };
                        const byPlace = (a, b) => a.y - b.y || a.x - b.x;
                        // Place d'une carte dans la disposition enregistrée, lue avant tout ajustement. Fenêtre
                        // étroite : GLPI est passé à une colonne, la grille garde l'ancienne disposition à part.
                        const placeOf = (grid, node) => {
                            const wide = grid.getColumn() === 1
                                ? (grid.engine._layouts || []).findLast((list) => list)?.find((n) => n._id === node._id)
                                : null;
                            const { x, y, w } = wide || node;
                            return { x, y, w, h: node.h };
                        };
                        // Place les cartes ([carte, place]). Elles sont d'abord mises plus bas, une par une : aucune
                        // n'en recouvre une autre en chemin, ce que la grille gère mal (cartes poussées ailleurs).
                        const arrange = (grid, targets) => {
                            const moved = targets.some(([item, place]) => ['x', 'y', 'w', 'h'].some((key) => item.gridstackNode[key] !== place[key]));
                            if (!moved) {
                                return;
                            }
                            [...targets]
                                .sort(([a], [b]) => b.gridstackNode.y - a.gridstackNode.y)
                                .forEach(([item], i) => grid.update(item, { y: 5000 + 1000 * (targets.length - i) }));
                            targets.forEach(([item, place]) => grid.update(item, place));
                        };
                        // Remet la grille de GLPI et la disposition enregistrée.
                        const restore = (dash) => {
                            const state = states.get(dash);
                            states.delete(dash);
                            if (dash.classList.contains('advdash-fit')) {
                                dash.classList.remove('advdash-fit');
                            }
                            const grid = state?.grid;
                            if (!grid?.engine) {
                                return;
                            }
                            const single = grid.getColumn() === 1;
                            let y = 0;
                            const targets = grid.getGridItems()
                                .filter((item) => state.layout.has(item) && item.gridstackNode)
                                .sort((a, b) => byPlace(state.layout.get(a), state.layout.get(b)))
                                .map((item) => {
                                    const place = state.layout.get(item);
                                    y += place.h;
                                    return [item, single ? { x: 0, y: y - place.h, w: 1, h: place.h } : place];
                                });
                            grid.batchUpdate();
                            arrange(grid, targets);
                            grid.cellHeight(grid.getColumn() === 1 ? 60 : state.cell);
                            grid.opts.minRow = state.minRow;
                            grid.opts.maxRow = state.maxRow;
                            grid.engine.maxRow = state.engineMaxRow;
                            grid.batchUpdate(false);
                        };
                        const fit = (dash) => {
                            const board = boardOf(dash);
                            const grid = board?.grid;
                            if (!grid?.engine || !keys.includes(board.current_name) || dash.classList.contains('edit-mode')) {
                                restore(dash);
                                return;
                            }
                            if (grid.el.offsetWidth === 0) {
                                return; // tableau caché : réajusté quand il s'affiche
                            }
                            if (!grids.has(grid)) {
                                grids.add(grid);
                                // Tableau vidé (changement de tableau, rechargement) : grille d'origine.
                                grid.el.addEventListener('removed', () => {
                                    if (grid.engine && grid.engine.nodes.length === 0) {
                                        restore(dash);
                                    }
                                });
                            }
                            let state = states.get(dash);
                            if (state?.grid !== grid) {
                                state = {
                                    grid,
                                    layout: new Map(),
                                    cell: grid._isAutoCellHeight === false ? grid.opts.cellHeight + grid.opts.cellHeightUnit : 'auto',
                                    minRow: grid.opts.minRow,
                                    maxRow: grid.opts.maxRow,
                                    engineMaxRow: grid.engine.maxRow,
                                };
                                states.set(dash, state);
                            }
                            if (!dash.classList.contains('advdash-fit')) {
                                dash.classList.add('advdash-fit');
                            }
                            // Mesures, avant tout changement de la grille.
                            // Espace réel autour des cartes : la « Vue générale » a le sien (overview.css).
                            const gap = (item) => item.offsetHeight - (item.querySelector('.grid-stack-item-content')?.offsetHeight ?? item.offsetHeight);
                            const single = grid.getColumn() === 1;
                            const places = [];
                            const rows = new Map();
                            const tail = [];
                            grid.getGridItems().forEach((item) => {
                                const node = item.gridstackNode;
                                if (!node) {
                                    return;
                                }
                                if (!state.layout.has(item)) {
                                    state.layout.set(item, placeOf(grid, node));
                                }
                                if (!item.getAttribute('gs-id')) {
                                    tail.push(item); // élément caché qui fixe la hauteur de la grille de GLPI
                                    return;
                                }
                                places.push([item, state.layout.get(item)]);
                            });
                            // Une rangée par ligne de la disposition enregistrée ; une seule colonne : une par carte.
                            // La position actuelle ne compte pas : elle est faussée quand la fenêtre change de largeur.
                            places.sort((a, b) => byPlace(a[1], b[1])).forEach(([item, place], i) => {
                                const key = single ? i : place.y;
                                rows.set(key, [...(rows.get(key) || []), item]);
                            });
                            const plan = [...rows.values()].map((items) => {
                                const height = Math.max(UNIT, ...items.map((item) => {
                                    const card = item.querySelector(cards);
                                    // Carte native ou encore en chargement : même hauteur qu'avant.
                                    return card ? natural(card) + gap(item) : item.offsetHeight;
                                }));
                                return [items, Math.ceil(height / UNIT)];
                            });
                            grid.batchUpdate();
                            grid.cellHeight(UNIT);
                            grid.opts.minRow = 0;
                            grid.opts.maxRow = 0;
                            grid.engine.maxRow = 0;
                            let y = 0;
                            const targets = plan.flatMap(([items, h]) => {
                                y += h;
                                return items.map((item) => {
                                    const { x, w } = single ? { x: 0, w: 1 } : state.layout.get(item);
                                    return [item, { x, y: y - h, w, h }];
                                });
                            });
                            tail.forEach((item) => targets.push([item, { x: 0, y, w: item.gridstackNode.w, h: 1 }]));
                            arrange(grid, targets);
                            grid.batchUpdate(false);
                        };
                        const schedule = (dash) => {
                            if (dash) {
                                clearTimeout(timers.get(dash));
                                timers.set(dash, setTimeout(() => fit(dash), 60));
                            }
                        };
                        // Contenu ou largeur qui change (onglets d'une carte, polices, fenêtre) : réajuster.
                        const resized = 'ResizeObserver' in window
                            ? new ResizeObserver((entries) => entries.forEach((e) => schedule(e.target.closest('.dashboard'))))
                            : null;
                        // Entrée en mode « Modifier » : disposition enregistrée tout de suite ; sortie : réajuster.
                        const edited = new MutationObserver((records) => records.forEach((r) => {
                            const dash = r.target;
                            const editing = String(dash.classList.contains('edit-mode'));
                            if (dash.dataset.advdashEditing !== editing) {
                                dash.dataset.advdashEditing = editing;
                                if (editing === 'true') {
                                    clearTimeout(timers.get(dash));
                                    restore(dash);
                                } else {
                                    schedule(dash);
                                }
                            }
                        }));
                        window.advdashFit = (card) => {
                            const dash = card?.closest('.dashboard');
                            if (!dash) {
                                return;
                            }
                            if (!dash.dataset.advdashEditing) {
                                dash.dataset.advdashEditing = String(dash.classList.contains('edit-mode'));
                                edited.observe(dash, { attributes: true, attributeFilter: ['class'] });
                            }
                            [...card.children].forEach((el) => resized?.observe(el));
                            schedule(dash);
                        };
                    }
                    window.advdashFit(document.getElementById({$js_id}));
                })();
            </script>
HTML;
    }

    /** @internal partagé avec GeneralWidget */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
