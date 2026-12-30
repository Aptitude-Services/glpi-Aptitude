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

/**
 * Widgets des tableaux par profil : panneau (liste d'actions, chiffres, parc),
 * anneau avec légende (répartition) et anneau de pourcentage (objectif).
 *
 * L'état (urgent, à surveiller, OK) est toujours donné par une icône et un texte,
 * jamais par la couleur seule. Les couleurs des répartitions suivent un ordre fixe
 * (palette vérifiée pour les daltoniens) ; l'ordinal (priorités) est une seule teinte.
 */
final class GeneralWidget
{
    /** Teintes des catégories, dans cet ordre (jamais recalculées). */
    public const CATEGORICAL = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac'];

    /** Priorités, de la plus urgente à la plus basse (une teinte, du foncé au clair). */
    public const PRIORITY = ['#0f4a96', '#2370cd', '#519ced', '#84b9f3'];

    /** Icône de chaque état de ligne (le texte, lu par les lecteurs d'écran, est dans toneText()). */
    private const TONES = [
        'bad'  => 'ti ti-alert-octagon',
        'warn' => 'ti ti-alert-triangle',
        'good' => 'ti ti-circle-check',
        'info' => 'ti ti-point',
        'done' => 'ti ti-circle-check',
        'now'  => 'ti ti-player-play',
        'next' => 'ti ti-clock',
    ];

    /**
     * Panneau : en-tête, chiffres, tuiles, onglets, lignes d'action, pied.
     *
     * @param array<string, mixed> $params
     */
    public static function panel(array $params = []): string
    {
        $p = array_merge([
            'label'    => '',
            'icon'     => '',
            'badge'    => null,
            'updated'  => '',
            'summary'  => '',
            'total'    => null,
            'stats'    => [],
            'tiles'    => [],
            'chips'    => [],
            'section'  => '',
            'rows'     => [],
            'empty'    => '',
            'ok_note'  => '',
            'footer'   => null,
            'color'    => '',
            'filters'  => [],
        ], $params);

        $id    = Widget::domId('advdash-panel', $p);
        $rows  = is_array($p['rows']) ? $p['rows'] : [];
        $chips = is_array($p['chips']) ? $p['chips'] : [];

        $html  = Widget::colorStyle($id, (string) $p['color'], '#ffffff') . self::style();
        $html .= '<div id="' . $id . '" class="card advdash-g advdash-panel' . Widget::filterClasses($p['filters']) . '" data-testid="dashboard-widget">';

        // En-tête : titre, nombre, heure de mise à jour.
        $html .= '<div class="advdash-g-head">';
        $html .= '<span class="advdash-g-title"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label']) . '</span>';
        if (is_numeric($p['badge'])) {
            $html .= '<span class="advdash-g-badge">' . htmlescape(Html::formatNumber((float) $p['badge'], false, 0)) . '</span>';
        }
        if ($p['updated'] !== '') {
            $html .= '<span class="advdash-g-updated">' . htmlescape(sprintf(__('à jour à %s', 'advanceddashboard'), $p['updated'])) . '</span>';
        }
        $html .= '</div>';

        $html .= '<div class="advdash-g-body">';
        if ($p['summary'] !== '') {
            $html .= '<div class="advdash-g-summary">' . htmlescape((string) $p['summary']) . '</div>';
        }

        // Parc : total puis une tuile par type.
        if (is_array($p['total'])) {
            $html .= '<div class="advdash-g-total"><span class="advdash-g-total-value">'
                . htmlescape(Html::formatNumber((float) ($p['total']['value'] ?? 0), false, 0)) . '</span> '
                . htmlescape((string) ($p['total']['label'] ?? '')) . '</div>';
        }
        if (is_array($p['tiles']) && $p['tiles'] !== []) {
            $html .= '<ul class="advdash-g-tiles">';
            foreach ($p['tiles'] as $tile) {
                $inner = '<i class="' . htmlescape((string) ($tile['icon'] ?? '')) . '" aria-hidden="true"></i>'
                    . '<span class="advdash-g-tile-value">' . htmlescape(Html::formatNumber((float) ($tile['value'] ?? 0), false, 0)) . '</span>'
                    . '<span class="advdash-g-tile-label">' . htmlescape((string) ($tile['label'] ?? '')) . '</span>';
                $html .= '<li>' . self::link((string) ($tile['url'] ?? ''), $inner, 'advdash-g-tile') . '</li>';
            }
            $html .= '</ul>';
        }

        // Chiffres clés.
        if (is_array($p['stats']) && $p['stats'] !== []) {
            // Sans liste en dessous, les chiffres occupent toute la hauteur de la carte.
            $fill  = $rows === [] && $chips === [] && $p['section'] === '' && !is_array($p['tiles'] ?: null);
            $html .= '<ul class="advdash-g-stats' . ($fill ? ' advdash-g-stats-fill' : '') . '">';
            foreach ($p['stats'] as $stat) {
                $tone  = (string) ($stat['tone'] ?? '');
                $inner = '<span class="advdash-g-stat-label">' . htmlescape((string) ($stat['label'] ?? '')) . '</span>'
                    . '<span class="advdash-g-stat-value">' . htmlescape((string) ($stat['value'] ?? '—')) . '</span>';
                $detail = (string) ($stat['detail'] ?? '');
                if ($detail !== '' || $tone !== '') {
                    $inner .= '<span class="advdash-g-stat-detail">' . self::toneIcon($tone) . htmlescape($detail) . '</span>';
                }
                $html .= '<li>' . self::link((string) ($stat['url'] ?? ''), $inner, 'advdash-g-stat' . ($tone !== '' ? " advdash-tone-$tone" : '')) . '</li>';
            }
            $html .= '</ul>';
        }

        // Onglets : filtrent les lignes (data-chip) sans recharger la carte.
        if ($chips !== []) {
            $html .= '<div class="advdash-g-chips" role="group" aria-label="' . htmlescape((string) $p['label']) . '">';
            foreach (array_values($chips) as $i => $chip) {
                $tone = isset(self::TONES[$chip['tone'] ?? '']) ? (string) $chip['tone'] : '';
                $html .= '<button type="button" class="advdash-g-chip' . ($tone !== '' ? " advdash-tone-$tone" : '') . '"'
                    . ' data-chip="' . htmlescape((string) ($chip['key'] ?? $i)) . '"'
                    . ' data-footer-label="' . htmlescape((string) ($chip['footer'] ?? '')) . '"'
                    . ' data-footer-url="' . htmlescape(Widget::safeUrl($chip['url'] ?? '')) . '"'
                    . ' aria-pressed="' . ($i === 0 ? 'true' : 'false') . '">'
                    . htmlescape((string) ($chip['label'] ?? ''))
                    . ' <span class="advdash-g-chip-count">' . htmlescape(Html::formatNumber((float) ($chip['count'] ?? 0), false, 0)) . '</span>'
                    . '</button>';
            }
            $html .= '</div>';
        }

        if ($p['section'] !== '') {
            $html .= '<div class="advdash-g-section">' . htmlescape((string) $p['section']) . '</div>';
        }

        $first_chip = $chips !== [] ? (string) (array_values($chips)[0]['key'] ?? 0) : null;
        if ($rows !== []) {
            $html .= '<ul class="advdash-g-rows">';
            foreach ($rows as $row) {
                $html .= self::row($row, $first_chip);
            }
            $html .= '</ul>';
        }
        // État vide (global, ou par onglet).
        if ($chips !== []) {
            $html .= '<p class="advdash-g-empty" data-chip-empty' . (self::chipHasRows($rows, $first_chip) ? ' hidden' : '') . '>'
                . htmlescape($p['empty'] !== '' ? (string) $p['empty'] : __('Rien ici.', 'advanceddashboard')) . '</p>';
        } elseif ($rows === [] && $p['empty'] !== '') {
            $html .= '<p class="advdash-g-empty"><i class="ti ti-mood-smile" aria-hidden="true"></i> ' . htmlescape((string) $p['empty']) . '</p>';
        }
        if ($p['ok_note'] !== '') {
            $html .= '<p class="advdash-g-ok">' . self::toneIcon('good') . htmlescape((string) $p['ok_note']) . '</p>';
        }
        $html .= '</div>';

        // Pied : lien vers la liste complète (mis à jour par les onglets).
        $footer = is_array($p['footer']) ? $p['footer'] : null;
        if ($chips !== []) {
            $first  = array_values($chips)[0];
            $footer = ['label' => (string) ($first['footer'] ?? ''), 'url' => (string) ($first['url'] ?? '')];
        }
        if ($footer !== null) {
            $url    = Widget::safeUrl($footer['url'] ?? '');
            $hidden = $url === '' ? ' hidden' : '';
            $html .= '<a class="advdash-g-footer" data-footer href="' . htmlescape($url) . '"' . $hidden . '>'
                . htmlescape((string) ($footer['label'] ?? '')) . ' <i class="ti ti-arrow-right" aria-hidden="true"></i></a>';
        }

        $html .= '</div>';

        if ($chips !== []) {
            $html .= self::chipsScript($id);
        }

        return $html . Widget::fitScript($id);
    }

    /**
     * Répartition en anneau, légende avec nombres et parts, total au centre.
     * Données au format des widgets natifs : [{label, number, url, color}].
     *
     * @param array<string, mixed> $params
     */
    public static function donut(array $params = []): string
    {
        $p = array_merge([
            'label'        => '',
            'icon'         => '',
            'data'         => [],
            'unit'         => '',
            'period_label' => '',
            'empty'        => '',
            'color'        => '',
            'filters'      => [],
        ], $params);

        $id   = Widget::domId('advdash-donut', $p);
        $data = [];
        if (is_array($p['data']) && !isset($p['data']['nodata'])) {
            foreach (array_values($p['data']) as $i => $item) {
                $number = (float) ($item['number'] ?? 0);
                if ($number <= 0) {
                    continue;
                }
                $data[] = [
                    'label'  => (string) ($item['label'] ?? ''),
                    'number' => $number,
                    'url'    => (string) ($item['url'] ?? ''),
                    'color'  => (string) ($item['color'] ?? self::CATEGORICAL[$i % count(self::CATEGORICAL)]),
                ];
            }
        }
        $total = array_sum(array_column($data, 'number'));

        $html  = Widget::colorStyle($id, (string) $p['color'], '#ffffff') . self::style();
        $html .= '<div id="' . $id . '" class="card advdash-g advdash-donut' . Widget::filterClasses($p['filters']) . '" data-testid="dashboard-widget">';
        $html .= '<div class="advdash-g-head"><span class="advdash-g-title"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label']) . '</span>';
        if ($p['period_label'] !== '') {
            $html .= '<span class="advdash-g-updated" title="' . htmlescape((string) $p['period_label']) . '"><i class="ti ti-calendar" aria-hidden="true"></i></span>';
        }
        $html .= '</div>';

        if ($total <= 0) {
            $html .= '<p class="advdash-g-empty advdash-g-body"><i class="ti ti-mood-smile" aria-hidden="true"></i> '
                . htmlescape($p['empty'] !== '' ? (string) $p['empty'] : __('Aucune donnée.', 'advanceddashboard')) . '</p></div>';
            return $html . Widget::fitScript($id);
        }

        // Anneau : circonférence 100 ; 0,8 d'espace entre deux segments.
        $gap    = count($data) > 1 ? 0.8 : 0;
        $offset = 25.0; // départ en haut
        $svg    = '<svg class="advdash-donut-svg" viewBox="0 0 42 42" role="img" aria-hidden="true">'
            . '<circle class="advdash-donut-track" cx="21" cy="21" r="15.9155" />';
        $legend = '';
        foreach ($data as $i => $item) {
            $share  = 100 * $item['number'] / $total;
            $length = max($share - $gap, 0.4);
            $pct    = Html::formatNumber($share, false, $share < 10 ? 1 : 0) . ' %';
            $count  = Html::formatNumber($item['number'], false, 0);

            $svg .= '<circle class="advdash-donut-seg" data-seg="' . $i . '" cx="21" cy="21" r="15.9155"'
                . ' stroke="' . htmlescape($item['color']) . '"'
                . ' stroke-dasharray="' . sprintf('%.3F %.3F', $length, 100 - $length) . '"'
                . ' stroke-dashoffset="' . sprintf('%.3F', $offset) . '"><title>'
                . htmlescape($item['label'] . ' : ' . $count . ' (' . $pct . ')') . '</title></circle>';
            $offset -= $share;

            $inner = '<span class="advdash-donut-swatch" style="background:' . htmlescape($item['color']) . '"></span>'
                . '<span class="advdash-donut-name">' . htmlescape($item['label']) . '</span>'
                . '<span class="advdash-donut-count">' . htmlescape($count) . '</span>'
                . '<span class="advdash-donut-pct">' . htmlescape($pct) . '</span>';
            $legend .= '<li>' . self::link($item['url'], $inner, 'advdash-donut-item', ' data-seg="' . $i . '" data-pct="' . htmlescape($pct) . '" data-name="' . htmlescape($item['label']) . '"') . '</li>';
        }
        $svg .= '</svg>';

        $total_text = Html::formatNumber($total, false, 0);
        $html .= '<div class="advdash-g-body advdash-donut-body">';
        $html .= '<div class="advdash-donut-chart">' . $svg
            . '<div class="advdash-donut-center" aria-hidden="true"><span class="advdash-donut-total" data-default="' . htmlescape($total_text) . '">'
            . htmlescape($total_text) . '</span><span class="advdash-donut-unit" data-default="' . htmlescape((string) $p['unit']) . '">'
            . htmlescape((string) $p['unit']) . '</span></div></div>';
        $html .= '<ul class="advdash-donut-legend" aria-label="' . htmlescape(sprintf(__('%1$s : %2$s au total', 'advanceddashboard'), (string) $p['label'], $total_text)) . '">'
            . $legend . '</ul>';
        $html .= '</div></div>';
        $html .= self::donutScript($id);

        return $html . Widget::fitScript($id);
    }

    /**
     * Pourcentage en anneau, avec le repère de l'objectif et l'état en clair.
     * Reçoit les données du fournisseur « kpi » (valeur, précédente, objectif, sens).
     *
     * @param array<string, mixed> $params
     */
    public static function ring(array $params = []): string
    {
        $p = array_merge([
            'label'        => '',
            'icon'         => '',
            'alt'          => '',
            'kind'         => Metrics::KIND_PERCENT,
            'better'       => 'up',
            'value'        => null,
            'previous'     => null,
            'target'       => null,
            'period_label' => '',
            'sample'       => null,
            'url'          => '',
            'color'        => '',
            'filters'      => [],
        ], $params);

        $id     = Widget::domId('advdash-ring', $p);
        $value  = Widget::number($p['value']);
        $prev   = Widget::number($p['previous']);
        $target = Widget::number($p['target']);
        $better = is_string($p['better']) ? $p['better'] : null;
        $status = Widget::status(Metrics::KIND_PERCENT, $better, $value, $target);

        $html  = Widget::colorStyle($id, (string) $p['color'], '#ffffff') . self::style();
        $html .= '<div id="' . $id . '" class="card advdash-g advdash-ring' . Widget::filterClasses($p['filters']) . '" data-testid="dashboard-widget"'
            . ' title="' . htmlescape(trim($p['alt'] . ($p['period_label'] !== '' ? "\n" . sprintf(__('Période : %s', 'advanceddashboard'), $p['period_label']) : ''))) . '">';
        $html .= '<div class="advdash-g-head"><span class="advdash-g-title"><i class="' . htmlescape((string) $p['icon']) . '" aria-hidden="true"></i> '
            . htmlescape((string) $p['label']) . '</span></div>';

        $fill = $value === null ? 0 : max(0, min(100, $value));
        $svg  = '<svg class="advdash-ring-svg" viewBox="0 0 42 42" aria-hidden="true">'
            . '<circle class="advdash-ring-track" cx="21" cy="21" r="15.9155" />';
        if ($fill > 0) {
            $svg .= '<circle class="advdash-ring-fill" cx="21" cy="21" r="15.9155" stroke-dasharray="'
                . sprintf('%.3F %.3F', $fill, 100 - $fill) . '" stroke-dashoffset="25" />';
        }
        if ($target !== null && $target > 0 && $target < 100) {
            // Repère de l'objectif : un trait radial qui traverse l'anneau.
            $angle = deg2rad(360 * $target / 100 - 90);
            $svg  .= sprintf(
                '<line class="advdash-ring-tick" x1="%.2F" y1="%.2F" x2="%.2F" y2="%.2F" />',
                21 + 12.2 * cos($angle),
                21 + 12.2 * sin($angle),
                21 + 19.6 * cos($angle),
                21 + 19.6 * sin($angle)
            );
        }
        $svg .= '</svg>';

        $value_text = $value === null ? '—' : Widget::format(Metrics::KIND_PERCENT, $value);
        $inner  = '<div class="advdash-ring-chart">' . $svg . '<div class="advdash-ring-center"><span class="advdash-ring-value">'
            . htmlescape($value_text) . '</span></div></div>';

        $inner .= '<div class="advdash-ring-text">';
        if ($value === null) {
            $inner .= '<span class="advdash-ring-status">' . htmlescape(__('Aucun ticket résolu sur la période', 'advanceddashboard')) . '</span>';
        } else {
            if ($status !== null) {
                $labels = [
                    'good' => __('Objectif atteint', 'advanceddashboard'),
                    'warn' => __('Proche de l\'objectif', 'advanceddashboard'),
                    'bad'  => __('Sous l\'objectif', 'advanceddashboard'),
                ];
                $inner .= '<span class="advdash-ring-status advdash-tone-' . $status . '">' . self::toneIcon($status, false) . htmlescape($labels[$status]) . '</span>';
            }
            $details = [];
            if ($target !== null) {
                $details[] = htmlescape(sprintf(
                    $better === 'down' ? __('objectif ≤ %s', 'advanceddashboard') : __('objectif ≥ %s', 'advanceddashboard'),
                    Widget::format(Metrics::KIND_PERCENT, $target)
                ));
            }
            if ($prev !== null) {
                $trend = Widget::trend($value, $prev, $better);
                $arrow = $value > $prev ? '↗' : ($value < $prev ? '↘' : '→');
                $sr    = match ($trend) {
                    'better' => __('en amélioration', 'advanceddashboard'),
                    'worse'  => __('en baisse', 'advanceddashboard'),
                    default  => __('stable', 'advanceddashboard'),
                };
                $details[] = '<span class="advdash-trend-' . $trend . '"><span aria-hidden="true">' . $arrow . '</span> '
                    . htmlescape(sprintf(__('était %s', 'advanceddashboard'), Widget::format(Metrics::KIND_PERCENT, $prev)))
                    . '<span class="visually-hidden"> (' . htmlescape($sr) . ')</span></span>';
            }
            if (is_numeric($p['sample']) && (int) $p['sample'] > 0) {
                $details[] = htmlescape(sprintf(
                    _n('%d ticket', '%d tickets', (int) $p['sample'], 'advanceddashboard'),
                    (int) $p['sample']
                ));
            }
            $inner .= '<span class="advdash-ring-detail">' . implode(' · ', $details) . '</span>';
        }
        $inner .= '</div>';

        $html .= self::link((string) $p['url'], $inner, 'advdash-g-body advdash-ring-body');
        $html .= '</div>';

        return $html . Widget::fitScript($id);
    }

    // ------------------------------------------------------------------
    // Rendu
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $row */
    private static function row(array $row, ?string $first_chip): string
    {
        $tone   = (string) ($row['tone'] ?? 'info');
        $chip   = isset($row['chip']) ? (string) $row['chip'] : null;
        $hidden = $chip !== null && $first_chip !== null && $chip !== $first_chip ? ' hidden' : '';

        $main = self::toneIcon($tone);
        if (($row['lead'] ?? '') !== '') {
            $main .= '<span class="advdash-g-lead">' . htmlescape((string) $row['lead']) . '</span>';
        }
        $main .= '<span class="advdash-g-text"><span class="advdash-g-label">' . htmlescape((string) ($row['label'] ?? '')) . '</span>';
        if (($row['meta'] ?? '') !== '') {
            $main .= '<span class="advdash-g-meta">' . htmlescape((string) $row['meta']) . '</span>';
        }
        $main .= '</span>';

        $html  = '<li class="advdash-g-row advdash-tone-' . htmlescape($tone) . '"' . ($chip !== null ? ' data-chip="' . htmlescape($chip) . '"' : '') . $hidden . '>';
        $html .= self::link((string) ($row['url'] ?? ''), $main, 'advdash-g-row-main');
        $action = is_array($row['action'] ?? null) ? $row['action'] : [];
        $url    = Widget::safeUrl($action['url'] ?? '');
        if ($url !== '') {
            $html  .= '<a class="advdash-g-action" href="' . htmlescape($url) . '"'
                . (($action['new_tab'] ?? false) ? ' target="_blank" rel="noopener"' : '') . '>'
                . (($action['icon'] ?? '') !== '' ? '<i class="' . htmlescape((string) $action['icon']) . '" aria-hidden="true"></i> ' : '')
                . htmlescape((string) ($action['label'] ?? '')) . '</a>';
        }
        $html .= '</li>';
        return $html;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function chipHasRows(array $rows, ?string $chip): bool
    {
        foreach ($rows as $row) {
            if ((string) ($row['chip'] ?? '') === $chip) {
                return true;
            }
        }
        return false;
    }

    private static function toneIcon(string $tone, bool $with_sr = true): string
    {
        if (!isset(self::TONES[$tone])) {
            return '';
        }
        $html = '<i class="advdash-g-icon ' . self::TONES[$tone] . '" aria-hidden="true"></i>';
        $text = self::toneText($tone);
        if ($with_sr && $text !== '') {
            $html .= '<span class="visually-hidden">' . htmlescape($text) . ' : </span>';
        }
        return $html;
    }

    private static function toneText(string $tone): string
    {
        return match ($tone) {
            'bad'   => __('Urgent', 'advanceddashboard'),
            'warn'  => __('À surveiller', 'advanceddashboard'),
            'good'  => __('OK', 'advanceddashboard'),
            'done'  => __('Terminé', 'advanceddashboard'),
            'now'   => __('En cours', 'advanceddashboard'),
            'next'  => __('À venir', 'advanceddashboard'),
            default => '',
        };
    }

    private static function link(string $url, string $inner, string $class, string $attrs = ''): string
    {
        $url = Widget::safeUrl($url);
        if ($url === '') {
            return '<span class="' . htmlescape($class) . '"' . $attrs . '>' . $inner . '</span>';
        }
        return '<a class="' . htmlescape($class) . '" href="' . htmlescape($url) . '"' . $attrs . '>' . $inner . '</a>';
    }

    private static function chipsScript(string $id): string
    {
        $js_id = Widget::json($id);
        return <<<HTML
            <script>
                (() => {
                    const root = document.getElementById({$js_id});
                    if (!root) {
                        return;
                    }
                    root.addEventListener('click', (event) => {
                        const chip = event.target.closest('.advdash-g-chip');
                        if (!chip || !root.contains(chip)) {
                            return;
                        }
                        event.preventDefault();
                        event.stopPropagation();
                        const key = chip.dataset.chip;
                        root.querySelectorAll('.advdash-g-chip').forEach((c) => c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'));
                        let visible = 0;
                        root.querySelectorAll('.advdash-g-row[data-chip]').forEach((row) => {
                            row.hidden = row.dataset.chip !== key;
                            visible += row.hidden ? 0 : 1;
                        });
                        const empty = root.querySelector('[data-chip-empty]');
                        if (empty) {
                            empty.hidden = visible > 0;
                        }
                        const footer = root.querySelector('[data-footer]');
                        if (footer) {
                            footer.hidden = chip.dataset.footerUrl === '';
                            footer.setAttribute('href', chip.dataset.footerUrl);
                            footer.firstChild.textContent = chip.dataset.footerLabel + ' ';
                        }
                        // Tableaux par profil : la carte reprend la hauteur de ses lignes.
                        window.advdashFit?.(root);
                    });
                })();
            </script>
HTML;
    }

    private static function donutScript(string $id): string
    {
        $js_id = Widget::json($id);
        return <<<HTML
            <script>
                (() => {
                    const root = document.getElementById({$js_id});
                    if (!root) {
                        return;
                    }
                    const total = root.querySelector('.advdash-donut-total');
                    const unit = root.querySelector('.advdash-donut-unit');
                    const show = (seg) => {
                        const item = seg === null ? null : root.querySelector('.advdash-donut-item[data-seg="' + seg + '"]');
                        if (item === null) {
                            root.removeAttribute('data-active');
                            root.querySelectorAll('[data-seg]').forEach((el) => el.classList.remove('is-active'));
                            total.textContent = total.dataset.default;
                            unit.textContent = unit.dataset.default;
                            return;
                        }
                        root.setAttribute('data-active', seg);
                        root.querySelectorAll('[data-seg]').forEach((el) => el.classList.toggle('is-active', el.dataset.seg === seg));
                        total.textContent = item.dataset.pct;
                        unit.textContent = item.dataset.name;
                    };
                    root.querySelectorAll('[data-seg]').forEach((el) => {
                        el.addEventListener('mouseenter', () => show(el.dataset.seg));
                        el.addEventListener('focus', () => show(el.dataset.seg));
                        el.addEventListener('mouseleave', () => show(null));
                        el.addEventListener('blur', () => show(null));
                    });
                })();
            </script>
HTML;
    }

    /** Styles communs aux widgets des tableaux par profil. */
    private static function style(): string
    {
        return <<<CSS
            <style>
                .dashboard .advdash-g { container-type: size; display: flex; flex-direction: column; overflow: hidden; padding: 8px 12px 6px;
                    --advdash-line: rgba(127, 127, 127, .2); --advdash-soft: rgba(127, 127, 127, .09);
                    --advdash-good: #006c10; --advdash-warn: #7a4f00; --advdash-bad: #b42324;
                    --advdash-good-icon: #0aac23; --advdash-warn-icon: #d08f00; --advdash-bad-icon: #dc3c3d;
                    --advdash-track: #cce3fd; --advdash-fill: #257de0; --advdash-link: #3a5693; }
                [data-glpi-theme-dark="1"] .dashboard .advdash-g, .theme-dark .dashboard .advdash-g {
                    --advdash-good: #6fdc85; --advdash-warn: #fbc04a; --advdash-bad: #ff8b8b;
                    --advdash-good-icon: #4cc864; --advdash-warn-icon: #fbb315; --advdash-bad-icon: #ff6b6b;
                    --advdash-track: rgba(132, 185, 243, .25); --advdash-fill: #519ced; --advdash-link: #9fbcf2; }
                .dashboard .advdash-g a { color: inherit; text-decoration: none; }
                .dashboard .advdash-g-head { display: flex; align-items: center; gap: 8px; min-height: 26px; flex: none; }
                .dashboard .advdash-g-title { font-weight: 700; font-size: 1.05em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-g-badge { font-weight: 700; font-size: .8em; border-radius: 999px; padding: 0 .55em; background: var(--advdash-soft); }
                .dashboard .advdash-g-updated { margin-inline-start: auto; font-size: .78em; opacity: .7; white-space: nowrap; }
                .dashboard .advdash-g-body { flex: 1; min-height: 0; overflow: auto; display: flex; flex-direction: column; gap: 6px; padding-top: 4px; }
                .dashboard .advdash-g-summary { font-size: .85em; opacity: .8; }
                .dashboard .advdash-g-section { font-size: .78em; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; opacity: .7; margin-top: 2px; }
                .dashboard .advdash-g-icon { flex: none; font-size: 1.05em; }
                .dashboard .advdash-tone-bad .advdash-g-icon { color: var(--advdash-bad-icon); }
                .dashboard .advdash-tone-warn .advdash-g-icon { color: var(--advdash-warn-icon); }
                .dashboard .advdash-tone-good .advdash-g-icon, .dashboard .advdash-tone-done .advdash-g-icon { color: var(--advdash-good-icon); }
                .dashboard .advdash-tone-now .advdash-g-icon { color: var(--advdash-fill); }
                .dashboard .advdash-tone-info .advdash-g-icon, .dashboard .advdash-tone-next .advdash-g-icon { opacity: .6; }
                .dashboard .advdash-g-rows { list-style: none; margin: 0; padding: 0; }
                .dashboard .advdash-g-row { display: flex; align-items: center; gap: 8px; border-bottom: 1px solid var(--advdash-line); }
                .dashboard .advdash-g-row:last-child { border-bottom: 0; }
                .dashboard .advdash-g-row[hidden] { display: none; }
                .dashboard .advdash-g-row-main { flex: 1; min-width: 0; display: flex; align-items: center; gap: 8px; padding: 5px 4px; border-radius: 6px; }
                .dashboard a.advdash-g-row-main:hover, .dashboard a.advdash-g-row-main:focus-visible { background: var(--advdash-soft); }
                .dashboard .advdash-g-lead { flex: none; font-weight: 700; min-width: 1.6em; font-variant-numeric: tabular-nums; }
                .dashboard .advdash-g-text { min-width: 0; display: flex; flex-direction: column; }
                .dashboard .advdash-g-label { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-g-meta { font-size: .8em; opacity: .72; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-tone-done .advdash-g-label { opacity: .7; }
                .dashboard .advdash-g-action { flex: none; font-size: .82em; font-weight: 600; border: 1px solid var(--advdash-line); border-radius: 6px;
                    padding: 2px 8px; color: var(--advdash-link) !important; white-space: nowrap; }
                .dashboard .advdash-g-action:hover, .dashboard .advdash-g-action:focus-visible { background: var(--advdash-soft); }
                .dashboard .advdash-g-empty { margin: 6px 0; opacity: .75; }
                .dashboard .advdash-g-empty[hidden] { display: none; }
                .dashboard .advdash-g-ok { margin: 2px 0 0; font-size: .85em; display: flex; gap: 6px; align-items: center; color: var(--advdash-good); }
                .dashboard .advdash-g-ok .advdash-g-icon { color: var(--advdash-good-icon); }
                .dashboard .advdash-g-footer { flex: none; display: block; font-size: .85em; font-weight: 600; padding: 4px 4px 0;
                    border-top: 1px solid var(--advdash-line); color: var(--advdash-link) !important; }
                .dashboard .advdash-g-footer[hidden] { display: none; }
                .dashboard .advdash-g-chips { display: flex; flex-wrap: wrap; gap: 4px; }
                .dashboard .advdash-g-chip { border: 1px solid var(--advdash-line); background: transparent; color: inherit; border-radius: 999px;
                    padding: 1px 10px; font-size: .82em; line-height: 1.6; }
                .dashboard .advdash-g-chip[aria-pressed="true"] { background: var(--advdash-fill); border-color: var(--advdash-fill); color: #fff; }
                .dashboard .advdash-g-chip-count { font-weight: 700; }
                .dashboard .advdash-g-stats { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px;
                    grid-template-columns: repeat(auto-fit, minmax(118px, 1fr)); }
                .dashboard .advdash-g-stat { display: flex; flex-direction: column; height: 100%; padding: 6px 8px; border-radius: 8px; background: var(--advdash-soft); }
                .dashboard a.advdash-g-stat:hover, .dashboard a.advdash-g-stat:focus-visible { outline: 2px solid var(--advdash-line); }
                .dashboard .advdash-g-stat-label { font-size: .8em; opacity: .8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-g-stat-value { font-size: 1.6em; font-weight: 700; line-height: 1.15; font-variant-numeric: tabular-nums; }
                .dashboard .advdash-g-stats-fill { flex: 1; min-height: 0; grid-template-columns: repeat(2, minmax(0, 1fr)); grid-auto-rows: minmax(0, 1fr); }
                .dashboard .advdash-g-stats-fill .advdash-g-stat { justify-content: center; gap: 1px; padding: 6px 12px; min-width: 0; overflow: hidden; }
                .dashboard .advdash-g-stats-fill .advdash-g-stat-label { font-size: clamp(12px, 5.5cqh, 15px); }
                .dashboard .advdash-g-stats-fill .advdash-g-stat-value { font-size: clamp(20px, 10cqh, 34px); }
                .dashboard .advdash-g-stats-fill .advdash-g-stat-detail { font-size: clamp(11px, 5cqh, 14px); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; }
                @container (min-width: 760px) { .dashboard .advdash-g-stats-fill { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
                .dashboard .advdash-g-stat-detail .advdash-g-icon { margin-inline-end: 4px; }
                .dashboard .advdash-g-stat-detail { font-size: .78em; display: flex; gap: 4px; align-items: center; opacity: .9; }
                .dashboard .advdash-tone-bad .advdash-g-stat-detail { color: var(--advdash-bad); opacity: 1; }
                .dashboard .advdash-tone-warn .advdash-g-stat-detail { color: var(--advdash-warn); opacity: 1; }
                .dashboard .advdash-tone-good .advdash-g-stat-detail { color: var(--advdash-good); opacity: 1; }
                .dashboard .advdash-g-total { font-size: .9em; opacity: .85; }
                .dashboard .advdash-g-total-value { font-size: 1.7em; font-weight: 700; opacity: 1; }
                .dashboard .advdash-g-tiles { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px;
                    grid-template-columns: repeat(auto-fit, minmax(96px, 1fr)); }
                .dashboard .advdash-g-tile { display: grid; grid-template-columns: auto 1fr; column-gap: 6px; align-items: center;
                    padding: 5px 8px; border-radius: 8px; background: var(--advdash-soft); height: 100%; }
                .dashboard .advdash-g-tile i { grid-row: span 2; font-size: 1.3em; opacity: .75; }
                .dashboard .advdash-g-tile-value { font-weight: 700; font-size: 1.15em; font-variant-numeric: tabular-nums; }
                .dashboard .advdash-g-tile-label { font-size: .75em; opacity: .8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard a.advdash-g-tile:hover, .dashboard a.advdash-g-tile:focus-visible { outline: 2px solid var(--advdash-line); }
                .dashboard .advdash-donut-body { flex-direction: row; align-items: center; gap: 12px; overflow: hidden; }
                .dashboard .advdash-donut-chart, .dashboard .advdash-ring-chart { position: relative; flex: none; height: min(100%, 46cqw); aspect-ratio: 1; max-height: 190px; min-height: 70px; }
                .dashboard .advdash-donut-svg, .dashboard .advdash-ring-svg { width: 100%; height: 100%; display: block; }
                .dashboard .advdash-donut-track { fill: none; stroke: var(--advdash-soft); stroke-width: 6; }
                .dashboard .advdash-donut-seg { fill: none; stroke-width: 6; transition: opacity .15s, stroke-width .15s; }
                .dashboard .advdash-donut[data-active] .advdash-donut-seg:not(.is-active) { opacity: .25; }
                .dashboard .advdash-donut-seg.is-active { stroke-width: 7; }
                .dashboard .advdash-donut-center, .dashboard .advdash-ring-center { position: absolute; inset: 22%; display: flex; flex-direction: column;
                    align-items: center; justify-content: center; text-align: center; line-height: 1.1; pointer-events: none; }
                .dashboard .advdash-donut-total { font-weight: 700; font-size: clamp(14px, 9cqh, 26px); font-variant-numeric: tabular-nums; }
                .dashboard .advdash-donut-unit { font-size: clamp(9px, 4.6cqh, 12px); opacity: .75; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
                .dashboard .advdash-donut-legend { list-style: none; margin: 0; padding: 0; flex: 1; min-width: 0; max-height: 100%; overflow: auto; }
                .dashboard .advdash-donut-item { display: grid; grid-template-columns: 10px 1fr auto auto; gap: 6px; align-items: center;
                    padding: 3px 4px; border-radius: 6px; font-size: .88em; }
                .dashboard .advdash-donut-item:hover, .dashboard .advdash-donut-item:focus-visible, .dashboard .advdash-donut-item.is-active { background: var(--advdash-soft); }
                .dashboard .advdash-donut-swatch { width: 10px; height: 10px; border-radius: 3px; }
                .dashboard .advdash-donut-name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                .dashboard .advdash-donut-count { font-weight: 700; font-variant-numeric: tabular-nums; }
                .dashboard .advdash-donut-pct { opacity: .7; font-size: .9em; min-width: 3.6em; text-align: end; font-variant-numeric: tabular-nums; }
                @container (max-width: 300px) {
                    .dashboard .advdash-donut-body { flex-direction: column; align-items: stretch; }
                    .dashboard .advdash-donut-chart { height: 42cqh; align-self: center; }
                }
                .dashboard .advdash-ring-body { flex-direction: row; align-items: center; gap: 14px; overflow: hidden; }
                .dashboard .advdash-ring-track { fill: none; stroke: var(--advdash-track); stroke-width: 5; }
                .dashboard .advdash-ring-fill { fill: none; stroke: var(--advdash-fill); stroke-width: 5; stroke-linecap: butt; }
                .dashboard .advdash-ring-tick { stroke: currentColor; stroke-width: 1.2; }
                .dashboard .advdash-ring-value { font-weight: 700; font-size: clamp(14px, 10cqh, 28px); font-variant-numeric: tabular-nums; white-space: nowrap; }
                .dashboard .advdash-ring-text { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
                .dashboard .advdash-ring-status { font-weight: 700; display: flex; gap: 6px; align-items: center; }
                .dashboard .advdash-ring-status.advdash-tone-good { color: var(--advdash-good); }
                .dashboard .advdash-ring-status.advdash-tone-warn { color: var(--advdash-warn); }
                .dashboard .advdash-ring-status.advdash-tone-bad { color: var(--advdash-bad); }
                .dashboard .advdash-ring-detail { font-size: .85em; opacity: .85; }
                .dashboard .advdash-ring .advdash-trend-better { color: var(--advdash-good); }
                .dashboard .advdash-ring .advdash-trend-worse { color: var(--advdash-bad); }
                @container (max-width: 260px) {
                    .dashboard .advdash-ring-body { flex-direction: column; align-items: center; text-align: center; gap: 6px; }
                    .dashboard .advdash-ring-chart { height: 52cqh; }
                }

                /* Tableaux par profil : la carte est aussi haute que son contenu (Widget::fitScript()).
                   Rien ne dépend plus de la hauteur de la case : tailles fixes, blocs qui ne s'étirent pas. */
                .dashboard.advdash-fit .advdash-g { container-type: inline-size; padding: 14px 18px 12px; }
                .dashboard.advdash-fit .advdash-g-body { flex: none; overflow: visible; gap: 8px; padding-top: 8px; }
                .dashboard.advdash-fit .advdash-g-stats-fill { flex: none; gap: 10px; grid-auto-rows: auto;
                    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); }
                .dashboard.advdash-fit .advdash-g-stat { height: auto; background: transparent; padding: 4px 8px; }
                .dashboard.advdash-fit a.advdash-g-stat:hover, .dashboard.advdash-fit a.advdash-g-stat:focus-visible { background: var(--advdash-soft); outline: 0; }
                .dashboard.advdash-fit .advdash-g-stats-fill .advdash-g-stat { justify-content: flex-start; padding: 4px 8px; }
                .dashboard.advdash-fit .advdash-g-stats-fill .advdash-g-stat-label { font-size: .85em; font-weight: 600; }
                .dashboard.advdash-fit .advdash-g-stats-fill .advdash-g-stat-value { font-size: 1.9em; }
                .dashboard.advdash-fit .advdash-g-stats-fill .advdash-g-stat-detail { font-size: .8em; white-space: normal; display: flex; align-items: flex-start; }
                .dashboard.advdash-fit .advdash-g-stat-detail .advdash-g-icon { margin-top: .15em; }
                .dashboard.advdash-fit .advdash-g-tile { height: auto; }
                .dashboard.advdash-fit .advdash-donut-body, .dashboard.advdash-fit .advdash-ring-body { flex-direction: row; align-items: center; gap: 18px; padding-bottom: 6px; overflow: visible; }
                .dashboard.advdash-fit .advdash-donut-chart, .dashboard.advdash-fit .advdash-ring-chart { height: 124px; min-height: 0; max-height: none; align-self: center; }
                .dashboard.advdash-fit .advdash-donut-total, .dashboard.advdash-fit .advdash-ring-value { font-size: 20px; }
                .dashboard.advdash-fit .advdash-donut-unit { font-size: 11px; }
                /* Légende en colonnes partagées : les nombres suivent le plus long libellé, alignés entre eux. */
                .dashboard.advdash-fit .advdash-donut-legend { flex: 0 1 auto; max-height: none; overflow: visible; display: grid;
                    grid-template-columns: 10px minmax(0, max-content) auto auto; column-gap: 8px; }
                .dashboard.advdash-fit .advdash-donut-legend > li, .dashboard.advdash-fit .advdash-donut-item {
                    grid-column: 1 / -1; display: grid; grid-template-columns: subgrid; }
                .dashboard.advdash-fit .advdash-donut-name { padding-inline-end: 8px; }
                .dashboard.advdash-fit .advdash-donut-pct { min-width: 0; }
                @container (max-width: 300px) {
                    .dashboard.advdash-fit .advdash-donut-body { flex-direction: column; align-items: stretch; }
                }
                @container (max-width: 260px) {
                    .dashboard.advdash-fit .advdash-ring-body { flex-direction: column; align-items: center; text-align: center; }
                }
            </style>
CSS;
    }
}
