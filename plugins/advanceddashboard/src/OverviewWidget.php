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
 * Widgets du tableau « Vue générale » : chiffres clés, liste à traiter, tendances,
 * performances par client, état du parc.
 *
 * Styles : public/css/overview.css. Courbes, barre du haut et logos : public/js/overview.js.
 * L'état (urgent, à surveiller) est donné par une icône et un texte lu par les lecteurs
 * d'écran, jamais par la couleur seule.
 */
final class OverviewWidget
{
    /** Hauteur minimale de la courbe (px) : elle s'étire si la carte voisine est plus haute. */
    private const CHART_HEIGHT = 170;

    private const TONES = [
        'bad'  => 'ti ti-alert-circle',
        'warn' => 'ti ti-alert-triangle',
        'info' => 'ti ti-info-circle',
    ];

    /**
     * Quatre chiffres clés, chacun dans sa carte.
     *
     * @param array<string, mixed> $params
     */
    public static function stats(array $params = []): string
    {
        $p     = $params + ['stats' => [], 'period_label' => '', 'filters' => []];
        $stats = is_array($p['stats']) ? $p['stats'] : [];
        $get   = static fn(string $key, string $field) => $stats[$key][$field] ?? null;

        $delay  = Widget::number($get('delay', 'value'));
        $sla    = Widget::number($get('sla', 'value'));
        $target = Widget::number($get('sla', 'target'));
        $period = (string) $p['period_label'];

        $sla_title = $target !== null
            ? sprintf(__('Tickets résolus avant leur échéance, %1$s. Objectif : au moins %2$s.', 'advanceddashboard'), $period, self::percent($target))
            : sprintf(__('Tickets résolus avant leur échéance, %s.', 'advanceddashboard'), $period);

        $tiles = [
            [
                'label' => __('Tickets en cours', 'advanceddashboard'),
                'value' => Html::formatNumber((float) $get('open', 'value'), false, 0),
                'title' => __('Tickets ni résolus ni clos en ce moment.', 'advanceddashboard'),
                'url'   => (string) $get('open', 'url'),
            ],
            [
                'label' => __('Tickets créés', 'advanceddashboard'),
                'value' => Html::formatNumber((float) $get('created', 'value'), false, 0),
                'title' => sprintf(__('Tickets ouverts %s.', 'advanceddashboard'), $period),
                'url'   => (string) $get('created', 'url'),
            ],
            [
                'label' => __('Délai moyen de résolution', 'advanceddashboard'),
                'value' => $delay === null ? '—' : self::delay($delay),
                'title' => sprintf(__('Tickets résolus %s, hors temps en attente.', 'advanceddashboard'), $period),
                'url'   => (string) $get('delay', 'url'),
            ],
            [
                'label' => __('Respect des SLA', 'advanceddashboard'),
                'value' => $sla === null ? '—' : self::percent($sla),
                'title' => $sla_title,
                'url'   => (string) $get('sla', 'url'),
                'extra' => self::ring($sla, Widget::status(Metrics::KIND_PERCENT, 'up', $sla, $target)),
            ],
        ];

        $html = '<ul class="advdash-ov-tiles">';
        foreach ($tiles as $tile) {
            $inner = '<span class="advdash-ov-tile-text"><span class="advdash-ov-tile-label">' . htmlescape($tile['label']) . '</span>'
                . '<span class="advdash-ov-tile-value">' . htmlescape($tile['value']) . '</span></span>' . ($tile['extra'] ?? '');
            $html .= '<li><a class="advdash-ov-tile" href="' . htmlescape(Widget::safeUrl($tile['url'])) . '" title="' . htmlescape($tile['title']) . '">' . $inner . '</a></li>';
        }
        $html .= '</ul>';

        return self::card('stats', $params, $html);
    }

    /**
     * « À traiter » : une ligne par urgence, avec le bouton qui mène à l'action.
     *
     * @param array<string, mixed> $params
     */
    public static function todo(array $params = []): string
    {
        $p     = $params + ['label' => '', 'rows' => [], 'empty' => '', 'ok_note' => ''];
        $rows  = is_array($p['rows']) ? $p['rows'] : [];
        $count = count($rows);
        $title = (string) $p['label'];
        if ($count > 0) {
            $title .= ' (' . sprintf(_n('%d urgence', '%d urgences', $count, 'advanceddashboard'), $count) . ')';
        }

        $html = self::head('ti ti-alert-triangle', $title);
        if ($rows === []) {
            $html .= '<p class="advdash-ov-empty"><i class="ti ti-circle-check" aria-hidden="true"></i> ' . htmlescape((string) $p['empty']) . '</p>';
            return self::card('todo', $params, $html);
        }

        $html .= '<ul class="advdash-ov-rows">';
        foreach ($rows as $row) {
            $tone  = isset(self::TONES[$row['tone'] ?? '']) ? (string) $row['tone'] : 'info';
            $label = self::ucfirst((string) ($row['label'] ?? ''));
            $lead  = (string) ($row['lead'] ?? '');
            $meta  = (string) ($row['meta'] ?? '');
            $url   = Widget::safeUrl($row['url'] ?? '');

            $html .= '<li class="advdash-ov-row advdash-ov-' . $tone . '"' . (isset($row['title']) ? ' title="' . htmlescape((string) $row['title']) . '"' : '') . '>';
            $html .= '<i class="advdash-ov-row-icon ' . self::TONES[$tone] . '" aria-hidden="true"></i>';
            $html .= '<span class="advdash-ov-row-text"><span class="advdash-ov-row-label"><span class="visually-hidden">'
                . htmlescape($tone === 'bad' ? __('Urgent', 'advanceddashboard') : __('À surveiller', 'advanceddashboard')) . ' : </span>'
                . ($lead !== '' ? '[' . htmlescape($lead) . '] ' : '') . htmlescape($label) . '</span>';
            if ($meta !== '') {
                $html .= '<span class="advdash-ov-muted">' . htmlescape(self::ucfirst($meta)) . '</span>';
            }
            $html .= '</span>';
            if ($url !== '') {
                $action = (string) ($row['action_label'] ?? __('Voir', 'advanceddashboard'));
                $html  .= '<a class="advdash-ov-button" href="' . htmlescape($url) . '">' . htmlescape($action)
                    . '<span class="visually-hidden"> : ' . htmlescape($label) . '</span></a>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';

        return self::card('todo', $params, $html);
    }

    /**
     * Tendances : tickets créés et résolus (courbes dessinées par overview.js).
     *
     * @param array<string, mixed> $params
     */
    public static function trend(array $params = []): string
    {
        $p       = $params + ['label' => '', 'period_label' => '', 'step' => 'day', 'dates' => [], 'created' => [], 'solved' => []];
        $created = (int) array_sum($p['created']);
        $solved  = (int) array_sum($p['solved']);
        $names   = ['created' => __('Créés', 'advanceddashboard'), 'solved' => __('Résolus', 'advanceddashboard')];

        $legend = '';
        foreach ($names as $key => $name) {
            $legend .= '<li><span class="advdash-ov-dot advdash-ov-dot-' . $key . '"></span>' . htmlescape($name) . '</li>';
        }
        $html = self::head(
            'ti ti-activity',
            (string) $p['label'],
            __('Volume des tickets', 'advanceddashboard'),
            '<ul class="advdash-ov-legend">' . $legend . '</ul>'
        );

        if ($created + $solved === 0) {
            $html .= '<p class="advdash-ov-empty">' . htmlescape(__('Aucun ticket créé ni résolu sur la période.', 'advanceddashboard')) . '</p>';
            return self::card('trend', $params, $html);
        }

        $chart = [
            'step'   => (string) $p['step'],
            'dates'  => array_values($p['dates']),
            'week'   => __('semaine du %s', 'advanceddashboard'),
            'series' => [
                ['key' => 'created', 'name' => $names['created'], 'data' => array_values($p['created'])],
                ['key' => 'solved', 'name' => $names['solved'], 'data' => array_values($p['solved'])],
            ],
        ];
        $summary = sprintf(
            __('%1$s : %2$d tickets créés et %3$d résolus.', 'advanceddashboard'),
            self::ucfirst((string) $p['period_label']),
            $created,
            $solved
        );
        // data-fit-height : hauteur retenue par Widget::fitScript(), la courbe remplit le reste de la carte.
        $html .= '<div class="advdash-ov-chart" data-fit-height="' . self::CHART_HEIGHT . '" role="img" aria-label="' . htmlescape($summary) . '"'
            . ' data-chart="' . htmlescape(Widget::json($chart)) . '"></div>';

        return self::card('trend', $params, $html);
    }

    /**
     * Performances par client : une ligne par entité, avec son logo.
     *
     * @param array<string, mixed> $params
     */
    public static function clients(array $params = []): string
    {
        $p       = $params + ['label' => '', 'data' => [], 'limit' => 0];
        $columns = is_array($p['data']['columns'] ?? null) ? $p['data']['columns'] : [];
        $rows    = is_array($p['data']['rows'] ?? null) ? $p['data']['rows'] : [];
        if ((int) $p['limit'] > 0) {
            $rows = array_slice($rows, 0, (int) $p['limit']);
        }

        $html = self::head('ti ti-gauge', (string) $p['label']);
        if ($rows === []) {
            $html .= '<p class="advdash-ov-empty">' . htmlescape(__('Aucun ticket en cours, créé ni résolu sur la période.', 'advanceddashboard')) . '</p>';
            return self::card('clients', $params, $html);
        }

        $html .= '<div class="advdash-ov-scroll"><table class="advdash-ov-table"><thead><tr>';
        foreach ($columns as $column) {
            $percent = ($column['type'] ?? '') === Metrics::KIND_PERCENT;
            $html   .= '<th scope="col"' . ($percent ? ' title="' . htmlescape((string) $column['label']) . '"' : '') . '>'
                . htmlescape($percent ? __('SLA', 'advanceddashboard') : (string) $column['label']) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $cells = array_values($row['cells']);
            $html .= '<tr>';
            foreach ($columns as $index => $column) {
                $type  = (string) ($column['type'] ?? 'text');
                $value = $cells[$index] ?? null;
                if ($type === 'text') {
                    $logo  = Widget::safeUrl($row['logo'] ?? '');
                    $html .= '<th scope="row"><a class="advdash-ov-client" href="' . htmlescape(Widget::safeUrl($row['url'] ?? '')) . '"><span class="advdash-ov-logo">'
                        . ($logo !== '' ? '<img src="' . htmlescape($logo) . '" alt="" data-logo>' : '<i class="ti ti-building" aria-hidden="true"></i>')
                        . '</span>' . htmlescape((string) $value) . '</a></th>';
                    continue;
                }
                $number = Widget::number($value);
                if ($number === null) {
                    $html .= '<td class="advdash-ov-muted">—</td>';
                    continue;
                }
                $status = Widget::status($type, $column['better'] ?? null, $number, Widget::number($column['target'] ?? null));
                $class  = $status !== null ? " advdash-ov-is-$status" : '';
                $html  .= match ($type) {
                    Metrics::KIND_DURATION => '<td><span class="advdash-ov-pill' . $class . '">' . htmlescape(Widget::duration($number)) . '</span></td>',
                    Metrics::KIND_PERCENT  => '<td><span class="advdash-ov-rate' . $class . '">' . htmlescape(self::percent($number)) . '</span></td>',
                    default                => '<td>' . htmlescape(Html::formatNumber($number, false, 0)) . '</td>',
                };
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        return self::card('clients', $params, $html);
    }

    /**
     * État du parc : une ligne par type d'équipement, avec la part opérationnelle en barre.
     *
     * @param array<string, mixed> $params
     */
    public static function assets(array $params = []): string
    {
        $p     = $params + ['label' => '', 'types' => []];
        $types = is_array($p['types']) ? $p['types'] : [];

        $html = self::head('ti ti-shield', (string) $p['label'], __('Inventaire & Disponibilité', 'advanceddashboard'));
        if ($types === []) {
            $html .= '<p class="advdash-ov-empty">' . htmlescape(__('Aucun équipement visible.', 'advanceddashboard')) . '</p>';
            return self::card('assets', $params, $html);
        }

        $help = __('Connecté : vu par l\'inventaire depuis moins de 48 h. Opérationnel : sans incident en cours.', 'advanceddashboard');
        $html .= '<ul class="advdash-ov-assets">';
        foreach ($types as $type) {
            $total = (int) $type['total'];
            $count = Html::formatNumber($total, false, 0);
            $title = $total === 0 || !empty($type['named'])
                ? sprintf(__('%1$s : %2$s', 'advanceddashboard'), $type['label'], $count)
                : $count . ' ' . $type['label'];

            $html .= '<li><i class="advdash-ov-asset-icon ' . htmlescape((string) $type['icon']) . '" aria-hidden="true"></i><div class="advdash-ov-asset">';
            $html .= '<a class="advdash-ov-asset-label" href="' . htmlescape(Widget::safeUrl($type['url'] ?? '')) . '">' . htmlescape($title) . '</a>';

            $details = [];
            if (($type['connected'] ?? null) !== null) {
                $details[] = sprintf(_n('%d connecté', '%d connectés', (int) $type['connected'], 'advanceddashboard'), (int) $type['connected']);
            }
            $operational = Widget::number($type['operational'] ?? null);
            if ($operational !== null) {
                $details[] = sprintf(__('%s opérationnels', 'advanceddashboard'), self::percent($operational));
                $html .= '<span class="advdash-ov-bar" aria-hidden="true"><span style="width:' . sprintf('%.1F', $operational) . '%"></span></span>';
            }
            if ($total > 0 && $details !== []) {
                $html .= '<span class="advdash-ov-muted" title="' . htmlescape($help) . '">'
                    . htmlescape(sprintf(__('%1$s : %2$s', 'advanceddashboard'), $type['type_name'], implode(' • ', $details))) . '</span>';
            }
            $html .= '</div></li>';
        }
        $html .= '</ul>';

        return self::card('assets', $params, $html);
    }

    // ------------------------------------------------------------------
    // Rendu
    // ------------------------------------------------------------------

    /**
     * Carte : enveloppe commune, classes des filtres (rechargement par GLPI), scripts.
     *
     * @param array<string, mixed> $params
     */
    private static function card(string $kind, array $params, string $content): string
    {
        $id    = Widget::domId("advdash-ov-$kind", $params);
        $js_id = Widget::json($id);

        return '<div id="' . $id . '" class="card advdash-ov-card advdash-ov-card-' . $kind . Widget::filterClasses($params['filters'] ?? []) . '" data-testid="dashboard-widget">'
            . $content . '</div>'
            . "<script>window.advdashOverview?.mount(document.getElementById($js_id));</script>"
            . Widget::fitScript($id);
    }

    /** En-tête : icône, titre, sous-titre, bloc à droite (HTML déjà échappé). */
    private static function head(string $icon, string $title, string $subtitle = '', string $aside = ''): string
    {
        return '<div class="advdash-ov-head"><i class="' . $icon . '" aria-hidden="true"></i><div class="advdash-ov-titles"><h3>' . htmlescape($title) . '</h3>'
            . ($subtitle !== '' ? '<span class="advdash-ov-muted">' . htmlescape($subtitle) . '</span>' : '')
            . '</div>' . $aside . '</div>';
    }

    /** Anneau de pourcentage à droite du chiffre (décoratif : le chiffre est à côté). */
    private static function ring(?float $value, ?string $status): string
    {
        $fill = $value === null ? 0.0 : max(0.0, min(100.0, $value));

        return '<svg class="advdash-ov-ring' . ($status !== null ? " advdash-ov-is-$status" : '') . '" viewBox="0 0 36 36" aria-hidden="true">'
            . '<circle class="advdash-ov-ring-track" cx="18" cy="18" r="15.9155" />'
            . ($fill > 0 ? '<circle class="advdash-ov-ring-fill" cx="18" cy="18" r="15.9155" stroke-dasharray="' . sprintf('%.2F %.2F', $fill, 100 - $fill) . '" stroke-dashoffset="25" />' : '')
            . '</svg>';
    }

    /**
     * « 100 % », « 97,5 % » : pas de décimale inutile, espace insécable.
     *
     * @internal partagé avec GeneralProvider
     */
    public static function percent(float $value): string
    {
        return Html::formatNumber($value, false, floor($value) === $value ? 0 : 1) . "\u{00A0}%";
    }

    /** Durée, avec une décimale sous 10 minutes (« 2,1 min »). */
    private static function delay(float $seconds): string
    {
        if ($seconds < 10 * MINUTE_TIMESTAMP) {
            return sprintf(__('%s min', 'advanceddashboard'), Html::formatNumber($seconds / MINUTE_TIMESTAMP, false, 1));
        }
        return Widget::duration($seconds);
    }

    private static function ucfirst(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
