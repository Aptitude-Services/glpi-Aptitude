<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

/**
 * Mise en forme d'un rapport : vue dans GLPI, page imprimable et page du lien
 * envoyé au client.
 *
 * Une seule mise en page sert à l'écran et à l'impression : le PDF est produit par
 * le navigateur (« Imprimer / PDF »). Marque blanche : nom, logo et couleur de l'ESN
 * (ou d'Aptitude en vente directe) ; sections numérotées ; bloc de signatures ;
 * annexes ; empreinte SHA-256 en pied de document.
 */
class Renderer
{
    /** @var array<string, array<string, array<string, mixed>>> champs du schéma, par type puis par clé */
    private static array $fields = [];

    private static bool $css_done = false;

    // ------------------------------------------------------------------
    // Points d'entrée
    // ------------------------------------------------------------------

    /**
     * Page HTML autonome : impression, PDF, lien de consultation du client.
     * L'en-tête (marque) et le pied de page sont répétés sur chaque page imprimée.
     *
     * @param array<string, mixed> $content Report::getContent()
     * @param string               $toolbar HTML de la barre d'outils (masquée à l'impression)
     */
    public static function document(array $content, string $toolbar = ''): string
    {
        $brand = self::brand($content);
        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($content['reference'] . ' – ' . $content['document_title']) . '</title>'
            . '<style>' . self::css() . self::pageCss() . '</style></head><body>'
            . ($toolbar !== '' ? '<div class="rp-toolbar no-print">' . $toolbar . '</div>' : '')
            . '<table class="rp-page" style="' . self::brandStyle($brand) . '">'
            . '<thead><tr><td>' . self::header($content, $brand) . '</td></tr></thead>'
            . '<tfoot><tr><td>' . self::footer($content, $brand) . '</td></tr></tfoot>'
            . '<tbody><tr><td class="rp-page-body">' . self::body($content, true) . '</td></tr></tbody>'
            . '</table></body></html>';
    }

    /**
     * Corps du rapport : identification, sections numérotées, signatures, annexes.
     *
     * @param array<string, mixed> $content Report::getContent()
     * @param bool                 $print   true dans la page autonome (styles déjà présents)
     */
    public static function body(array $content, bool $print = false): string
    {
        $sections = match ($content['type']) {
            Report::TYPE_CURATIF     => self::curatif($content),
            Report::TYPE_PREVENTIF   => self::preventif($content),
            Report::TYPE_TRIMESTRIEL => self::trimestriel($content),
            default                  => [],
        };

        $html = ($print ? '' : self::inlineCss())
            . '<div class="rapport-doc" style="' . self::brandStyle(self::brand($content)) . '">';
        if (!in_array((int) $content['status'], [Report::STATUS_VALIDATED, Report::STATUS_SENT], true)) {
            $html .= '<div class="rp-draft">' . self::e(__('Document de travail – non validé', 'rapport')) . '</div>';
        }
        $html .= self::cover($content);
        foreach (array_values($sections) as $index => [$title, $inner]) {
            $html .= '<section class="rp-sec"><h2 class="rp-section"><span class="rp-num">' . ($index + 1) . '</span>'
                . self::e($title) . '</h2>' . $inner . '</section>';
        }
        return $html . self::signatures($content) . self::annexes($content) . self::integrity($content) . '</div>';
    }

    /**
     * Données reprises automatiquement, affichées en lecture seule au-dessus du
     * formulaire de saisie (le trimestriel affiche l'aperçu complet de ses calculs).
     *
     * @param array<string, mixed> $content Report::getContent()
     */
    public static function autoBlock(array $content): string
    {
        if ($content['type'] === Report::TYPE_TRIMESTRIEL) {
            return self::body($content, false);
        }
        $html = self::inlineCss() . '<div class="rapport-doc rp-compact" style="' . self::brandStyle(self::brand($content)) . '">';
        if ($content['type'] === Report::TYPE_CURATIF) {
            $s     = $content['snapshot'];
            $html .= self::curatifGeneral($content, false)
                . '<h3>' . self::e(__('Respect des engagements', 'rapport')) . '</h3>' . self::slaTable($s['sla'] ?? [])
                . self::ticketSolutions($s['solutions'] ?? []);
        } else {
            $html .= self::grid(self::parties($content))
                . '<p class="rp-note">' . self::e(__('Les équipements du contrat et les contrôles standard actifs ont été repris à la création du rapport ; ils restent modifiables ci-dessous.', 'rapport')) . '</p>';
        }
        return $html . '</div>';
    }

    // ------------------------------------------------------------------
    // Curatif : 10 sections
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     * @return list<array{0: string, 1: string}>
     */
    private static function curatif(array $c): array
    {
        $d    = $c['data'];
        $s    = $c['snapshot'];
        $type = Report::TYPE_CURATIF;

        $solution = self::fields($type, $d, ['workaround_state', 'fix_state', 'workaround', 'fix']);
        if (trim((string) ($d['fix'] ?? '')) === '') {
            $solution .= self::ticketSolutions($s['solutions'] ?? []);
        }

        return [
            [__('Informations générales', 'rapport'), self::curatifGeneral($c, true)],
            [__('Description et impact', 'rapport'), self::fields($type, $d, ['incident_start', 'interruption', 'users_affected', 'symptoms', 'degraded_services'])],
            [__('Chronologie', 'rapport'), self::dataTable($type, 'timeline', $d)],
            [__('Diagnostic', 'rapport'), self::fields($type, $d, ['cause_category', 'diag_state', 'diagnosis'])],
            [__('Solution', 'rapport'), $solution],
            [__('Respect des engagements', 'rapport'), self::slaTable($s['sla'] ?? [])],
            [__('Tests de validation', 'rapport'), self::dataTable($type, 'tests', $d)],
            [__('Temps passé', 'rapport'), self::dataTable($type, 'time_spent', $d) . self::timeSpentTotal($d) . self::fields($type, $d, ['time_comment'], false)],
            [__('Actions de suivi', 'rapport'), self::dataTable($type, 'followups', $d)],
            [__('Clôture', 'rapport'), self::fields($type, $d, ['client_confirmation', 'recurrence', 'closure_reason'])],
        ];
    }

    /** @param array<string, mixed> $c */
    private static function curatifGeneral(array $c, bool $with_intervention): string
    {
        $d     = $c['data'];
        $s     = $c['snapshot'];
        $t     = is_array($s['ticket'] ?? null) ? $s['ticket'] : [];
        $pairs = self::parties($c) + [
            __('Ticket', 'rapport')           => isset($t['id']) ? '#' . $t['id'] . (($t['name'] ?? '') !== '' ? ' – ' . $t['name'] : '') : '',
            __('Type de demande', 'rapport')  => (string) ($t['type_label'] ?? ''),
            __('Priorité', 'rapport')         => (string) ($t['priority_label'] ?? ''),
            __('Statut du ticket', 'rapport') => (string) ($t['status_label'] ?? ''),
            __('Ouverture', 'rapport')        => self::dateTime($t['date'] ?? ''),
            __('Prise en compte', 'rapport')  => self::dateTime($t['takeintoaccountdate'] ?? ''),
            __('Résolution', 'rapport')       => self::dateTime($t['solvedate'] ?? ''),
            __('Clôture du ticket', 'rapport') => self::dateTime($t['closedate'] ?? ''),
        ];
        if ($with_intervention) {
            $equipment = trim((string) ($d['equipment'] ?? ''));
            $pairs[__('Niveau d\'intervention', 'rapport')] = Schema::label('levels', $d['level'] ?? '');
            $pairs[__('Équipement(s)', 'rapport')]          = $equipment !== '' ? $equipment : implode(', ', (array) ($s['items'] ?? []));
            $pairs[__('Intervenant', 'rapport')]            = (string) ($s['author'] ?? '');
        }
        return self::grid($pairs);
    }

    /** @param array<string, mixed> $sla */
    private static function slaTable(array $sla): string
    {
        $rows     = [];
        $calendar = '';
        foreach (['tto' => __('Prise en charge', 'rapport'), 'ttr' => __('Résolution', 'rapport')] as $key => $label) {
            $part = $sla[$key] ?? null;
            if (!is_array($part)) {
                continue;
            }
            $calendar = (string) ($part['calendar'] ?? '');
            $done     = self::dateTime($part['done'] ?? '');
            $rows[]   = [
                self::e($label),
                self::e(self::dateTime($part['due'] ?? '')),
                self::e($done !== '' ? $done : __('en cours', 'rapport')),
                self::e(Builder::formatHours(isset($part['allowed_h']) ? (float) $part['allowed_h'] : null)),
                self::e(Builder::formatHours(isset($part['elapsed_h']) ? (float) $part['elapsed_h'] : null)),
                self::respected($part['respected'] ?? null),
            ];
        }
        if ($rows === []) {
            return self::none(__('Aucun engagement de délai (SLA) n\'est associé à ce ticket.', 'rapport'));
        }
        return self::table(
            [__('Engagement', 'rapport'), __('Échéance', 'rapport'), __('Réalisé le', 'rapport'), __('Temps alloué', 'rapport'), __('Temps écoulé', 'rapport'), __('Résultat', 'rapport')],
            $rows
        ) . '<p class="rp-note">' . self::e(sprintf(__('Temps comptés selon le calendrier « %s », périodes d\'attente déduites.', 'rapport'), $calendar)) . '</p>';
    }

    /** @param array<mixed> $solutions */
    private static function ticketSolutions(array $solutions): string
    {
        $html = '';
        foreach ($solutions as $solution) {
            // 4 = solution refusée par le demandeur.
            if (!is_array($solution) || trim((string) ($solution['content'] ?? '')) === '' || (int) ($solution['status'] ?? 0) === 4) {
                continue;
            }
            $html .= '<div class="rp-text">' . self::e(self::dateTime($solution['date'] ?? '')) . ' – '
                . nl2br(self::e((string) $solution['content']), false) . '</div>';
        }
        if ($html === '') {
            return '';
        }
        return '<div class="rp-block"><div class="rp-label">' . self::e(__('Solution enregistrée dans le ticket', 'rapport')) . '</div>' . $html . '</div>';
    }

    /** @param array<string, mixed> $d */
    private static function timeSpentTotal(array $d): string
    {
        $total = 0;
        $split = ['contract' => 0, 'extra' => 0];
        foreach ((array) ($d['time_spent'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $minutes = Builder::parseDuration($row['duration'] ?? '');
            $total  += $minutes;
            $split[($row['billing'] ?? '') === 'extra' ? 'extra' : 'contract'] += $minutes;
        }
        if ($total === 0) {
            return '';
        }
        return '<p class="rp-total">' . self::e(sprintf(
            __('Total : %1$s (au contrat : %2$s ; hors contrat : %3$s)', 'rapport'),
            Builder::formatMinutes($total),
            Builder::formatMinutes($split['contract']),
            Builder::formatMinutes($split['extra'])
        )) . '</p>';
    }

    // ------------------------------------------------------------------
    // Préventif : 8 sections
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     * @return list<array{0: string, 1: string}>
     */
    private static function preventif(array $c): array
    {
        $d        = $c['data'];
        $type     = Report::TYPE_PREVENTIF;
        $controls = array_values(array_filter((array) ($d['controls'] ?? []), 'is_array'));
        $counts   = self::controlCounts($controls);

        // 1. Contexte.
        $pairs = [];
        foreach (self::parties($c) as $label => $value) {
            $pairs[$label] = self::e($value);
        }
        if ((string) ($d['visit_number'] ?? '') !== '') {
            $pairs[__('Visite', 'rapport')] = self::e((string) ($d['visits_planned'] ?? '') !== ''
                ? sprintf(__('n° %1$s sur %2$s prévue(s)', 'rapport'), $d['visit_number'], $d['visits_planned'])
                : sprintf(__('n° %s', 'rapport'), $d['visit_number']));
        }
        foreach (['periodicity', 'planned_on', 'start', 'end', 'mode', 'level', 'technicians'] as $key) {
            $field = self::field($type, $key);
            $value = $field !== null ? self::value($field, $d[$key] ?? '') : '';
            if ($value !== '') {
                $pairs[(string) $field['label']] = $value;
            }
        }
        $duration = self::duration((string) ($d['start'] ?? ''), (string) ($d['end'] ?? ''));
        if ($duration !== '') {
            $pairs[__('Durée', 'rapport')] = self::e($duration);
        }

        // 6. Anomalies : contrôles « à surveiller » ou « non conformes », puis recommandations.
        $categories = Schema::options('categories');
        $anomalies  = [];
        foreach ($controls as $control) {
            if (in_array($control['result'] ?? '', ['watch', 'ko'], true)) {
                $anomalies[] = [
                    self::e($categories[$control['category'] ?? ''] ?? ''),
                    self::e($control['control'] ?? ''),
                    self::e(($control['equipment'] ?? '') !== '' ? $control['equipment'] : __('tous', 'rapport')),
                    self::resultBadge((string) $control['result']),
                    self::e($control['comment'] ?? ''),
                ];
            }
        }
        $anomalies_html = '<h3>' . self::e(__('Anomalies relevées', 'rapport')) . '</h3>'
            . self::table([__('Catégorie', 'rapport'), __('Contrôle', 'rapport'), __('Équipement', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')], $anomalies, '', __('Aucune anomalie.', 'rapport'))
            . '<h3>' . self::e(__('Recommandations', 'rapport')) . '</h3>' . self::dataTable($type, 'recommendations', $d);

        return [
            [__('Contexte de la visite', 'rapport'), self::grid($pairs, true)],
            [__('Équipements', 'rapport'), self::dataTable($type, 'equipments', $d)],
            [__('Synthèse', 'rapport'), self::controlCounter($counts) . self::fields($type, $d, ['summary'])],
            [__('Contrôles réalisés', 'rapport'), self::controlsByCategory($controls)],
            [__('Opérations réalisées', 'rapport'), self::dataTable($type, 'operations', $d)],
            [__('Anomalies et recommandations', 'rapport'), $anomalies_html],
            [__('Indicateurs', 'rapport'), self::dataTable($type, 'indicators', $d)],
            [__('Suite à donner', 'rapport'), self::fields($type, $d, ['next_date', 'next_subject'])],
        ];
    }

    /**
     * @param list<array<string, mixed>> $controls
     * @return array{total: int, ok: int, watch: int, ko: int, na: int, unrated: int}
     */
    private static function controlCounts(array $controls): array
    {
        $counts = ['total' => count($controls), 'ok' => 0, 'watch' => 0, 'ko' => 0, 'na' => 0, 'unrated' => 0];
        foreach ($controls as $control) {
            $result = (string) ($control['result'] ?? '');
            if (in_array($result, ['ok', 'watch', 'ko', 'na'], true)) {
                $counts[$result]++;
            } else {
                $counts['unrated']++;
            }
        }
        return $counts;
    }

    /** Compteur des contrôles. @param array{total: int, ok: int, watch: int, ko: int, na: int, unrated: int} $counts */
    private static function controlCounter(array $counts): string
    {
        $rated = $counts['total'] - $counts['na'] - $counts['unrated'];
        $rate  = $rated > 0 ? 100 * $counts['ok'] / $rated : null;
        return '<div class="rp-kpis">'
            . self::kpi(__('Contrôles', 'rapport'), (string) $counts['total'])
            . self::kpi(__('Conformes', 'rapport'), (string) $counts['ok'], '', 'ok')
            . self::kpi(__('À surveiller', 'rapport'), (string) $counts['watch'], '', $counts['watch'] > 0 ? 'watch' : '')
            . self::kpi(__('Non conformes', 'rapport'), (string) $counts['ko'], '', $counts['ko'] > 0 ? 'ko' : '')
            . self::kpi(__('Non applicables', 'rapport'), (string) $counts['na'])
            . self::kpi(__('Taux de conformité', 'rapport'), self::pct($rate, 0), __('hors N/A', 'rapport'))
            . '</div>';
    }

    /** @param list<array<string, mixed>> $controls */
    private static function controlsByCategory(array $controls): string
    {
        if ($controls === []) {
            return self::none();
        }
        $labels = Schema::options('categories');
        $groups = [];
        foreach ($controls as $control) {
            $groups[(string) ($control['category'] ?? '')][] = $control;
        }
        $ordered = [];
        foreach (array_keys($labels) as $category) {
            if (isset($groups[$category])) {
                $ordered[$category] = $groups[$category];
            }
        }
        $ordered += $groups;

        $html = '';
        foreach ($ordered as $category => $list) {
            $counts = self::controlCounts($list);
            $html  .= '<h3>' . self::e($labels[$category] ?? ($category !== '' ? $category : __('Autres contrôles', 'rapport')))
                . ' <span class="rp-muted">' . self::e(sprintf(__('– %1$d contrôle(s), %2$d conforme(s)', 'rapport'), $counts['total'], $counts['ok'])) . '</span></h3>';
            $rows = [];
            foreach ($list as $control) {
                $rows[] = [
                    self::e($control['control'] ?? ''),
                    self::e(($control['equipment'] ?? '') !== '' ? $control['equipment'] : __('tous', 'rapport')),
                    self::resultBadge((string) ($control['result'] ?? '')),
                    self::e($control['comment'] ?? ''),
                ];
            }
            $html .= self::table([__('Contrôle', 'rapport'), __('Équipement', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')], $rows);
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // Trimestriel : 10 sections
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     * @return list<array{0: string, 1: string}>
     */
    private static function trimestriel(array $c): array
    {
        $q = is_array($c['snapshot']['quarterly'] ?? null) ? $c['snapshot']['quarterly'] : [];
        if ($q === []) {
            return [[__('Synthèse', 'rapport'), self::none(__('Indicateurs indisponibles.', 'rapport'))]];
        }
        $tickets = $q['tickets'];
        $targets = $q['targets'];
        $rates   = $q['rates'];
        $avail   = $q['availability'];
        $prev    = $q['preventive'];
        $ontime  = (float) $targets['ontime'];
        $avail_t = (float) $targets['availability'];
        $months  = (array) ($q['period']['months'] ?? []);

        // 1. Synthèse.
        $synthesis = '<div class="rp-assessment">' . nl2br(self::e((string) ($q['assessment'] ?? '')), false) . '</div>'
            . '<div class="rp-kpis">'
            . self::kpi(__('Incidents traités', 'rapport'), (string) $tickets['total'], sprintf(__('%d résolu(s)', 'rapport'), $tickets['resolved']))
            . self::kpi(__('Prise en charge dans les délais', 'rapport'), self::pct($rates['tto']), sprintf(__('objectif %s', 'rapport'), self::pct($ontime, 0)), self::state($rates['tto'], $ontime, 5))
            . self::kpi(__('Résolution dans les délais', 'rapport'), self::pct($rates['ttr']), sprintf(__('objectif %s', 'rapport'), self::pct($ontime, 0)), self::state($rates['ttr'], $ontime, 5))
            . self::kpi(__('Disponibilité', 'rapport'), self::pct($avail['global'], 2), sprintf(__('objectif %s', 'rapport'), self::pct($avail_t, 2)), self::state($avail['global'], $avail_t, 0.5))
            . self::kpi(__('Visites préventives', 'rapport'), sprintf('%d / %d', $prev['done'], $prev['planned']), sprintf(__('%1$d contrôle(s), %2$d anomalie(s)', 'rapport'), $prev['controls'], $prev['anomalies']))
            . '</div><div class="rp-two"><div><h3>' . self::e(__('Faits marquants', 'rapport')) . '</h3>' . self::listing((array) ($q['highlights'] ?? []))
            . '</div><div><h3>' . self::e(__('Points d\'attention', 'rapport')) . '</h3>' . self::listing((array) ($q['attention'] ?? [])) . '</div></div>';

        // 2. Activité.
        $max_month = 1;
        foreach ((array) $tickets['by_month'] as $month) {
            $max_month = max($max_month, (int) $month['opened'], (int) $month['resolved']);
        }
        $activity_rows = [];
        foreach ($months as $ym => $label) {
            $month           = $tickets['by_month'][$ym] ?? ['opened' => 0, 'resolved' => 0];
            $activity_rows[] = [self::e($label . ' ' . substr((string) $ym, 0, 4)), self::barCell((int) $month['opened'], $max_month), self::barCell((int) $month['resolved'], $max_month)];
        }
        $activity = self::grid([
            __('Tickets du trimestre', 'rapport')           => (string) $tickets['total'],
            __('Résolus ou clos', 'rapport')                => (string) $tickets['resolved'],
            __('Nouveaux', 'rapport')                       => (string) $tickets['new'],
            __('En cours', 'rapport')                       => (string) $tickets['in_progress'],
            __('En attente du client', 'rapport')           => (string) $tickets['waiting_client'],
            __('En attente de prérequis', 'rapport')        => (string) $tickets['waiting_prereq'],
        ]) . self::table([__('Mois', 'rapport'), __('Ouverts', 'rapport'), __('Résolus', 'rapport')], $activity_rows)
            . '<p class="rp-note">' . self::e(__('Seuls les tickets dont le rapport curatif est validé sont comptés.', 'rapport')) . '</p>';

        // 3. Respect des engagements.
        $priority_rows = [];
        foreach ((array) $q['by_priority'] as $row) {
            $priority_rows[] = [
                self::e($row['label']),
                (string) (int) $row['count'],
                self::e(Builder::formatHours($row['tto_target_h'] ?? null)),
                self::e(Builder::formatHours($row['tto_actual_h'] ?? null)),
                self::e(sprintf('%d / %d', $row['tto_ok'], $row['tto_total'])),
                self::e(Builder::formatHours($row['ttr_target_h'] ?? null)),
                self::e(Builder::formatHours($row['ttr_actual_h'] ?? null)),
                self::e(sprintf('%d / %d', $row['ttr_ok'], $row['ttr_total'])),
            ];
        }
        $commitments = '<div class="rp-gauges">'
            . self::gauge($rates['tto'], $ontime, __('Prise en charge dans les délais', 'rapport'), 5)
            . self::gauge($rates['ttr'], $ontime, __('Résolution dans les délais', 'rapport'), 5)
            . '</div>' . self::table([
                __('Priorité', 'rapport'), __('Tickets', 'rapport'),
                __('Prise en charge : délai moyen alloué', 'rapport'), __('réel moyen', 'rapport'), __('dans les délais', 'rapport'),
                __('Résolution : délai moyen alloué', 'rapport'), __('réel moyen', 'rapport'), __('dans les délais', 'rapport'),
            ], $priority_rows, '', __('Aucun ticket avec engagement de délai.', 'rapport'))
            . '<p class="rp-note">' . self::e(__('Délais comptés selon le calendrier du SLA de chaque ticket (heures ouvrées), périodes d\'attente déduites.', 'rapport')) . '</p>';

        // 4. Disponibilité.
        $availability_rows = [];
        foreach ($months as $ym => $label) {
            $availability_rows[] = [
                self::e($label . ' ' . substr((string) $ym, 0, 4)),
                self::e(Builder::formatMinutes((int) ($q['downtime']['by_month'][$ym] ?? 0))),
                self::e(self::pct(isset($avail['by_month'][$ym]) ? (float) $avail['by_month'][$ym] : null, 2)),
            ];
        }
        $availability = '<div class="rp-gauges">' . self::gauge((float) $avail['global'], $avail_t, __('Disponibilité du trimestre', 'rapport'), 0.5) . '</div>'
            . self::grid([
                __('Interruptions cumulées', 'rapport') => Builder::formatMinutes((int) $q['downtime']['minutes']),
                __('Mode de calcul', 'rapport')         => !empty($avail['manual'])
                    ? sprintf(__('valeur saisie (calcul : %s)', 'rapport'), self::pct((float) $avail['computed'], 2))
                    : __('durées d\'interruption des curatifs, sur 24 h/24 et 7 j/7', 'rapport'),
            ]) . self::table([__('Mois', 'rapport'), __('Interruptions', 'rapport'), __('Disponibilité', 'rapport')], $availability_rows);

        // 5. Maintenance préventive.
        $visit_rows = [];
        foreach ((array) $q['visits'] as $visit) {
            $visit_rows[] = [self::e($visit['reference']), self::e(self::date($visit['date'] ?? '')), (string) (int) $visit['controls'], (string) (int) $visit['anomalies']];
        }
        $preventive = '<div class="rp-kpis">'
            . self::kpi(__('Visites réalisées', 'rapport'), sprintf('%d / %d', $prev['done'], $prev['planned']), __('réalisées / prévues', 'rapport'), $prev['done'] >= $prev['planned'] ? 'ok' : 'watch')
            . self::kpi(__('Contrôles', 'rapport'), (string) $prev['controls'])
            . self::kpi(__('Conformes', 'rapport'), (string) $prev['compliant'], '', 'ok')
            . self::kpi(__('Anomalies', 'rapport'), (string) $prev['anomalies'], '', $prev['anomalies'] > 0 ? 'watch' : '')
            . '</div>' . self::table([__('Visite', 'rapport'), __('Date', 'rapport'), __('Contrôles', 'rapport'), __('Anomalies', 'rapport')], $visit_rows, '', __('Aucune visite préventive validée sur la période.', 'rapport'))
            . '<h3>' . self::e(__('État du parc par site', 'rapport')) . '</h3>' . self::healthMatrix((array) $prev['health']);

        // 6. Analyse des incidents.
        $recurrent_rows = [];
        foreach ((array) $q['recurrent'] as $recurrent) {
            $recurrent_rows[] = [self::e($recurrent['cause']), (string) (int) $recurrent['count'], self::e(implode(', ', (array) $recurrent['tickets']))];
        }
        $overrun_rows = [];
        foreach ((array) $q['overruns'] as $overrun) {
            $overrun_rows[] = [
                self::e($overrun['reference']),
                self::e('#' . $overrun['ticket'] . ' – ' . $overrun['title']),
                self::e($overrun['priority']),
                is_array($overrun['tto'] ?? null) ? self::respected($overrun['tto']['respected'] ?? null) : '—',
                is_array($overrun['ttr'] ?? null) ? self::respected($overrun['ttr']['respected'] ?? null) : '—',
            ];
        }
        $analysis = '<div class="rp-two"><div><h3>' . self::e(__('Causes', 'rapport')) . '</h3>' . self::bars((array) $q['causes'])
            . '</div><div><h3>' . self::e(__('Équipements les plus touchés', 'rapport')) . '</h3>' . self::bars((array) $q['equipments']) . '</div></div>'
            . '<h3>' . self::e(__('Incidents récurrents', 'rapport')) . '</h3>'
            . self::table([__('Cause', 'rapport'), __('Occurrences', 'rapport'), __('Rapports', 'rapport')], $recurrent_rows, '', __('Aucun incident récurrent.', 'rapport'))
            . '<h3>' . self::e(__('Dépassements de délai', 'rapport')) . '</h3>'
            . self::table([__('Rapport', 'rapport'), __('Ticket', 'rapport'), __('Priorité', 'rapport'), __('Prise en charge', 'rapport'), __('Résolution', 'rapport')], $overrun_rows, '', __('Aucun dépassement.', 'rapport'));

        // 7. Actions réalisées.
        $done_rows = [];
        foreach (array_slice((array) $q['done_actions'], 0, 40) as $action) {
            $done_rows[] = [self::e(self::date($action['date'] ?? '')), self::e($action['action']), self::e($action['source'])];
        }
        $done = '<p>' . self::e(sprintf(
            __('%1$d opération(s) de maintenance et %2$d correction(s) définitive(s) sur la période.', 'rapport'),
            $q['done_counters']['operations'],
            $q['done_counters']['fixes']
        )) . '</p>' . self::table([__('Date', 'rapport'), __('Action', 'rapport'), __('Rapport', 'rapport')], $done_rows);

        // 8. Recommandations.
        $priorities = Schema::options('priorities');
        $efforts    = Schema::options('efforts');
        $reco_rows  = [];
        foreach ((array) $q['recommendations'] as $reco) {
            $reco_rows[] = [
                self::e($reco['recommendation']),
                self::e($priorities[$reco['priority']] ?? ''),
                self::e($efforts[$reco['effort']] ?? ''),
                self::e($reco['owner']),
                self::e(self::date($reco['due'] ?? '')),
                self::e($reco['source']),
            ];
        }
        $recommendations = ($reco_rows !== [] ? '<h3>' . self::e(__('Matrice impact / effort', 'rapport')) . '</h3>' . self::matrix((array) $q['matrix']) : '')
            . self::table([__('Recommandation', 'rapport'), __('Priorité', 'rapport'), __('Effort', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Rapport', 'rapport')], $reco_rows, '', __('Aucune recommandation.', 'rapport'));

        // 9. Plan d'action.
        $plan_rows = [];
        foreach ((array) $q['action_plan'] as $action) {
            $plan_rows[] = [
                self::e($action['action']),
                self::e($action['owner']),
                self::e(self::date($action['due'] ?? '')),
                self::e($action['status']),
                self::e($priorities[$action['priority']] ?? ''),
                self::e($action['source']),
            ];
        }
        $plan = self::table([__('Action', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Statut', 'rapport'), __('Priorité', 'rapport'), __('Origine', 'rapport')], $plan_rows, '', __('Aucune action en cours.', 'rapport'));

        // 10. Décisions attendues du COMEX.
        $decisions = (array) ($q['comex_decisions'] ?? []);
        $comex     = ($decisions !== []
            ? '<ol class="rp-list">' . implode('', array_map(static fn($d) => '<li>' . self::e($d) . '</li>', $decisions)) . '</ol>'
            : self::none(__('Aucune décision attendue.', 'rapport')))
            . (($q['next_meeting'] ?? '') !== '' ? self::grid([__('Prochain point', 'rapport') => (string) $q['next_meeting']]) : '');

        return [
            [__('Synthèse du trimestre', 'rapport'), $synthesis],
            [__('Activité', 'rapport'), $activity],
            [__('Respect des engagements', 'rapport'), $commitments],
            [__('Disponibilité', 'rapport'), $availability],
            [__('Maintenance préventive', 'rapport'), $preventive],
            [__('Analyse des incidents', 'rapport'), $analysis],
            [__('Actions réalisées', 'rapport'), $done],
            [__('Recommandations', 'rapport'), $recommendations],
            [__('Plan d\'action', 'rapport'), $plan],
            [__('Décisions attendues du COMEX', 'rapport'), $comex],
        ];
    }

    /** @param array<string, array<string, string>> $health site => catégorie => ok|warn|na */
    private static function healthMatrix(array $health): string
    {
        if ($health === []) {
            return self::none();
        }
        $categories = Schema::options('categories');
        $rows       = [];
        foreach ($health as $site => $states) {
            $row = [self::e((string) $site)];
            foreach (array_keys($categories) as $category) {
                $row[] = match ($states[$category] ?? 'na') {
                    'ok'    => self::badge('ok', __('OK', 'rapport')),
                    'warn'  => self::badge('watch', __('Attention', 'rapport')),
                    default => '<span class="rp-muted">—</span>',
                };
            }
            $rows[] = $row;
        }
        return self::table(array_merge([__('Site', 'rapport')], array_values($categories)), $rows, 'rp-health');
    }

    /** @param array<string, array<string, list<string>>> $matrix impact => effort => recommandations */
    private static function matrix(array $matrix): string
    {
        $impacts = ['high' => __('Impact élevé', 'rapport'), 'medium' => __('Impact moyen', 'rapport'), 'low' => __('Impact faible', 'rapport')];
        $efforts = ['low' => __('Effort faible', 'rapport'), 'medium' => __('Effort moyen', 'rapport'), 'high' => __('Effort élevé', 'rapport')];
        $html    = '<table class="rp-table rp-matrix"><thead><tr><th></th>';
        foreach ($efforts as $label) {
            $html .= '<th>' . self::e($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($impacts as $impact => $impact_label) {
            $html .= '<tr><th>' . self::e($impact_label) . '</th>';
            foreach (array_keys($efforts) as $effort) {
                $class = match (true) {
                    $impact === 'high' && $effort !== 'high' => ' class="rp-quick"',
                    $impact === 'low' && $effort === 'high'  => ' class="rp-heavy"',
                    default                                  => '',
                };
                $items = (array) ($matrix[$impact][$effort] ?? []);
                $html .= '<td' . $class . '>' . ($items !== []
                    ? '<ul class="rp-list">' . implode('', array_map(static fn($i) => '<li>' . self::e($i) . '</li>', $items)) . '</ul>'
                    : '') . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table><p class="rp-note">' . self::e(__('En vert : gains rapides (impact élevé, effort limité). Impact déduit de la priorité de la recommandation.', 'rapport')) . '</p>';
    }

    // ------------------------------------------------------------------
    // Identification, signatures, annexes
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $c */
    private static function cover(array $c): string
    {
        $s      = $c['snapshot'];
        $client = ($s['client'] ?? '') !== '' ? EntityConfig::shortName((string) $s['client']) : __('Général (tous)', 'rapport');
        $date   = $c['type'] === Report::TYPE_TRIMESTRIEL
            ? sprintf(__('du %1$s au %2$s', 'rapport'), self::date($c['date_begin']), self::date($c['date_end']))
            : self::date($c['date_begin']);
        $meta = [
            __('Référence', 'rapport')    => (string) $c['reference'],
            __('Client final', 'rapport') => $client,
            $c['type'] === Report::TYPE_TRIMESTRIEL ? __('Période', 'rapport') : __('Date', 'rapport') => $date,
        ];
        if (!empty($s['direct_sale'])) {
            $meta[__('Prestataire', 'rapport')] = (string) ($s['brand']['name'] ?? '');
        } elseif (($s['esn'] ?? '') !== '') {
            $meta[__('ESN', 'rapport')] = EntityConfig::shortName((string) $s['esn']);
        }
        $html = '<div class="rp-cover"><div class="rp-cover-type">' . self::e($c['document_title']) . '</div>'
            . '<h1 class="rp-cover-title">' . self::e($c['name']) . '</h1><div class="rp-cover-meta">';
        foreach ($meta as $label => $value) {
            if ($value !== '') {
                $html .= '<span><b>' . self::e($label) . '</b>' . self::e($value) . '</span>';
            }
        }
        return $html . '</div></div>';
    }

    /** @param array<string, mixed> $c */
    private static function signatures(array $c): string
    {
        $s     = $c['snapshot'];
        $d     = $c['data'];
        $cells = [[
            $c['type'] === Report::TYPE_TRIMESTRIEL ? __('Rédigé par', 'rapport') : __('Intervenant', 'rapport'),
            (string) ($s['author'] ?? ''),
            !empty($c['date_submit']) ? sprintf(__('Soumis le %s', 'rapport'), self::dateTime($c['date_submit'])) : '',
            true,
        ], [
            __('Validé par', 'rapport'),
            (string) ($s['validator'] ?? ''),
            !empty($c['date_validation']) ? sprintf(__('Validation électronique le %s', 'rapport'), self::dateTime($c['date_validation'])) : '',
            empty($c['date_validation']),
        ]];
        if ($c['type'] !== Report::TYPE_TRIMESTRIEL) {
            $name = trim((string) ($d['client_rep_name'] ?? ''));
            $role = trim((string) ($d['client_rep_role'] ?? ''));
            $cells[] = [
                __('Pour le client', 'rapport'),
                $name . ($name !== '' && $role !== '' ? ', ' : '') . $role,
                !empty($c['date_received'])
                    ? sprintf(__('Réception confirmée le %1$s (%2$s)', 'rapport'), self::dateTime($c['date_received']), $c['received_by'])
                    : '',
                true,
            ];
        }
        $html = '<section class="rp-sec rp-signatures"><h2 class="rp-section">' . self::e(__('Signatures', 'rapport')) . '</h2><div class="rp-sign-grid">';
        foreach ($cells as [$label, $name, $detail, $box]) {
            $html .= '<div class="rp-sign"><div class="rp-sign-t">' . self::e($label) . '</div>'
                . '<div class="rp-sign-n">' . self::e($name) . '</div>'
                . '<div class="rp-sign-d">' . self::e($detail) . '</div>'
                . ($box ? '<div class="rp-sign-box">' . self::e(__('Signature', 'rapport')) . '</div>' : '') . '</div>';
        }
        return $html . '</div></section>';
    }

    /** @param array<string, mixed> $c */
    private static function annexes(array $c): string
    {
        $html  = '';
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) ($c['data']['annexes'] ?? '')))));
        if ($lines !== []) {
            $html .= '<ol class="rp-list">' . implode('', array_map(static fn($l) => '<li>' . self::e($l) . '</li>', $lines)) . '</ol>';
        }

        $q = $c['type'] === Report::TYPE_TRIMESTRIEL && is_array($c['snapshot']['quarterly'] ?? null) ? $c['snapshot']['quarterly'] : null;
        if ($q !== null) {
            $rows = [];
            foreach ((array) $q['curatifs'] as $curatif) {
                $rows[] = [
                    self::e($curatif['reference']),
                    self::e('#' . $curatif['ticket']),
                    self::e($curatif['title']),
                    self::e(self::dateTime($curatif['date'] ?? '')),
                    self::e($curatif['priority']),
                    self::e($curatif['status']),
                    self::e($curatif['cause']),
                    self::e(Builder::formatMinutes((int) $curatif['interruption'])),
                    $curatif['tto'] === null ? '—' : self::respected($curatif['tto']),
                    $curatif['ttr'] === null ? '—' : self::respected($curatif['ttr']),
                ];
            }
            $html .= '<h3>' . self::e(__('Rapports curatifs pris en compte', 'rapport')) . '</h3>' . self::table([
                __('Rapport', 'rapport'), __('Ticket', 'rapport'), __('Intitulé', 'rapport'), __('Ouverture', 'rapport'), __('Priorité', 'rapport'),
                __('Statut', 'rapport'), __('Cause', 'rapport'), __('Interruption', 'rapport'), __('Prise en charge', 'rapport'), __('Résolution', 'rapport'),
            ], $rows, 'rp-small');
        }

        if ($html === '') {
            return '';
        }
        return '<section class="rp-sec rp-annexes"><h2 class="rp-section">' . self::e(__('Annexes', 'rapport')) . '</h2>' . $html . '</section>';
    }

    /** @param array<string, mixed> $c */
    private static function integrity(array $c): string
    {
        if (($c['fingerprint'] ?? '') === '') {
            return '';
        }
        return '<p class="rp-integrity">' . self::e(sprintf(
            __('Rapport %1$s validé le %2$s par %3$s. Empreinte SHA-256 du contenu validé : %4$s', 'rapport'),
            $c['reference'],
            self::dateTime($c['date_validation']),
            (string) ($c['snapshot']['validator'] ?? ''),
            $c['fingerprint']
        )) . '</p>';
    }

    /** @param array<string, mixed> $brand */
    private static function header(array $c, array $brand): string
    {
        $mark = $brand['logo'] !== ''
            ? '<img src="' . self::e($brand['logo']) . '" alt="' . self::e($brand['name']) . '">'
            : '<span class="rp-brand-name">' . self::e($brand['name']) . '</span>';
        return '<div class="rp-header"><div>' . $mark . '</div><div class="rp-header-doc"><div>' . self::e($c['document_title'])
            . '</div><div class="rp-header-ref">' . self::e($c['reference']) . '</div></div></div>';
    }

    /** @param array<string, mixed> $brand */
    private static function footer(array $c, array $brand): string
    {
        return '<div class="rp-footer"><span>' . self::e($brand['name'] . ' · ' . $c['document_title'] . ' · ' . $c['reference'])
            . '</span><span>' . self::e(__('Document confidentiel', 'rapport')) . '</span></div>';
    }

    // ------------------------------------------------------------------
    // Briques
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $c @return array<string, string> */
    private static function parties(array $c): array
    {
        $s        = $c['snapshot'];
        $contract = is_array($s['contract'] ?? null) ? $s['contract'] : [];
        $num      = (string) ($contract['num'] ?? '');
        return [
            __('Client final', 'rapport') => ($s['client'] ?? '') !== '' ? EntityConfig::shortName((string) $s['client']) : __('Général (tous)', 'rapport'),
            __('ESN', 'rapport')          => !empty($s['direct_sale']) ? __('Vente directe', 'rapport') : EntityConfig::shortName((string) ($s['esn'] ?? '')),
            __('Contrat', 'rapport')      => trim((string) ($contract['name'] ?? '') . ($num !== '' ? ' (' . $num . ')' : '')),
        ];
    }

    /**
     * Champs du schéma : valeurs courtes en grille, textes longs en blocs.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $keys
     */
    private static function fields(string $type, array $data, array $keys, bool $show_empty = true): string
    {
        $grid   = [];
        $blocks = '';
        foreach ($keys as $key) {
            $field = self::field($type, $key);
            if ($field === null) {
                continue;
            }
            $html = self::value($field, $data[$key] ?? '');
            if ($html === '') {
                continue;
            }
            if ($field['type'] === 'textarea') {
                $blocks .= '<div class="rp-block"><div class="rp-label">' . self::e($field['label']) . '</div><div class="rp-text">' . $html . '</div></div>';
            } else {
                $grid[(string) $field['label']] = $html;
            }
        }
        if ($grid === [] && $blocks === '') {
            return $show_empty ? self::none(__('Non renseigné.', 'rapport')) : '';
        }
        return self::grid($grid, true) . $blocks;
    }

    /**
     * Tableau saisi (colonnes du schéma).
     *
     * @param array<string, mixed> $data
     */
    private static function dataTable(string $type, string $key, array $data): string
    {
        $field = self::field($type, $key);
        $rows  = is_array($data[$key] ?? null) ? $data[$key] : [];
        if ($field === null || $rows === []) {
            return self::none();
        }
        $cells = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = [];
            foreach ($field['columns'] as $column) {
                $line[] = self::value($column, $row[$column['key']] ?? '');
            }
            $cells[] = $line;
        }
        return self::table(array_map(static fn($column) => (string) $column['label'], $field['columns']), $cells);
    }

    /** @return array<string, mixed>|null */
    private static function field(string $type, string $key): ?array
    {
        if (!isset(self::$fields[$type])) {
            self::$fields[$type] = [];
            foreach (Schema::forType($type) as $section) {
                foreach ($section['fields'] as $field) {
                    self::$fields[$type][$field['key']] = $field;
                }
            }
        }
        return self::$fields[$type][$key] ?? null;
    }

    /**
     * Valeur saisie mise en forme (HTML échappé ; chaîne vide si non renseignée).
     *
     * @param array<string, mixed> $field
     */
    private static function value(array $field, mixed $value): string
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return '';
        }
        return match ($field['type']) {
            'select'   => !empty($field['buttons']) ? self::resultBadge((string) $value) : self::e(Schema::label((string) $field['options'], $value)),
            'date'     => self::e(self::date((string) $value)),
            'datetime' => self::e(self::dateTime((string) $value)),
            'textarea' => nl2br(self::e((string) $value), false),
            'decimal'  => self::e(str_replace('.', ',', (string) $value)),
            default    => self::e((string) $value),
        };
    }

    /**
     * Grille « libellé : valeur » (les valeurs vides sont omises).
     *
     * @param array<string, string> $pairs
     * @param bool                  $html  valeurs déjà en HTML
     */
    private static function grid(array $pairs, bool $html = false): string
    {
        $out = '';
        foreach ($pairs as $label => $value) {
            if ($value === '') {
                continue;
            }
            $out .= '<div><div class="rp-label">' . self::e((string) $label) . '</div><div class="rp-value">' . ($html ? $value : self::e($value)) . '</div></div>';
        }
        return $out !== '' ? '<div class="rp-grid">' . $out . '</div>' : '';
    }

    /**
     * @param list<string>       $headers
     * @param list<list<string>> $rows    cellules déjà en HTML
     */
    private static function table(array $headers, array $rows, string $class = '', ?string $empty = null): string
    {
        if ($rows === []) {
            return self::none($empty);
        }
        $html = '<table class="rp-table' . ($class !== '' ? ' ' . $class : '') . '"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>' . self::e($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** @param list<string> $items */
    private static function listing(array $items): string
    {
        $items = array_values(array_filter(array_map('strval', $items), static fn($i) => trim($i) !== ''));
        if ($items === []) {
            return self::none();
        }
        return '<ul class="rp-list">' . implode('', array_map(static fn($i) => '<li>' . self::e($i) . '</li>', $items)) . '</ul>';
    }

    /** Barres horizontales. @param array<string, int> $counts libellé => nombre */
    private static function bars(array $counts, int $limit = 8): string
    {
        if ($counts === []) {
            return self::none();
        }
        $max  = max(1, ...array_map('intval', array_values($counts)));
        $html = '<table class="rp-bars">';
        foreach (array_slice($counts, 0, $limit, true) as $label => $count) {
            $html .= '<tr><td class="rp-bars-l">' . self::e((string) $label) . '</td><td><div class="rp-bar"><span style="width:'
                . (int) round(100 * (int) $count / $max) . '%"></span></div></td><td class="rp-bars-v">' . (int) $count . '</td></tr>';
        }
        return $html . '</table>';
    }

    private static function barCell(int $value, int $max): string
    {
        return '<div class="rp-barcell"><div class="rp-bar"><span style="width:' . (int) round(100 * $value / max(1, $max)) . '%"></span></div><b>' . $value . '</b></div>';
    }

    private static function gauge(?float $value, ?float $target, string $label, float $tolerance): string
    {
        $color = match (self::state($value, $target, $tolerance)) {
            'ok'    => '#4d704c',
            'watch' => '#a85a25',
            'ko'    => '#b3261e',
            default => '#5f5f66',
        };
        $percent = $value === null ? 0 : max(0, min(100, $value));
        return '<div class="rp-gauge-box"><div class="rp-gauge" style="--v:' . round($percent, 2) . ';--c:' . $color . '"><div><strong>'
            . self::e(self::pct($value, $tolerance < 1 ? 2 : 1)) . '</strong>'
            . ($target !== null ? '<small>' . self::e(sprintf(__('objectif %s', 'rapport'), self::pct($target, $tolerance < 1 ? 2 : 0))) . '</small>' : '')
            . '</div></div><div class="rp-gauge-label">' . self::e($label) . '</div></div>';
    }

    /** ok si l'objectif est atteint, watch s'il est manqué de moins de $tolerance points, ko sinon. */
    private static function state(?float $value, ?float $target, float $tolerance): string
    {
        if ($value === null || $target === null) {
            return '';
        }
        return match (true) {
            $value >= $target              => 'ok',
            $value >= $target - $tolerance => 'watch',
            default                        => 'ko',
        };
    }

    private static function kpi(string $label, string $value, string $sub = '', string $state = ''): string
    {
        return '<div class="rp-kpi' . ($state !== '' ? ' rp-s-' . $state : '') . '"><div class="rp-kpi-l">' . self::e($label) . '</div>'
            . '<div class="rp-kpi-v">' . self::e($value) . '</div>' . ($sub !== '' ? '<div class="rp-kpi-s">' . self::e($sub) . '</div>' : '') . '</div>';
    }

    private static function badge(string $state, string $label): string
    {
        return '<span class="rp-badge rp-' . self::e($state) . '">' . self::e($label) . '</span>';
    }

    private static function resultBadge(string $result): string
    {
        if ($result === '') {
            return '<span class="rp-muted">' . self::e(__('non évalué', 'rapport')) . '</span>';
        }
        return self::badge(in_array($result, ['ok', 'watch', 'ko'], true) ? $result : 'na', Schema::label('results', $result));
    }

    private static function respected(mixed $value): string
    {
        return match (true) {
            $value === 1 || $value === '1' || $value === true  => self::badge('ok', __('Respecté', 'rapport')),
            $value === 0 || $value === '0' || $value === false => self::badge('ko', __('Dépassé', 'rapport')),
            default                                            => self::badge('na', __('En cours', 'rapport')),
        };
    }

    private static function none(?string $text = null): string
    {
        return '<p class="rp-none">' . self::e($text ?? __('Néant.', 'rapport')) . '</p>';
    }

    // ------------------------------------------------------------------
    // Formats
    // ------------------------------------------------------------------

    private static function e(mixed $value): string
    {
        return htmlescape((string) $value);
    }

    private static function date(mixed $value): string
    {
        $time = !empty($value) ? strtotime((string) $value) : false;
        return $time !== false ? date('d/m/Y', $time) : '';
    }

    private static function dateTime(mixed $value): string
    {
        $time = !empty($value) ? strtotime((string) $value) : false;
        return $time !== false ? date('d/m/Y H:i', $time) : '';
    }

    private static function duration(string $start, string $end): string
    {
        $from = $start !== '' ? strtotime($start) : false;
        $to   = $end !== '' ? strtotime($end) : false;
        if ($from === false || $to === false || $to <= $from) {
            return '';
        }
        return Builder::formatMinutes((int) round(($to - $from) / 60));
    }

    private static function pct(mixed $value, int $decimals = 1): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        return number_format((float) $value, $decimals, ',', ' ') . ' %';
    }

    // ------------------------------------------------------------------
    // Marque blanche et styles
    // ------------------------------------------------------------------

    /**
     * Marque du rapport (figée à la validation), revalidée avant affichage.
     *
     * @param array<string, mixed> $content
     * @return array{name: string, color: string, logo: string}
     */
    private static function brand(array $content): array
    {
        $brand = is_array($content['snapshot']['brand'] ?? null) ? $content['snapshot']['brand'] : EntityConfig::branding(-1);
        $color = (string) ($brand['color'] ?? '');
        $logo  = (string) ($brand['logo'] ?? '');
        if (strtolower($color) === EntityConfig::LEGACY_COLOR) {
            $color = EntityConfig::DEFAULT_COLOR;
        }
        return [
            'name'  => (string) ($brand['name'] ?? '') ?: EntityConfig::DEFAULT_BRAND,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : EntityConfig::DEFAULT_COLOR,
            'logo'  => preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$#', $logo) ? $logo : '',
        ];
    }

    /** @param array{name: string, color: string, logo: string} $brand */
    private static function brandStyle(array $brand): string
    {
        $dark = strtolower($brand['color']) === EntityConfig::DEFAULT_COLOR ? EntityConfig::ACCENT_COLOR : self::shade($brand['color'], 0.315);
        return '--brand:' . $brand['color'] . ';--brand-dark:' . $dark . ';--brand-soft:' . self::tint($brand['color'], 0.86);
    }

    /** Teinte foncée d'une couleur (mélange avec du noir), pour les textes sur fond blanc. */
    private static function shade(string $hex, float $ratio): string
    {
        $out = '#';
        foreach ([1, 3, 5] as $offset) {
            $out .= sprintf('%02x', (int) round(hexdec(substr($hex, $offset, 2)) * (1 - $ratio)));
        }
        return $out;
    }

    /** Teinte claire d'une couleur (mélange avec du blanc). */
    private static function tint(string $hex, float $ratio): string
    {
        $out = '#';
        foreach ([1, 3, 5] as $offset) {
            $channel = hexdec(substr($hex, $offset, 2));
            $out    .= sprintf('%02x', (int) round($channel + (255 - $channel) * $ratio));
        }
        return $out;
    }

    /** Styles pour l'affichage dans GLPI (une fois par page). */
    private static function inlineCss(): string
    {
        if (self::$css_done) {
            return '';
        }
        self::$css_done = true;
        return '<style>' . self::css() . '</style>';
    }

    private static function css(): string
    {
        return <<<'CSS'
.rapport-doc{--brand:#f58436;--brand-dark:#a85a25;--brand-soft:#feeee3;background:#fff;color:#111111;font-family:Montserrat,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;font-size:13px;line-height:1.45;padding:20px 24px;border-radius:4px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.rapport-doc *{box-sizing:border-box}
.rapport-doc.rp-compact{padding:12px 16px}
.rapport-doc h1,.rapport-doc h2,.rapport-doc h3{color:#111111;font-weight:600;line-height:1.25}
.rapport-doc .rp-draft{border:2px dashed #b3261e;color:#b3261e;text-align:center;font-weight:700;text-transform:uppercase;letter-spacing:.06em;padding:6px;margin-bottom:14px}
.rapport-doc .rp-cover{border-left:5px solid var(--brand);padding:4px 0 4px 14px;margin:0 0 16px}
.rapport-doc .rp-cover-type{color:var(--brand-dark);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em}
.rapport-doc h1.rp-cover-title{font-size:20px;margin:4px 0 8px}
.rapport-doc .rp-cover-meta{display:flex;flex-wrap:wrap;gap:4px 22px;font-size:12px}
.rapport-doc .rp-cover-meta b{color:#5f5f66;font-weight:600;margin-right:6px}
.rapport-doc h2.rp-section{display:flex;align-items:center;gap:8px;font-size:15px;color:var(--brand-dark);border-bottom:2px solid var(--brand);padding-bottom:4px;margin:20px 0 10px;break-after:avoid;page-break-after:avoid}
.rapport-doc .rp-num{display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:var(--brand);color:#fff;font-size:12px}
.rapport-doc h3{font-size:13px;margin:12px 0 6px;break-after:avoid;page-break-after:avoid}
.rapport-doc .rp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px 18px;margin:4px 0 10px}
.rapport-doc .rp-label{font-size:11px;color:#5f5f66}
.rapport-doc .rp-value{font-weight:500;word-break:break-word}
.rapport-doc .rp-block{margin:6px 0 10px;break-inside:avoid}
.rapport-doc .rp-text{word-break:break-word}
.rapport-doc table.rp-table{width:100%;border-collapse:collapse;margin:4px 0 10px;font-size:12px}
.rapport-doc .rp-table th{background:var(--brand-soft);color:#111111;text-align:left;font-weight:600}
.rapport-doc .rp-table th,.rapport-doc .rp-table td{border:1px solid #e6e2dc;padding:4px 6px;vertical-align:top}
.rapport-doc .rp-table tr{break-inside:avoid;page-break-inside:avoid}
.rapport-doc .rp-table thead{display:table-header-group}
.rapport-doc table.rp-small{font-size:11px}
.rapport-doc .rp-muted{color:#5f5f66;font-weight:400}
.rapport-doc .rp-none{color:#5f5f66;font-style:italic;margin:4px 0 10px}
.rapport-doc .rp-note{color:#5f5f66;font-size:11px;margin:2px 0 10px}
.rapport-doc .rp-total{font-weight:600;margin:4px 0 10px}
.rapport-doc .rp-badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600;color:#fff;white-space:nowrap}
.rapport-doc .rp-ok{background:#4d704c}.rapport-doc .rp-watch{background:#a85a25}.rapport-doc .rp-ko{background:#b3261e}.rapport-doc .rp-na{background:#5f5f66}
.rapport-doc .rp-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:8px 0 12px}
.rapport-doc .rp-kpi{border:1px solid #e6e2dc;border-top:3px solid var(--brand);border-radius:4px;padding:8px 10px;break-inside:avoid}
.rapport-doc .rp-kpi-l,.rapport-doc .rp-kpi-s{font-size:11px;color:#5f5f66}
.rapport-doc .rp-kpi-v{font-size:20px;font-weight:700;color:#111111;line-height:1.25}
.rapport-doc .rp-s-ok .rp-kpi-v{color:#4d704c}.rapport-doc .rp-s-watch .rp-kpi-v{color:#a85a25}.rapport-doc .rp-s-ko .rp-kpi-v{color:#b3261e}
.rapport-doc .rp-assessment{font-size:14px;border-left:4px solid var(--brand);background:var(--brand-soft);padding:8px 12px;margin:4px 0 12px}
.rapport-doc .rp-two{display:grid;grid-template-columns:1fr 1fr;gap:18px}
.rapport-doc .rp-list{margin:4px 0 10px;padding-left:20px}
.rapport-doc .rp-bar{flex:1;min-width:50px;height:10px;border-radius:5px;overflow:hidden;background:#eceef0}
.rapport-doc .rp-bar>span{display:block;height:100%;background:var(--brand)}
.rapport-doc .rp-barcell{display:flex;align-items:center;gap:8px}
.rapport-doc .rp-barcell>b{min-width:24px;text-align:right}
.rapport-doc table.rp-bars{width:100%;border-collapse:collapse;margin:4px 0 10px;font-size:12px}
.rapport-doc .rp-bars td{padding:3px 4px}
.rapport-doc .rp-bars .rp-bars-l{width:45%}
.rapport-doc .rp-bars .rp-bars-v{width:36px;text-align:right;font-weight:600}
.rapport-doc .rp-gauges{display:flex;flex-wrap:wrap;gap:24px;margin:6px 0 12px}
.rapport-doc .rp-gauge-box{width:150px;text-align:center;break-inside:avoid}
.rapport-doc .rp-gauge{width:120px;height:120px;margin:0 auto;border-radius:50%;background:conic-gradient(var(--c) calc(var(--v) * 1%),#eceef0 0);display:flex;align-items:center;justify-content:center}
.rapport-doc .rp-gauge>div{width:90px;height:90px;border-radius:50%;background:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center}
.rapport-doc .rp-gauge strong{font-size:15px}
.rapport-doc .rp-gauge small{font-size:10px;color:#5f5f66}
.rapport-doc .rp-gauge-label{font-size:12px;margin-top:6px}
.rapport-doc table.rp-matrix td{height:56px;width:30%}
.rapport-doc .rp-matrix .rp-quick{background:#e4eae4}
.rapport-doc .rp-matrix .rp-heavy{background:#fdeee0}
.rapport-doc .rp-signatures{break-inside:avoid;page-break-inside:avoid}
.rapport-doc .rp-sign-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px}
.rapport-doc .rp-sign{border:1px solid #e6e2dc;border-radius:4px;padding:8px 10px}
.rapport-doc .rp-sign-t{font-size:11px;color:#5f5f66;text-transform:uppercase;letter-spacing:.04em}
.rapport-doc .rp-sign-n{font-weight:600;min-height:18px}
.rapport-doc .rp-sign-d{font-size:11px;color:#5f5f66;min-height:15px}
.rapport-doc .rp-sign-box{height:56px;border-top:1px dashed #e6e2dc;margin-top:8px;padding-top:2px;font-size:10px;color:#8f8b85}
.rapport-doc .rp-integrity{font-size:10px;color:#5f5f66;word-break:break-all;margin:16px 0 0;border-top:1px solid #e6e2dc;padding-top:6px}
@media (max-width:700px){.rapport-doc .rp-two{grid-template-columns:1fr}.rapport-doc{padding:14px}}
CSS;
    }

    /** Styles de la page autonome (impression A4, en-tête et pied répétés). */
    private static function pageCss(): string
    {
        return <<<'CSS'
@page{size:A4;margin:10mm 10mm 12mm}
html,body{margin:0;padding:0}
body{background:#faf7f4;color:#111111;font-family:Montserrat,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}
table.rp-page{width:210mm;max-width:100%;margin:16px auto;border-collapse:collapse;background:#fff;box-shadow:0 2px 12px rgba(0,0,0,.15)}
table.rp-page>thead>tr>td,table.rp-page>tfoot>tr>td,table.rp-page>tbody>tr>td{padding:0}
table.rp-page .rapport-doc{border-radius:0;padding:14px 18px}
.rp-header{display:flex;align-items:center;justify-content:space-between;gap:12px;background:var(--brand);color:#fff;padding:10px 18px}
.rp-header img{max-height:40px;max-width:170px;background:#fff;padding:3px 6px;border-radius:3px}
.rp-brand-name{font-size:18px;font-weight:700}
.rp-header-doc{text-align:right;font-size:12px}
.rp-header-ref{font-weight:700;font-size:13px}
.rp-footer{display:flex;justify-content:space-between;gap:12px;border-top:1px solid #e6e2dc;color:#5f5f66;font-size:10px;padding:6px 18px}
.rp-toolbar{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:center;background:#111111;color:#fff;padding:10px 16px;font-size:14px}
.rp-toolbar form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.rp-toolbar button,.rp-toolbar a.rp-btn{background:#a85a25;color:#fff;border:0;border-radius:4px;padding:8px 14px;font-size:14px;cursor:pointer;text-decoration:none}
.rp-toolbar a.rp-btn.rp-secondary{background:transparent;border:1px solid #8a94a6}
.rp-toolbar input{padding:7px 8px;border-radius:4px;border:1px solid #ccd;min-width:14rem;max-width:100%}
.rp-toolbar .rp-done{color:#8ce99a;font-weight:600}
@media print{body{background:#fff}.no-print{display:none!important}table.rp-page{width:100%;margin:0;box-shadow:none}}
@media (max-width:820px){table.rp-page{width:100%;margin:0}}
CSS;
    }
}
