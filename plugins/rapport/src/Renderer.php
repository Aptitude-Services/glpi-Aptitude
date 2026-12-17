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
 * le navigateur (« Imprimer / PDF »). Format de la maquette « Rapport curatif »
 * (Design.html, 4 pages A4) : page de garde, en-tête répété (marque, type de
 * document, référence), sections numérotées 01, 02…, signatures, annexes, pied
 * « <marque> · Document confidentiel » et « Page n / N ». Marque blanche : nom, logo
 * et couleur de l'ESN (ou d'Aptitude en vente directe). Polices de la maquette
 * (Inter, Space Grotesk, JetBrains Mono) servies par le plugin (public/fonts).
 */
class Renderer
{
    /** Orange de la maquette, utilisé à la place de la couleur institutionnelle par défaut. */
    private const DESIGN_ACCENT = '#EE7D22';

    /** Couleur des pastilles selon la valeur d'une liste du schéma. */
    private const STATE_BADGES = [
        'diag_states'       => ['identified' => 'ok', 'probable' => 'watch', 'undetermined' => 'ko'],
        'workaround_states' => ['applied' => 'ok', 'not_needed' => 'na', 'na' => 'na'],
        'fix_states'        => ['applied' => 'ok', 'planned' => 'watch', 'pending' => 'watch'],
        'test_results'      => ['ok' => 'ok', 'ko' => 'ko'],
    ];

    private const ICON_SIGN  = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>';
    private const ICON_ANNEX = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.4 11.1-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg>';
    private const ICON_CHECK = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

    private static bool $css_done = false;

    // ------------------------------------------------------------------
    // Points d'entrée
    // ------------------------------------------------------------------

    /**
     * Page HTML autonome : impression, PDF, lien de consultation du client. Mêmes
     * feuilles que dans GLPI (voir pages()) ; à l'impression, le pied (confidentialité,
     * « Page n / N ») est dessiné dans la marge basse et compte les pages réelles.
     *
     * @param array<string, mixed> $content Report::getContent()
     * @param string               $toolbar HTML de la barre d'outils (masquée à l'impression)
     * @param string               $after   HTML placé après le rapport, masqué à l'impression
     *                                      (page de signature du client)
     * @param string               $head    styles et scripts ajoutés dans <head>
     */
    public static function document(array $content, string $toolbar = '', string $after = '', string $head = ''): string
    {
        $brand = self::brand($content);
        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($content['reference'] . ' – ' . $content['document_title']) . '</title>'
            . '<style>' . self::fontCss() . self::css() . self::sheetCss() . self::pageCss($brand) . '</style>' . $head . '</head><body>'
            . ($toolbar !== '' ? '<div class="rp-toolbar no-print">' . $toolbar . '</div>' : '')
            . self::pages($content, $brand)
            . ($after !== '' ? '<div class="no-print">' . $after . '</div>' : '')
            . '</body></html>';
    }

    /**
     * Rapport affiché dans GLPI : les mêmes feuilles A4 que le PDF (page de garde,
     * puis une feuille par page de la maquette), sur fond gris.
     *
     * @param array<string, mixed> $content Report::getContent()
     */
    public static function body(array $content): string
    {
        return self::inlineCss() . '<div class="rp-viewer">' . self::pages($content, self::brand($content)) . '</div>';
    }

    /**
     * Feuilles du rapport, comme la maquette : page de garde, puis une feuille par
     * groupe de sections (pageGroups()), signatures et annexes sur la dernière.
     * Chaque feuille porte l'en-tête (répété si elle déborde à l'impression) et, à
     * l'écran, le pied « Page n / N ».
     *
     * @param array<string, mixed>                          $content Report::getContent()
     * @param array{name: string, color: string, logo: string} $brand
     */
    private static function pages(array $content, array $brand): string
    {
        $sections = array_values(match ($content['type']) {
            Report::TYPE_CURATIF     => self::curatif($content),
            Report::TYPE_PREVENTIF   => self::preventif($content),
            Report::TYPE_TRIMESTRIEL => self::trimestriel($content),
            default                  => [],
        });

        $sheets = [];
        foreach (self::pageGroups((string) $content['type'], count($sections)) as $indexes) {
            $inner = '';
            foreach ($indexes as $index) {
                [$title, $html] = $sections[$index];
                $inner .= '<section class="rp-sec">' . self::sectionHead(self::e(sprintf('%02d', $index + 1)), $title) . $html . '</section>';
            }
            $sheets[] = $inner;
        }
        if (!in_array((int) $content['status'], [Report::STATUS_VALIDATED, Report::STATUS_SENT], true)) {
            $sheets[0] = '<div class="rp-draft">' . self::e(__('Document de travail – non validé', 'rapport')) . '</div>' . $sheets[0];
        }
        $last           = count($sheets) - 1;
        $sheets[$last] .= self::signatures($content) . self::annexes($content) . self::signatureCertificate($content)
            . ($content['type'] === Report::TYPE_CURATIF ? '' : self::integrity($content));

        $style = self::brandStyle($brand);
        $total = count($sheets) + 1;
        $html  = '<div class="rp-doc-root" style="' . $style . '">' . self::cover($content, $brand);
        foreach ($sheets as $n => $inner) {
            $html .= '<div class="rp-sheet"><table class="rp-page">'
                . '<thead><tr><td>' . self::header($content, $brand) . '</td></tr></thead>'
                . '<tbody><tr><td><div class="rapport-doc" style="' . $style . '">' . $inner . '</div></td></tr></tbody>'
                . '<tfoot class="rp-screen-only"><tr><td>' . self::footer($brand, $n + 2, $total) . '</td></tr></tfoot>'
                . '</table></div>';
        }
        return $html . '</div>';
    }

    /**
     * Sections de chaque feuille (index à partir de 0). Curatif : pages 2 à 4 de la
     * maquette (01–04, 05–08, 09–10). Préventif et trimestriel, sans maquette : un
     * découpage qui laisse de la marge aux données réelles. Une feuille trop longue
     * continue sur la page suivante à l'impression ; une section absente du
     * découpage va sur la dernière feuille.
     *
     * @return list<list<int>>
     */
    private static function pageGroups(string $type, int $count): array
    {
        $groups = match ($type) {
            Report::TYPE_CURATIF     => [[0, 1, 2, 3], [4, 5, 6, 7], [8, 9]],
            Report::TYPE_PREVENTIF   => [[0, 1, 2], [3], [4, 5, 6, 7]],
            Report::TYPE_TRIMESTRIEL => [[0, 1], [2, 3], [4, 5], [6, 7, 8, 9]],
            default                  => [[]],
        };
        $placed = [];
        foreach ($groups as $g => $indexes) {
            $groups[$g] = array_values(array_filter($indexes, static fn(int $i): bool => $i < $count));
            $placed     = array_merge($placed, $groups[$g]);
        }
        $last = count($groups) - 1;
        for ($index = 0; $index < $count; $index++) {
            if (!in_array($index, $placed, true)) {
                $groups[$last][] = $index;
            }
        }
        return array_values(array_filter($groups, static fn(array $indexes): bool => $indexes !== [])) ?: [[]];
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
            return self::body($content);
        }
        $html = self::inlineCss() . '<div class="rapport-doc rp-compact" style="' . self::brandStyle(self::brand($content)) . '">';
        if ($content['type'] === Report::TYPE_CURATIF) {
            $s     = $content['snapshot'];
            $html .= self::curatifGeneral($content, false)
                . '<h3>' . self::e(__('Respect des engagements (SLA)', 'rapport')) . '</h3>' . self::slaTable($s['sla'] ?? [])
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
        $d = $c['data'];
        $s = $c['snapshot'];
        $t = is_array($s['ticket'] ?? null) ? $s['ticket'] : [];

        // 02. Description et impact.
        $description = self::cells([
            __('Début de l\'incident', 'rapport') => self::e(self::dateTime($d['incident_start'] ?? '')),
            __('Service impacté', 'rapport')      => self::e(self::scalar($d['degraded_services'] ?? '')),
            __('Utilisateurs touchés', 'rapport') => self::e(self::scalar($d['users_affected'] ?? '')),
        ]) . self::block(__('Symptômes signalés', 'rapport'), self::text($d['symptoms'] ?? ''));

        // 03. Chronologie.
        $timeline = [];
        foreach (self::rows($d, 'timeline') as $row) {
            $timeline[] = [self::e(self::date($row['date'] ?? '')), self::e(self::scalar($row['time'] ?? '')), self::e(self::scalar($row['action'] ?? ''))];
        }

        // 04. Diagnostic.
        $diagnosis = self::cells([
            __('Catégorie de cause', 'rapport') => self::e(self::scalar($d['cause_category'] ?? '')),
            __('État du diagnostic', 'rapport') => self::stateBadge('diag_states', $d['diag_state'] ?? ''),
        ]) . self::block(__('Analyse', 'rapport'), self::text($d['diagnosis'] ?? ''));

        // 05. Solution : sans détail saisi, la correction reprend la solution du ticket.
        $fix      = self::text($d['fix'] ?? '');
        $solution = '<div class="rp-cards">'
            . self::card(__('Solution temporaire', 'rapport'), self::stateBadge('workaround_states', $d['workaround_state'] ?? ''), self::text($d['workaround'] ?? ''))
            . self::card(__('Correction définitive', 'rapport'), self::stateBadge('fix_states', $d['fix_state'] ?? ''), $fix !== '' ? $fix : self::ticketSolutionText($s['solutions'] ?? []))
            . '</div>';

        // 07. Tests de validation.
        $tests = [];
        foreach (self::rows($d, 'tests') as $row) {
            $result  = self::stateBadge('test_results', $row['result'] ?? '');
            $tests[] = [
                self::e(self::scalar($row['test'] ?? '')),
                self::e(self::scalar($row['expected'] ?? '')),
                $result !== '' ? $result : '<span class="rp-muted">' . self::e(__('non évalué', 'rapport')) . '</span>',
            ];
        }

        // 08. Temps passé (durées au format « 1 h 30 »).
        $time  = [];
        $total = 0;
        foreach (self::rows($d, 'time_spent') as $row) {
            $minutes = Builder::parseDuration($row['duration'] ?? '');
            $total  += $minutes;
            $time[]  = [
                self::e(self::date($row['date'] ?? '')),
                self::e(self::scalar($row['technician'] ?? '')),
                self::e(self::scalar($row['phase'] ?? '')),
                self::e($minutes > 0 ? self::hm($minutes) : self::scalar($row['duration'] ?? '')),
            ];
        }

        // 09. Actions de suivi.
        $followups = [];
        foreach (self::rows($d, 'followups') as $row) {
            $followups[] = [self::e(self::scalar($row['action'] ?? '')), self::e(self::scalar($row['owner'] ?? '')), self::e(self::date($row['due'] ?? ''))];
        }

        // 10. Clôture.
        $closure = self::cells([
            __('Clôture du ticket', 'rapport')   => self::e(self::dateTime($t['closedate'] ?? '')),
            __('Récurrence', 'rapport')          => self::e(Schema::label('recurrences', self::scalar($d['recurrence'] ?? ''))),
            __('Satisfaction client', 'rapport') => self::e(Schema::label('satisfactions', self::scalar($d['satisfaction'] ?? ''))),
        ]) . self::block(__('Motif de clôture', 'rapport'), self::text($d['closure_reason'] ?? ''));

        return [
            [__('Informations générales', 'rapport'), self::curatifGeneral($c, true)],
            [__('Description et impact', 'rapport'), $description],
            [__('Chronologie', 'rapport'), self::table([__('Date', 'rapport'), __('Heure', 'rapport'), __('Action', 'rapport')], $timeline, '', null, ['widths' => ['22%', '14%', '64%']])],
            [__('Diagnostic', 'rapport'), $diagnosis],
            [__('Solution', 'rapport'), $solution],
            [__('Respect des engagements (SLA)', 'rapport'), self::slaTable($s['sla'] ?? [])],
            [__('Tests de validation', 'rapport'), self::table(
                [__('Test effectué', 'rapport'), __('Résultat attendu', 'rapport'), __('Résultat', 'rapport')],
                $tests,
                '',
                null,
                ['widths' => ['48%', '32%', '20%']]
            )],
            [__('Temps passé', 'rapport'), self::table(
                [__('Date', 'rapport'), __('Intervenant', 'rapport'), __('Tâche', 'rapport'), __('Durée', 'rapport')],
                $time,
                '',
                null,
                ['widths' => ['22%', '26%', '36%', '16%'], 'right' => [3], 'foot' => [self::e(__('Total', 'rapport')), '', '', self::e(self::hm($total))]]
            )],
            [__('Actions de suivi', 'rapport'), self::table(
                [__('Action', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport')],
                $followups,
                '',
                null,
                ['widths' => ['50%', '26%', '24%']]
            )],
            [__('Clôture', 'rapport'), $closure],
        ];
    }

    /**
     * 01. Informations générales (sans les champs saisis dans le cadre « Repris
     * automatiquement » du formulaire).
     *
     * @param array<string, mixed> $c
     */
    private static function curatifGeneral(array $c, bool $with_intervention): string
    {
        $d     = $c['data'];
        $s     = $c['snapshot'];
        $t     = is_array($s['ticket'] ?? null) ? $s['ticket'] : [];
        $pairs = [
            __('Client final', 'rapport')    => self::e(self::clientName($s)),
            __('Contrat', 'rapport')         => self::e(self::contractLabel($s, ' · ')),
            __('Ticket', 'rapport')          => isset($t['id']) ? self::e('#' . $t['id'] . (($t['name'] ?? '') !== '' ? ' – ' . $t['name'] : '')) : '',
            __('Type de demande', 'rapport') => self::e((string) ($t['type_label'] ?? '')),
            __('Priorité', 'rapport')        => self::e((string) ($t['priority_label'] ?? '')),
        ];
        if ($with_intervention) {
            $pairs[__('Niveau d\'intervention', 'rapport')] = self::e(Schema::label('levels', self::scalar($d['level'] ?? '')));
        }
        $pairs += [
            __('Ouverture', 'rapport')       => self::e(self::dateTime($t['date'] ?? '')),
            __('Prise en charge', 'rapport') => self::e(self::dateTime($t['takeintoaccountdate'] ?? '')),
            __('Résolution', 'rapport')      => self::e(self::dateTime($t['solvedate'] ?? '')),
        ];
        if ($with_intervention) {
            $equipment = trim(self::scalar($d['equipment'] ?? ''));
            $pairs[__('Intervenant', 'rapport')]           = self::e((string) ($s['author'] ?? ''));
            $pairs[__('Équipement(s)', 'rapport')]         = self::e($equipment !== '' ? $equipment : implode(', ', (array) ($s['items'] ?? [])));
            $pairs[__('Mode d\'intervention', 'rapport')]  = self::e(Schema::label('modes', self::scalar($d['mode'] ?? '')));
        } else {
            $pairs[__('Clôture du ticket', 'rapport')] = self::e(self::dateTime($t['closedate'] ?? ''));
        }
        return self::cells($pairs);
    }

    /** 06. Respect des engagements : cible et réalisé au format « 0 h 30 ». @param array<string, mixed> $sla */
    private static function slaTable(array $sla): string
    {
        $rows = [];
        foreach (['tto' => __('Délai de prise en charge', 'rapport'), 'ttr' => __('Délai de résolution', 'rapport')] as $key => $label) {
            $part = $sla[$key] ?? null;
            if (!is_array($part)) {
                continue;
            }
            $rows[] = [
                self::e($label),
                self::e(self::hours($part['allowed_h'] ?? null)),
                self::e(self::hours($part['elapsed_h'] ?? null)),
                self::respected($part['respected'] ?? null),
            ];
        }
        if ($rows === []) {
            return self::none(__('Aucun engagement de délai associé à ce ticket', 'rapport'));
        }
        return self::table(
            [__('Engagement', 'rapport'), __('Cible', 'rapport'), __('Réalisé', 'rapport'), __('Statut', 'rapport')],
            $rows,
            '',
            null,
            ['widths' => ['34%', '22%', '22%', '22%'], 'row_header' => true]
        );
    }

    /** Solutions du ticket (hors solutions refusées), avec leur date : cadre du formulaire. @param array<mixed> $solutions */
    private static function ticketSolutions(array $solutions): string
    {
        $html = '';
        foreach (self::acceptedSolutions($solutions) as $solution) {
            $html .= '<div>' . self::e(self::dateTime($solution['date'] ?? '')) . ' – ' . nl2br(self::e((string) $solution['content']), false) . '</div>';
        }
        return $html !== '' ? self::block(__('Solution enregistrée dans le ticket', 'rapport'), $html) : '';
    }

    /** Texte des solutions du ticket, pour la correction définitive sans détail saisi. @param array<mixed> $solutions */
    private static function ticketSolutionText(array $solutions): string
    {
        return implode('<br>', array_map(
            static fn($solution) => nl2br(self::e((string) $solution['content']), false),
            self::acceptedSolutions($solutions)
        ));
    }

    /**
     * @param array<mixed> $solutions
     * @return list<array<string, mixed>>
     */
    private static function acceptedSolutions(array $solutions): array
    {
        // 4 = solution refusée par le demandeur.
        return array_values(array_filter(
            $solutions,
            static fn($s) => is_array($s) && trim((string) ($s['content'] ?? '')) !== '' && (int) ($s['status'] ?? 0) !== 4
        ));
    }

    /** Carte « Solution temporaire » / « Correction définitive » : titre, pastille d'état, texte. */
    private static function card(string $title, string $badge, string $text): string
    {
        return '<div class="rp-card"><div class="rp-card-head"><div class="rp-card-title">' . self::e($title) . '</div>' . $badge . '</div>'
            . '<div class="rp-card-text">' . ($text !== '' ? $text : '<span class="rp-muted">—</span>') . '</div></div>';
    }

    // ------------------------------------------------------------------
    // Préventif : 8 sections
    // ------------------------------------------------------------------

    /**
     * Sections du préventif, présentées comme la maquette curative : grilles « libellé /
     * valeur », blocs gris, tableaux, pastilles d'état.
     *
     * @param array<string, mixed> $c
     * @return list<array{0: string, 1: string}>
     */
    private static function preventif(array $c): array
    {
        $d        = $c['data'];
        $s        = $c['snapshot'];
        $controls = self::rows($d, 'controls');
        $counts   = self::controlCounts($controls);

        // 01. Contexte de la visite (« — » quand une valeur manque).
        $visit = '';
        if (self::scalar($d['visit_number'] ?? '') !== '') {
            $visit = self::scalar($d['visits_planned'] ?? '') !== ''
                ? sprintf(__('n° %1$s sur %2$s', 'rapport'), $d['visit_number'], $d['visits_planned'])
                : sprintf(__('n° %s', 'rapport'), $d['visit_number']);
        }
        $technicians = trim(self::scalar($d['technicians'] ?? ''));
        $context     = self::cells([
            __('Client final', 'rapport')           => self::e(self::clientName($s)),
            __('Contrat', 'rapport')                => self::e(self::contractLabel($s, ' · ')),
            __('Visite', 'rapport')                 => self::e($visit),
            __('Périodicité', 'rapport')            => self::e(Schema::label('periodicity', self::scalar($d['periodicity'] ?? ''))),
            __('Planifiée le', 'rapport')           => self::e(self::date($d['planned_on'] ?? '')),
            __('Mode d\'intervention', 'rapport')   => self::e(Schema::label('modes', self::scalar($d['mode'] ?? ''))),
            __('Début', 'rapport')                  => self::e(self::dateTime($d['start'] ?? '')),
            __('Fin', 'rapport')                    => self::e(self::dateTime($d['end'] ?? '')),
            __('Durée', 'rapport')                  => self::e(self::duration(self::scalar($d['start'] ?? ''), self::scalar($d['end'] ?? ''))),
            __('Intervenant(s)', 'rapport')         => self::e($technicians !== '' ? $technicians : (string) ($s['author'] ?? '')),
            __('Niveau d\'intervention', 'rapport') => self::e(Schema::label('levels', self::scalar($d['level'] ?? ''))),
            __('Équipements concernés', 'rapport')  => self::e((string) count(self::rows($d, 'equipments'))),
        ]);

        // 02. Équipements.
        $equipments = [];
        foreach (self::rows($d, 'equipments') as $row) {
            $equipments[] = [self::e(self::scalar($row['name'] ?? '')), self::e(self::scalar($row['serial'] ?? '')), self::e(self::scalar($row['location'] ?? ''))];
        }

        // 05. Opérations réalisées.
        $operations = [];
        foreach (self::rows($d, 'operations') as $row) {
            $operations[] = [self::e(self::scalar($row['time'] ?? '')), self::e(self::scalar($row['operation'] ?? '')), self::e(self::scalar($row['equipment'] ?? ''))];
        }

        // 06. Anomalies (contrôles « à surveiller » ou « non conformes »), puis recommandations.
        $categories = Schema::options('categories');
        $anomalies  = [];
        foreach ($controls as $control) {
            if (in_array($control['result'] ?? '', ['watch', 'ko'], true)) {
                $anomalies[] = [
                    self::e($categories[self::scalar($control['category'] ?? '')] ?? ''),
                    self::e(self::scalar($control['control'] ?? '')),
                    self::e(self::scalar($control['equipment'] ?? '') !== '' ? self::scalar($control['equipment']) : __('tous', 'rapport')),
                    self::resultBadge((string) $control['result']),
                    self::e(self::scalar($control['comment'] ?? '')),
                ];
            }
        }
        $recommendations = [];
        foreach (self::rows($d, 'recommendations') as $row) {
            $recommendations[] = [
                self::e(self::scalar($row['recommendation'] ?? '')),
                self::priorityBadge(self::scalar($row['priority'] ?? '')),
                self::e(Schema::label('efforts', self::scalar($row['effort'] ?? ''))),
                self::e(self::scalar($row['owner'] ?? '')),
                self::e(self::date($row['due'] ?? '')),
                self::e(self::scalar($row['ticket'] ?? '')),
            ];
        }
        $anomalies_html = '<h3>' . self::e(__('Anomalies relevées', 'rapport')) . '</h3>'
            . self::table(
                [__('Catégorie', 'rapport'), __('Contrôle', 'rapport'), __('Équipement', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')],
                $anomalies,
                '',
                __('Aucune anomalie.', 'rapport'),
                ['widths' => ['18%', '28%', '16%', '16%', '22%']]
            )
            . '<h3>' . self::e(__('Recommandations', 'rapport')) . '</h3>'
            . self::table(
                [__('Recommandation', 'rapport'), __('Priorité', 'rapport'), __('Effort', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Ticket', 'rapport')],
                $recommendations,
                '',
                __('Aucune recommandation.', 'rapport'),
                ['widths' => ['32%', '12%', '10%', '16%', '16%', '14%']]
            );

        // 07. Indicateurs.
        $indicators = [];
        foreach (self::rows($d, 'indicators') as $row) {
            $indicators[] = [self::e(self::scalar($row['indicator'] ?? '')), self::e(self::scalar($row['before'] ?? '')), self::e(self::scalar($row['after'] ?? ''))];
        }

        return [
            [__('Contexte de la visite', 'rapport'), $context],
            [__('Équipements', 'rapport'), self::table(
                [__('Équipement', 'rapport'), __('N° de série', 'rapport'), __('Site', 'rapport')],
                $equipments,
                '',
                null,
                ['widths' => ['44%', '24%', '32%']]
            )],
            [__('Synthèse', 'rapport'), self::controlCounter($counts) . self::block(__('Synthèse de la visite', 'rapport'), self::text($d['summary'] ?? ''))],
            [__('Contrôles réalisés', 'rapport'), self::controlsByCategory($controls)],
            [__('Opérations réalisées', 'rapport'), self::table(
                [__('Heure', 'rapport'), __('Opération', 'rapport'), __('Équipement', 'rapport')],
                $operations,
                '',
                null,
                ['widths' => ['14%', '56%', '30%']]
            )],
            [__('Anomalies et recommandations', 'rapport'), $anomalies_html],
            [__('Indicateurs', 'rapport'), self::table(
                [__('Indicateur', 'rapport'), __('Avant', 'rapport'), __('Après', 'rapport')],
                $indicators,
                '',
                null,
                ['widths' => ['50%', '25%', '25%']]
            )],
            [__('Suite à donner', 'rapport'), self::cells([
                __('Prochaine intervention', 'rapport') => self::e(self::date($d['next_date'] ?? '')),
                __('Objet', 'rapport')                  => self::e(self::scalar($d['next_subject'] ?? '')),
            ])],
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

    /**
     * Compteur des contrôles et état d'ensemble (pastille).
     *
     * @param array{total: int, ok: int, watch: int, ko: int, na: int, unrated: int} $counts
     */
    private static function controlCounter(array $counts): string
    {
        $rated = $counts['total'] - $counts['na'] - $counts['unrated'];
        $rate  = $rated > 0 ? 100 * $counts['ok'] / $rated : null;
        $state = match (true) {
            $counts['total'] === 0 => '',
            $counts['ko'] > 0      => self::badge('ko', __('Non conforme', 'rapport')),
            $counts['watch'] > 0   => self::badge('watch', __('À surveiller', 'rapport')),
            $counts['unrated'] > 0 => self::badge('na', __('Incomplet', 'rapport')),
            default                => self::badge('ok', __('Conforme', 'rapport')),
        };
        return self::cells([
            __('Contrôles réalisés', 'rapport') => (string) $counts['total'],
            __('Conformes', 'rapport')          => (string) $counts['ok'],
            __('Taux de conformité', 'rapport') => self::e(self::pct($rate, 0))
                . ($rate !== null ? ' <span class="rp-muted">' . self::e(__('hors N/A', 'rapport')) . '</span>' : ''),
            __('À surveiller', 'rapport')       => (string) $counts['watch'],
            __('Non conformes', 'rapport')      => (string) $counts['ko'],
            __('État d\'ensemble', 'rapport')   => $state,
        ]);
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
            $groups[self::scalar($control['category'] ?? '')][] = $control;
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
                    self::e(self::scalar($control['control'] ?? '')),
                    self::e(self::scalar($control['equipment'] ?? '') !== '' ? self::scalar($control['equipment']) : __('tous', 'rapport')),
                    self::resultBadge(self::scalar($control['result'] ?? '')),
                    self::e(self::scalar($control['comment'] ?? '')),
                ];
            }
            $html .= self::table(
                [__('Contrôle', 'rapport'), __('Équipement', 'rapport'), __('Résultat', 'rapport'), __('Commentaire', 'rapport')],
                $rows,
                '',
                null,
                ['widths' => ['36%', '20%', '18%', '26%']]
            );
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // Trimestriel : 10 sections
    // ------------------------------------------------------------------

    /**
     * Sections du trimestriel, présentées comme la maquette curative : cartes
     * d'indicateurs, grilles « libellé / valeur », tableaux « Engagement / Objectif /
     * Réalisé / Statut », pastilles d'état.
     *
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
        $visits  = (int) $prev['planned'] > 0
            ? ((int) $prev['done'] >= (int) $prev['planned']
                ? self::badge('ok', __('Programme tenu', 'rapport'))
                : self::badge('watch', __('Programme incomplet', 'rapport')))
            : '';

        // 01. Synthèse.
        $synthesis = self::block(__('Appréciation générale', 'rapport'), self::text($q['assessment'] ?? ''))
            . '<div class="rp-kpis">'
            . self::kpi(__('Incidents traités', 'rapport'), (string) $tickets['total'], sprintf(__('%d résolu(s)', 'rapport'), $tickets['resolved']))
            . self::kpi(__('Prise en charge dans les délais', 'rapport'), self::pct($rates['tto']), sprintf(__('objectif %s', 'rapport'), self::pct($ontime, 0)), self::objective($rates['tto'], $ontime, 5))
            . self::kpi(__('Résolution dans les délais', 'rapport'), self::pct($rates['ttr']), sprintf(__('objectif %s', 'rapport'), self::pct($ontime, 0)), self::objective($rates['ttr'], $ontime, 5))
            . self::kpi(__('Disponibilité', 'rapport'), self::pct($avail['global'], 2), sprintf(__('objectif %s', 'rapport'), self::pct($avail_t, 2)), self::objective($avail['global'], $avail_t, 0.5))
            . self::kpi(__('Visites préventives', 'rapport'), sprintf('%d / %d', $prev['done'], $prev['planned']), __('réalisées / prévues', 'rapport'), $visits)
            . self::kpi(__('Anomalies relevées', 'rapport'), (string) $prev['anomalies'], sprintf(__('sur %d contrôle(s)', 'rapport'), $prev['controls']))
            . '</div><div class="rp-two">'
            . self::block(__('Faits marquants', 'rapport'), self::listing((array) ($q['highlights'] ?? [])))
            . self::block(__('Points d\'attention', 'rapport'), self::listing((array) ($q['attention'] ?? [])))
            . '</div>';

        // 02. Activité.
        $max_month = 1;
        foreach ((array) $tickets['by_month'] as $month) {
            $max_month = max($max_month, (int) $month['opened'], (int) $month['resolved']);
        }
        $activity_rows = [];
        foreach ($months as $ym => $label) {
            $month           = $tickets['by_month'][$ym] ?? ['opened' => 0, 'resolved' => 0];
            $activity_rows[] = [self::e($label . ' ' . substr((string) $ym, 0, 4)), self::barCell((int) $month['opened'], $max_month), self::barCell((int) $month['resolved'], $max_month)];
        }
        $activity = self::cells([
            __('Tickets du trimestre', 'rapport')    => self::e((string) $tickets['total']),
            __('Résolus ou clos', 'rapport')         => self::e((string) $tickets['resolved']),
            __('Nouveaux', 'rapport')                => self::e((string) $tickets['new']),
            __('En cours', 'rapport')                => self::e((string) $tickets['in_progress']),
            __('En attente du client', 'rapport')    => self::e((string) $tickets['waiting_client']),
            __('En attente de prérequis', 'rapport') => self::e((string) $tickets['waiting_prereq']),
        ]) . self::table([__('Mois', 'rapport'), __('Ouverts', 'rapport'), __('Résolus', 'rapport')], $activity_rows, '', null, ['widths' => ['30%', '35%', '35%']])
            . '<p class="rp-note">' . self::e(__('Seuls les tickets dont le rapport curatif est validé sont comptés.', 'rapport')) . '</p>';

        // 03. Respect des engagements : comme le tableau SLA du curatif, puis le détail par priorité.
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
        $commitments = self::targetTable([
            [__('Prise en charge dans les délais', 'rapport'), self::pct($ontime, 0), self::pct($rates['tto']), self::objective($rates['tto'], $ontime, 5)],
            [__('Résolution dans les délais', 'rapport'), self::pct($ontime, 0), self::pct($rates['ttr']), self::objective($rates['ttr'], $ontime, 5)],
        ]) . '<h3>' . self::e(__('Détail par priorité', 'rapport')) . '</h3>'
            . self::table([
                __('Priorité', 'rapport'), __('Tickets', 'rapport'),
                __('Prise en charge : délai moyen alloué', 'rapport'), __('réel moyen', 'rapport'), __('dans les délais', 'rapport'),
                __('Résolution : délai moyen alloué', 'rapport'), __('réel moyen', 'rapport'), __('dans les délais', 'rapport'),
            ], $priority_rows, 'rp-small', __('Aucun ticket avec engagement de délai.', 'rapport'), ['widths' => ['12%', '9%', '15%', '11%', '11%', '15%', '13%', '14%']])
            . '<p class="rp-note">' . self::e(__('Délais comptés selon le calendrier du SLA de chaque ticket (heures ouvrées), périodes d\'attente déduites.', 'rapport')) . '</p>';

        // 04. Disponibilité.
        $availability_rows = [];
        foreach ($months as $ym => $label) {
            $availability_rows[] = [
                self::e($label . ' ' . substr((string) $ym, 0, 4)),
                self::e(Builder::formatMinutes((int) ($q['downtime']['by_month'][$ym] ?? 0))),
                self::e(self::pct(isset($avail['by_month'][$ym]) ? (float) $avail['by_month'][$ym] : null, 2)),
            ];
        }
        $availability = self::targetTable([
            [__('Disponibilité du trimestre', 'rapport'), self::pct($avail_t, 2), self::pct($avail['global'], 2), self::objective((float) $avail['global'], $avail_t, 0.5)],
        ]) . self::cells([
            __('Interruptions cumulées', 'rapport') => self::e(Builder::formatMinutes((int) $q['downtime']['minutes'])),
            __('Mode de calcul', 'rapport')         => self::e(!empty($avail['manual'])
                ? sprintf(__('valeur saisie (calcul : %s)', 'rapport'), self::pct((float) $avail['computed'], 2))
                : __('durées d\'interruption des curatifs, sur 24 h/24 et 7 j/7', 'rapport')),
        ]) . self::table([__('Mois', 'rapport'), __('Interruptions', 'rapport'), __('Disponibilité', 'rapport')], $availability_rows, '', null, ['widths' => ['40%', '30%', '30%']]);

        // 05. Maintenance préventive.
        $visit_rows = [];
        foreach ((array) $q['visits'] as $visit) {
            $visit_rows[] = [self::e($visit['reference']), self::e(self::date($visit['date'] ?? '')), (string) (int) $visit['controls'], (string) (int) $visit['anomalies']];
        }
        $preventive = self::cells([
            __('Visites réalisées / prévues', 'rapport') => self::e(sprintf('%d / %d', $prev['done'], $prev['planned'])),
            __('Contrôles', 'rapport')                   => self::e((string) $prev['controls']),
            __('Conformes', 'rapport')                   => self::e((string) $prev['compliant']),
            __('Anomalies', 'rapport')                   => self::e((string) $prev['anomalies']),
            __('Programme', 'rapport')                   => $visits,
        ]) . self::table(
            [__('Visite', 'rapport'), __('Date', 'rapport'), __('Contrôles', 'rapport'), __('Anomalies', 'rapport')],
            $visit_rows,
            '',
            __('Aucune visite préventive validée sur la période.', 'rapport'),
            ['widths' => ['34%', '22%', '22%', '22%']]
        ) . '<h3>' . self::e(__('État du parc par site', 'rapport')) . '</h3>' . self::healthMatrix((array) $prev['health']);

        // 06. Analyse des incidents.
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
            . self::table([__('Cause', 'rapport'), __('Occurrences', 'rapport'), __('Rapports', 'rapport')], $recurrent_rows, '', __('Aucun incident récurrent.', 'rapport'), ['widths' => ['40%', '18%', '42%']])
            . '<h3>' . self::e(__('Dépassements de délai', 'rapport')) . '</h3>'
            . self::table(
                [__('Rapport', 'rapport'), __('Ticket', 'rapport'), __('Priorité', 'rapport'), __('Prise en charge', 'rapport'), __('Résolution', 'rapport')],
                $overrun_rows,
                '',
                __('Aucun dépassement.', 'rapport'),
                ['widths' => ['30%', '28%', '12%', '15%', '15%']]
            );

        // 07. Actions réalisées.
        $done_rows = [];
        foreach (array_slice((array) $q['done_actions'], 0, 40) as $action) {
            $done_rows[] = [self::e(self::date($action['date'] ?? '')), self::e($action['action']), self::e($action['source'])];
        }
        $done = self::cells([
            __('Opérations de maintenance', 'rapport') => self::e((string) $q['done_counters']['operations']),
            __('Corrections définitives', 'rapport')   => self::e((string) $q['done_counters']['fixes']),
        ]) . self::table([__('Date', 'rapport'), __('Action', 'rapport'), __('Rapport', 'rapport')], $done_rows, '', null, ['widths' => ['15%', '51%', '34%']]);

        // 08. Recommandations.
        $reco_rows = [];
        foreach ((array) $q['recommendations'] as $reco) {
            $reco_rows[] = [
                self::e($reco['recommendation']),
                self::priorityBadge((string) $reco['priority']),
                self::e(Schema::label('efforts', (string) $reco['effort'])),
                self::e($reco['owner']),
                self::e(self::date($reco['due'] ?? '')),
                self::e($reco['source']),
            ];
        }
        $recommendations = ($reco_rows !== [] ? '<h3>' . self::e(__('Matrice impact / effort', 'rapport')) . '</h3>' . self::matrix((array) $q['matrix']) : '')
            . self::table(
                [__('Recommandation', 'rapport'), __('Priorité', 'rapport'), __('Effort', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Rapport', 'rapport')],
                $reco_rows,
                '',
                __('Aucune recommandation.', 'rapport'),
                ['widths' => ['28%', '12%', '9%', '14%', '14%', '23%']]
            );

        // 09. Plan d'action.
        $plan_rows = [];
        foreach ((array) $q['action_plan'] as $action) {
            $plan_rows[] = [
                self::e($action['action']),
                self::e($action['owner']),
                self::e(self::date($action['due'] ?? '')),
                self::e($action['status']),
                self::priorityBadge((string) $action['priority']),
                self::e($action['source']),
            ];
        }
        $plan = self::table(
            [__('Action', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Statut', 'rapport'), __('Priorité', 'rapport'), __('Origine', 'rapport')],
            $plan_rows,
            '',
            __('Aucune action en cours.', 'rapport'),
            ['widths' => ['26%', '14%', '13%', '12%', '12%', '23%']]
        );

        // 10. Décisions attendues du COMEX.
        $decisions = (array) ($q['comex_decisions'] ?? []);
        $comex     = ($decisions !== []
            ? '<ol class="rp-annex-list rp-decisions">' . implode('', array_map(static fn($d) => '<li>' . self::e($d) . '</li>', $decisions)) . '</ol>'
            : self::none(__('Aucune décision attendue.', 'rapport')))
            . (($q['next_meeting'] ?? '') !== '' ? self::cells([__('Prochain point', 'rapport') => self::e((string) $q['next_meeting'])]) : '');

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
                    'ok'    => self::badge('ok', __('Conforme', 'rapport')),
                    'warn'  => self::badge('watch', __('À surveiller', 'rapport')),
                    default => '<span class="rp-muted">—</span>',
                };
            }
            $rows[] = $row;
        }
        return self::table(array_merge([__('Site', 'rapport')], array_values($categories)), $rows, 'rp-small rp-health', null, ['row_header' => true]);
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

    /**
     * Page de garde : bandeau (logo, « Document confidentiel », type de rapport,
     * intitulé, client et site, référence), filet de couleur, puis contrat, ticket ou
     * visite, date et intervenant. Pleine page A4, à l'impression comme dans GLPI.
     *
     * @param array<string, mixed>                          $c
     * @param array{name: string, color: string, logo: string} $brand
     */
    private static function cover(array $c, array $brand): string
    {
        $s        = $c['snapshot'];
        $d        = $c['data'];
        $t        = is_array($s['ticket'] ?? null) ? $s['ticket'] : [];
        $contract = is_array($s['contract'] ?? null) ? $s['contract'] : [];
        $client   = ($s['client'] ?? '') !== '' ? EntityConfig::shortName((string) $s['client']) : '';
        $level    = Schema::label('levels', self::scalar($d['level'] ?? ''));
        $tech     = $level !== '' ? sprintf(__('Technicien %s', 'rapport'), $level) : __('Technicien', 'rapport');
        $author   = (string) ($s['author'] ?? '');
        $site     = '';
        $contract_card = [__('Contrat', 'rapport'), (string) ($contract['name'] ?? ''), (string) ($contract['num'] ?? '')];

        switch ($c['type']) {
            case Report::TYPE_CURATIF:
                $kicker = __('Rapport d\'intervention', 'rapport');
                $title  = __('Intervention curative', 'rapport');
                $kind   = (string) ($t['type_label'] ?? '') ?: __('Incident', 'rapport');
                $line   = sprintf(__('%1$s n° %2$s — %3$s', 'rapport'), $kind, $t['id'] ?? $c['tickets_id'], $c['name'] !== '' ? $c['name'] : (string) ($t['name'] ?? ''));
                $site   = (string) ($t['location'] ?? '');
                $cards  = [
                    $contract_card,
                    [__('Ticket', 'rapport'), '#' . ($t['id'] ?? $c['tickets_id']) . (($t['type_label'] ?? '') !== '' ? ' · ' . $t['type_label'] : ''), ''],
                    [__('Date d\'intervention', 'rapport'), self::date($c['date_begin']), ''],
                    [__('Intervenant', 'rapport'), $author, $tech],
                ];
                break;
            case Report::TYPE_PREVENTIF:
                $visit = '';
                if ((string) ($d['visit_number'] ?? '') !== '') {
                    $visit = (string) ($d['visits_planned'] ?? '') !== ''
                        ? sprintf(__('Visite n° %1$s sur %2$s', 'rapport'), $d['visit_number'], $d['visits_planned'])
                        : sprintf(__('Visite n° %s', 'rapport'), $d['visit_number']);
                }
                $technicians = trim(self::scalar($d['technicians'] ?? ''));
                $kicker = __('Rapport d\'intervention', 'rapport');
                $title  = __('Maintenance préventive', 'rapport');
                $line   = $visit !== '' ? $visit . ' — ' . $c['name'] : $c['name'];
                $cards  = [
                    $contract_card,
                    [__('Visite', 'rapport'), $visit, ''],
                    [__('Date d\'intervention', 'rapport'), self::date($c['date_begin']), ''],
                    [__('Intervenant', 'rapport'), $technicians !== '' ? $technicians : $author, $tech],
                ];
                break;
            default:
                $kicker = __('Rapport de service', 'rapport');
                $title  = __('Rapport trimestriel', 'rapport');
                $line   = $c['name'];
                $cards  = [
                    $contract_card,
                    [__('Période', 'rapport'), sprintf(__('du %1$s au %2$s', 'rapport'), self::date($c['date_begin']), self::date($c['date_end'])), ''],
                    [__('Rédigé par', 'rapport'), $author, ''],
                    [__('Validé par', 'rapport'), (string) ($s['validator'] ?? ''), ''],
                ];
        }
        $where = ($client !== '' ? sprintf(__('Client %s', 'rapport'), $client) : __('Tous les clients', 'rapport'))
            . ($site !== '' ? ' · ' . sprintf(__('Site %s', 'rapport'), $site) : '');
        $logo  = $brand['logo'] !== ''
            ? '<img src="' . self::e($brand['logo']) . '" alt="' . self::e($brand['name']) . '">'
            : '<span class="rp-cover-brand">' . self::e($brand['name']) . '</span>';

        $html = '<div class="rp-cover"><div class="rp-cover-band"><div class="rp-cover-panel"></div>'
            . '<div class="rp-cover-top"><div class="rp-cover-logo">' . $logo . '</div>'
            . '<div class="rp-cover-conf">' . self::e(__('Document confidentiel', 'rapport')) . '</div></div>'
            . '<div class="rp-cover-main"><div class="rp-cover-kicker">' . self::e($kicker) . '</div>'
            . '<h1>' . self::e($title) . '</h1>'
            . '<p class="rp-cover-sub">' . self::e($line) . '<br>' . self::e($where) . '</p>'
            . ((string) $c['reference'] !== ''
                ? '<div class="rp-cover-ref"><span class="rp-cover-ref-l">' . self::e(__('Réf.', 'rapport')) . '</span><span class="rp-mono">' . self::e($c['reference']) . '</span></div>'
                : '')
            . '</div></div><div class="rp-cover-bar"></div><div class="rp-cover-body"><div class="rp-cover-cards">';
        foreach ($cards as [$label, $value, $sub]) {
            $html .= '<div class="rp-cover-card"><div class="rp-l">' . self::e($label) . '</div>'
                . '<div class="rp-v">' . self::e($value !== '' ? $value : '—') . '</div>'
                . ($sub !== '' ? '<div class="rp-s">' . self::e($sub) . '</div>' : '') . '</div>';
        }
        return $html . '</div></div></div>';
    }

    /**
     * Signatures : intervenant (ou rédacteur), valideur (validation électronique),
     * client (« Lu et approuvé », signature et cachet).
     *
     * @param array<string, mixed> $c
     */
    private static function signatures(array $c): string
    {
        $s         = $c['snapshot'];
        $d         = $c['data'];
        $validated = !empty($c['date_validation']);
        $signed    = [];
        foreach ((array) ($c['signatures'] ?? []) as $row) {
            if (is_array($row)) {
                $signed[(string) $row['role']] = $row;
            }
        }
        $name   = trim(self::scalar($d['client_rep_name'] ?? ''));
        $role   = trim(self::scalar($d['client_rep_role'] ?? ''));
        $client = !empty($c['date_received'])
            ? sprintf(__('Réception confirmée le %s', 'rapport'), self::dateAt($c['date_received']))
            : __('Lu et approuvé', 'rapport');

        return '<section class="rp-sec rp-signatures">' . self::sectionHead(self::ICON_SIGN, __('Signatures', 'rapport'), 'sign')
            . '<div class="rp-sign-grid">'
            . self::signBlock(
                $c['type'] === Report::TYPE_TRIMESTRIEL ? __('Rédigé par', 'rapport') : __('Intervenant', 'rapport'),
                $signed[Signature::ROLE_AUTHOR] ?? null,
                (string) ($s['author'] ?? ''),
                !empty($c['date_submit']) ? sprintf(__('Soumis le %s', 'rapport'), self::dateAt($c['date_submit'])) : '',
                __('Signature', 'rapport')
            )
            . self::signBlock(
                __('Validé par', 'rapport'),
                $signed[Signature::ROLE_VALIDATOR] ?? null,
                (string) ($s['validator'] ?? ''),
                $validated ? sprintf(__('Validation électronique le %s', 'rapport'), self::dateAt($c['date_validation'])) : '',
                '',
                $validated ? '<div class="rp-sign-ok">' . self::ICON_CHECK . self::e(__('Validé', 'rapport')) . '</div>' : '',
                'rp-sign-valid'
            )
            . self::signBlock(
                __('Pour le client', 'rapport'),
                $signed[Signature::ROLE_CLIENT] ?? null,
                $name . ($name !== '' && $role !== '' ? ', ' : '') . $role,
                $client,
                __('Signature et cachet', 'rapport')
            )
            . '</div></section>';
    }

    /**
     * Bloc d'un signataire : tracé de la signature électronique et son état, ou, sans
     * signature électronique, nom, date et case à signer à la main.
     *
     * @param array<string, mixed>|null $sig ligne de Signature avec son état (`state`)
     */
    private static function signBlock(string $title, ?array $sig, string $name, string $detail, string $box, string $badge = '', string $class = ''): string
    {
        $html = '<div class="rp-sign' . ($class !== '' ? ' ' . $class : '') . '"><div class="rp-sign-t">' . self::e($title) . '</div>';
        if ($sig === null) {
            return $html . '<div class="rp-sign-n">' . self::e($name) . '</div><div class="rp-sign-d">' . self::e($detail) . '</div>'
                . ($box !== '' ? '<div class="rp-sign-box"></div><div class="rp-sign-c">' . self::e($box) . '</div>' : '')
                . $badge . '</div>';
        }
        $who = (string) $sig['name'] . ((string) $sig['function'] !== '' ? ', ' . $sig['function'] : '');
        $html .= '<div class="rp-sign-n">' . self::e($who) . '</div>'
            . '<div class="rp-sign-d">' . self::e(sprintf(__('Signé électroniquement le %s', 'rapport'), self::dateAt($sig['date_creation']))) . '</div>'
            . '<img class="rp-sign-img" src="' . self::e((string) $sig['image']) . '" alt="' . self::e(sprintf(__('Signature de %s', 'rapport'), $sig['name'])) . '">';
        if ($sig['decision'] === Signature::DECISION_RESERVATIONS) {
            $html .= '<div class="rp-sign-res"><strong>' . self::e(__('Avec réserves :', 'rapport')) . '</strong> ' . self::e((string) $sig['comment']) . '</div>';
        }
        $html .= match ($sig['state'] ?? '') {
            Signature::STATE_VALID    => '<div class="rp-sign-ok">' . self::ICON_CHECK . self::e(__('Signature vérifiée', 'rapport')) . '</div>',
            Signature::STATE_OUTDATED => '<div class="rp-sign-ko">' . self::e(__('Contenu modifié après la signature', 'rapport')) . '</div>',
            default                   => '<div class="rp-sign-ko">' . self::e(__('Signature altérée', 'rapport')) . '</div>',
        };
        return $html . '</div>';
    }

    /**
     * Certificat des signatures électroniques : qui a signé, quand, comment, et
     * l'empreinte du contenu signé. L'adresse IP n'est imprimée que pour le client
     * (les intervenants signent depuis leur compte GLPI).
     *
     * @param array<string, mixed> $c
     */
    private static function signatureCertificate(array $c): string
    {
        $roles = Signature::roles();
        $rows  = [];
        foreach ((array) ($c['signatures'] ?? []) as $sig) {
            if (!is_array($sig)) {
                continue;
            }
            $link   = $sig['method'] === Signature::METHOD_LINK;
            $rows[] = [
                self::e($roles[$sig['role']] ?? $sig['role']),
                self::e((string) $sig['name']) . ((string) $sig['email'] !== '' ? '<br><span class="rp-muted">' . self::e((string) $sig['email']) . '</span>' : ''),
                self::e(self::dateAt($sig['date_creation'])) . '<br><span class="rp-muted rp-mono">' . self::e((string) $sig['signed_utc']) . '</span>',
                self::e($link ? __('Lien personnel reçu par e-mail', 'rapport') : __('Compte GLPI authentifié', 'rapport'))
                    . ($sig['role'] === Signature::ROLE_CLIENT && (string) $sig['ip_address'] !== ''
                        ? '<br><span class="rp-muted">' . self::e(sprintf(__('IP %s', 'rapport'), $sig['ip_address'])) . '</span>'
                        : ''),
                self::e(match ($sig['state'] ?? '') {
                    Signature::STATE_VALID    => __('Vérifiée', 'rapport'),
                    Signature::STATE_OUTDATED => __('Contenu modifié', 'rapport'),
                    default                   => __('Altérée', 'rapport'),
                }),
            ];
        }
        if ($rows === []) {
            return '';
        }
        $current = (string) ($c['content_hash'] ?? '');
        $signed  = array_values(array_diff(array_unique(array_map(
            static fn($sig) => is_array($sig) ? (string) $sig['document_hash'] : '',
            (array) $c['signatures']
        )), [$current, '']));
        $note = $signed === []
            ? sprintf(__('Empreinte SHA-256 du contenu signé : %s. Chaque signature est liée à cette empreinte : toute modification du rapport après la signature est détectée.', 'rapport'), $current)
            : sprintf(__('Empreinte SHA-256 du contenu actuel : %1$s. Elle diffère de l\'empreinte signée (%2$s) : le rapport a été modifié après la signature.', 'rapport'), $current, implode(', ', $signed));
        return '<section class="rp-sec rp-certificate">' . self::sectionHead(self::ICON_SIGN, __('Certificat de signature électronique', 'rapport'), 'sign')
            . self::table([__('Rôle', 'rapport'), __('Signataire', 'rapport'), __('Date', 'rapport'), __('Moyen', 'rapport'), __('État', 'rapport')], $rows)
            . '<p class="rp-integrity">' . self::e($note) . '</p></section>';
    }

    /** @param array<string, mixed> $c */
    private static function annexes(array $c): string
    {
        $html  = '';
        $lines = array_values(array_filter(array_map('trim', explode("\n", self::scalar($c['data']['annexes'] ?? '')))));
        if ($lines !== []) {
            $html .= '<ol class="rp-annex-list">' . implode('', array_map(static fn($l) => '<li>' . self::e($l) . '</li>', $lines)) . '</ol>';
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
            ], $rows, 'rp-small', null, ['widths' => ['19%', '6%', '14%', '11%', '8%', '6%', '8%', '8%', '10%', '10%']]);
        }

        if ($html === '') {
            return '';
        }
        return '<section class="rp-sec rp-annexes">' . self::sectionHead(self::ICON_ANNEX, __('Annexes', 'rapport'), 'annex') . $html . '</section>';
    }

    /** Titre de section : pastille (numéro « 01 » ou icône, en HTML) et intitulé. */
    private static function sectionHead(string $badge, string $title, string $variant = ''): string
    {
        return '<div class="rp-sec-head"><span class="rp-num' . ($variant !== '' ? ' rp-num-' . $variant : '') . '">' . $badge . '</span>'
            . '<h2>' . self::e($title) . '</h2></div>';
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

    /** En-tête répété : marque, type de document et référence. @param array<string, mixed> $brand */
    private static function header(array $c, array $brand): string
    {
        return '<div class="rp-header"><div class="rp-header-brand">' . self::e($brand['name']) . '</div>'
            . '<div class="rp-header-doc">' . self::e($c['document_title'])
            . ((string) $c['reference'] !== '' ? ' · <span class="rp-mono">' . self::e($c['reference']) . '</span>' : '') . '</div></div>';
    }

    /**
     * Pied de feuille à l'écran (à l'impression : marge basse, pages réelles).
     *
     * @param array<string, mixed> $brand
     */
    private static function footer(array $brand, int $page, int $total): string
    {
        return '<div class="rp-footer"><span>' . self::e(self::footerText($brand)) . '</span>'
            . '<span>' . self::e(sprintf(__('Page %1$d / %2$d', 'rapport'), $page, $total)) . '</span></div>';
    }

    /** @param array<string, mixed> $brand */
    private static function footerText(array $brand): string
    {
        return $brand['name'] . ' · ' . __('Document confidentiel', 'rapport');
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
     * Grille de la maquette (3 colonnes « libellé / valeur ») : toutes les cases sont
     * affichées, « — » quand la valeur manque.
     *
     * @param array<string, string> $pairs valeurs déjà en HTML
     */
    private static function cells(array $pairs): string
    {
        $out = '';
        foreach ($pairs as $label => $value) {
            $out .= '<div><div class="rp-label">' . self::e((string) $label) . '</div><div class="rp-value">' . ($value !== '' ? $value : '—') . '</div></div>';
        }
        return '<div class="rp-grid">' . $out . '</div>';
    }

    /** Bloc de texte sur fond gris (« Symptômes signalés », « Analyse »…). $html : texte déjà en HTML. */
    private static function block(string $label, string $html): string
    {
        return '<div class="rp-block"><div class="rp-block-label">' . self::e($label) . '</div><div class="rp-text">'
            . ($html !== '' ? $html : '<span class="rp-muted">' . self::e(__('Non renseigné.', 'rapport')) . '</span>') . '</div></div>';
    }

    /** Texte saisi, en HTML (retours à la ligne conservés), chaîne vide s'il manque. */
    private static function text(mixed $value): string
    {
        $value = trim(self::scalar($value));
        return $value !== '' ? nl2br(self::e($value), false) : '';
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Lignes d'un tableau saisi.
     *
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data, string $key): array
    {
        return array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], 'is_array'));
    }

    /** Pastille colorée d'une valeur de liste (chaîne vide si non renseignée). */
    private static function stateBadge(string $list, mixed $value): string
    {
        $value = self::scalar($value);
        if ($value === '') {
            return '';
        }
        return self::badge(self::STATE_BADGES[$list][$value] ?? 'na', Schema::label($list, $value));
    }

    /** @param array<string, mixed> $s figé */
    private static function clientName(array $s): string
    {
        return ($s['client'] ?? '') !== '' ? EntityConfig::shortName((string) $s['client']) : __('Général (tous)', 'rapport');
    }

    /** « Nom<sép>numéro » du contrat. @param array<string, mixed> $s figé */
    private static function contractLabel(array $s, string $separator): string
    {
        $contract = is_array($s['contract'] ?? null) ? $s['contract'] : [];
        $num      = trim((string) ($contract['num'] ?? ''));
        return trim((string) ($contract['name'] ?? '')) . ($num !== '' ? $separator . $num : '');
    }

    /**
     * @param list<string>         $headers
     * @param list<list<string>>   $rows    cellules déjà en HTML
     * @param array<string, mixed> $opts    widths (largeur par colonne), right (colonnes alignées à droite),
     *                                      foot (ligne de total, en HTML), row_header (1re cellule en en-tête de ligne)
     */
    private static function table(array $headers, array $rows, string $class = '', ?string $empty = null, array $opts = []): string
    {
        if ($rows === []) {
            return self::none($empty);
        }
        $widths = (array) ($opts['widths'] ?? []);
        $right  = (array) ($opts['right'] ?? []);
        $align  = static fn(int $i): string => in_array($i, $right, true) ? ' class="rp-right"' : '';

        $html = '<table class="rp-table' . ($class !== '' ? ' ' . $class : '') . '"><thead><tr>';
        foreach (array_values($headers) as $i => $header) {
            $html .= '<th scope="col"' . $align($i) . (isset($widths[$i]) ? ' style="width:' . self::e($widths[$i]) . '"' : '') . '>' . self::e($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_values($row) as $i => $cell) {
                $html .= $i === 0 && !empty($opts['row_header'])
                    ? '<th scope="row"' . $align($i) . '>' . $cell . '</th>'
                    : '<td' . $align($i) . '>' . $cell . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
        if (isset($opts['foot']) && is_array($opts['foot'])) {
            $html .= '<tfoot><tr>';
            foreach (array_values($opts['foot']) as $i => $cell) {
                $html .= '<td' . $align($i) . '>' . $cell . '</td>';
            }
            $html .= '</tr></tfoot>';
        }
        return $html . '</table>';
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

    /** Carte d'indicateur : libellé, valeur, précision et pastille d'état ($badge, en HTML). */
    private static function kpi(string $label, string $value, string $sub = '', string $badge = ''): string
    {
        return '<div class="rp-kpi"><div class="rp-kpi-l">' . self::e($label) . '</div><div class="rp-kpi-v">' . self::e($value) . '</div>'
            . ($sub !== '' ? '<div class="rp-kpi-s">' . self::e($sub) . '</div>' : '')
            . ($badge !== '' ? '<div class="rp-kpi-b">' . $badge . '</div>' : '') . '</div>';
    }

    /** Pastille « Atteint / Proche de l'objectif / Non atteint » (vide sans valeur ou sans objectif). */
    private static function objective(?float $value, ?float $target, float $tolerance): string
    {
        return match (self::state($value, $target, $tolerance)) {
            'ok'    => self::badge('ok', __('Atteint', 'rapport')),
            'watch' => self::badge('watch', __('Proche de l\'objectif', 'rapport')),
            'ko'    => self::badge('ko', __('Non atteint', 'rapport')),
            default => '',
        };
    }

    /**
     * Tableau « Engagement / Objectif / Réalisé / Statut », comme le tableau SLA du curatif.
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $rows libellé, objectif, réalisé, statut (HTML)
     */
    private static function targetTable(array $rows): string
    {
        $cells = [];
        foreach ($rows as [$label, $target, $actual, $status]) {
            $cells[] = [self::e($label), self::e($target), self::e($actual), $status !== '' ? $status : '—'];
        }
        return self::table(
            [__('Engagement', 'rapport'), __('Objectif', 'rapport'), __('Réalisé', 'rapport'), __('Statut', 'rapport')],
            $cells,
            '',
            null,
            ['widths' => ['34%', '22%', '22%', '22%'], 'row_header' => true]
        );
    }

    /** Pastille de priorité : haute (rouge), moyenne (orange), basse (gris). */
    private static function priorityBadge(string $priority): string
    {
        if ($priority === '') {
            return '';
        }
        return self::badge(match ($priority) {
            'high'   => 'ko',
            'medium' => 'watch',
            default  => 'na',
        }, Schema::label('priorities', $priority));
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

    /** « 14/12/2026 à 08:28 » (signatures). */
    private static function dateAt(mixed $value): string
    {
        $time = !empty($value) ? strtotime((string) $value) : false;
        return $time !== false ? sprintf(__('%1$s à %2$s', 'rapport'), date('d/m/Y', $time), date('H:i', $time)) : '';
    }

    /** Minutes → « 0 h 30 », « 4 h 00 » (format des durées de la maquette). */
    private static function hm(int $minutes): string
    {
        $minutes = max(0, $minutes);
        return sprintf('%d h %02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Heures décimales → « 0 h 30 » ; « — » si inconnues. */
    private static function hours(mixed $hours): string
    {
        return is_numeric($hours) ? self::hm((int) round((float) $hours * 60)) : '—';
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

    /**
     * Variables de couleur : la couleur de l'ESN, ou l'orange de la maquette pour la
     * couleur institutionnelle par défaut.
     *
     * @param array{name: string, color: string, logo: string} $brand
     */
    private static function brandStyle(array $brand): string
    {
        $color = strtolower($brand['color']) === EntityConfig::DEFAULT_COLOR ? self::DESIGN_ACCENT : $brand['color'];
        return '--brand:' . $color . ';--brand-soft:' . self::tint($color, 0.88);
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

    /** Chaîne CSS entre guillemets (contenu des marges de page). */
    private static function cssString(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        return '"' . (preg_replace_callback('/[\\\\"<>&]/', static fn($m) => '\\' . dechex(ord($m[0])) . ' ', $value) ?? '') . '"';
    }

    /** Styles pour l'affichage dans GLPI (une fois par page). */
    private static function inlineCss(): string
    {
        if (self::$css_done) {
            return '';
        }
        self::$css_done = true;
        return '<style>' . self::fontCss() . self::css() . self::sheetCss() . '</style>';
    }

    /** Polices de la maquette, servies par le plugin (public/fonts, licence OFL). */
    private static function fontCss(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $base    = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/rapport/fonts/';
        $version = defined('PLUGIN_RAPPORT_VERSION') ? '?v=' . rawurlencode((string) PLUGIN_RAPPORT_VERSION) : '';
        $css     = '';
        foreach (
            [
                'Inter'          => ['inter-latin', '100 900'],
                'Space Grotesk'  => ['space-grotesk-latin', '300 700'],
                'JetBrains Mono' => ['jetbrains-mono-latin', '100 800'],
            ] as $family => [$file, $weights]
        ) {
            $css .= '@font-face{font-family:"' . $family . '";src:url("' . self::e($base . $file . '.woff2' . $version) . '") format("woff2");'
                . 'font-weight:' . $weights . ';font-style:normal;font-display:swap}';
        }
        return $css;
    }

    private static function css(): string
    {
        return <<<'CSS'
.rapport-doc{--brand:#EE7D22;--brand-soft:#fdf1e7;background:#fff;color:#1B2333;font-family:Inter,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;font-size:14px;line-height:normal;padding:24px;border-radius:8px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.rapport-doc *,.rp-cover *{box-sizing:border-box}
.rapport-doc.rp-compact{padding:12px 16px}
.rapport-doc h1,.rapport-doc h2,.rapport-doc h3{margin:0;color:#1B2333;line-height:1.25}
.rp-mono{font-family:"JetBrains Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:500}
.rapport-doc .rp-draft{border:2px dashed #A02A20;border-radius:8px;color:#A02A20;text-align:center;font-weight:700;text-transform:uppercase;letter-spacing:.06em;padding:6px;margin:0 0 22px}
.rapport-doc .rp-sec{margin:0 0 20px}
.rapport-doc .rp-sec>:last-child{margin-bottom:0}
.rapport-doc .rp-sec-head{display:flex;align-items:center;gap:12px;margin:0 0 14px;break-after:avoid;page-break-after:avoid}
.rapport-doc .rp-num{flex:none;width:28px;height:28px;border-radius:6px;background:#1B2333;color:#fff;font-family:"Space Grotesk",Inter,sans-serif;font-size:14px;font-weight:700;line-height:1;display:flex;align-items:center;justify-content:center}
.rapport-doc .rp-num-sign{background:var(--brand);color:#1B2333}
.rapport-doc .rp-num-annex{background:#F3F5F8;color:#1B2333}
.rapport-doc .rp-sec-head h2{font-family:"Space Grotesk",Inter,sans-serif;font-size:20px;font-weight:600;margin:0;padding:0;border:0}
.rapport-doc h3{font-size:12px;font-weight:600;color:#5B6474;text-transform:uppercase;letter-spacing:.08em;margin:18px 0 8px;break-after:avoid;page-break-after:avoid}
.rapport-doc h3 .rp-muted{text-transform:none;letter-spacing:0}
.rapport-doc .rp-sec-head+h3,.rapport-doc .rp-two>div>h3:first-child{margin-top:0}
.rapport-doc .rp-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px 24px;margin:0 0 14px}
.rapport-doc .rp-label{font-size:12px;color:#5B6474}
.rapport-doc .rp-value{font-size:14px;font-weight:600;margin-top:3px;word-break:break-word}
.rapport-doc .rp-block{background:#F7F8FA;border-radius:8px;padding:14px 16px;margin:0 0 14px;break-inside:avoid}
.rapport-doc .rp-block-label{font-size:12px;font-weight:600;color:#5B6474;text-transform:uppercase;letter-spacing:.08em;margin-bottom:6px}
.rapport-doc .rp-text{font-size:14px;line-height:1.6;word-break:break-word}
.rapport-doc table.rp-table{width:100%;border-collapse:separate;border-spacing:0;border:1px solid #E3E6EB;border-radius:8px;font-size:13px;margin:0 0 14px}
.rapport-doc .rp-table th,.rapport-doc .rp-table td{padding:9px 12px;border:0;border-bottom:1px solid #E3E6EB;color:#1B2333;text-align:left;vertical-align:top;overflow-wrap:break-word}
.rapport-doc .rp-table thead th{background:#F3F5F8;font-weight:600}
.rapport-doc .rp-table tbody th{background:#fff;font-weight:500}
.rapport-doc .rp-table>tbody>tr:last-child>*{border-bottom:0}
.rapport-doc .rp-table>tfoot td{background:#FDF1E7;border-top:1px solid #E3E6EB;border-bottom:0;font-weight:700}
.rapport-doc .rp-table .rp-right{text-align:right}
.rapport-doc .rp-table>thead>tr:first-child>:first-child{border-top-left-radius:7px}
.rapport-doc .rp-table>thead>tr:first-child>:last-child{border-top-right-radius:7px}
.rapport-doc .rp-table>tbody:last-child>tr:last-child>:first-child,.rapport-doc .rp-table>tfoot>tr:last-child>:first-child{border-bottom-left-radius:7px}
.rapport-doc .rp-table>tbody:last-child>tr:last-child>:last-child,.rapport-doc .rp-table>tfoot>tr:last-child>:last-child{border-bottom-right-radius:7px}
.rapport-doc .rp-table tr{break-inside:avoid;page-break-inside:avoid}
.rapport-doc .rp-table thead{display:table-header-group}
.rapport-doc table.rp-small{font-size:11px}
.rapport-doc table.rp-small th,.rapport-doc table.rp-small td{padding:6px 8px}
.rapport-doc table.rp-small .rp-badge{font-size:11px;padding:2px 8px}
.rapport-doc .rp-muted{color:#5B6474;font-weight:400}
.rapport-doc .rp-none{color:#5B6474;font-size:13px;margin:0 0 14px}
.rapport-doc .rp-note{color:#5B6474;font-size:12px;margin:0 0 14px}
.rapport-doc .rp-total{font-weight:600;margin:0 0 14px}
.rapport-doc .rp-badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;line-height:normal;white-space:nowrap}
.rapport-doc .rp-value .rp-badge{font-size:13px}
.rapport-doc .rp-ok{background:#E7F5EC;color:#146C3A}.rapport-doc .rp-watch{background:#FDF1E7;color:#8A4A12}.rapport-doc .rp-ko{background:#FCEBEA;color:#A02A20}.rapport-doc .rp-na{background:#F3F5F8;color:#5B6474}
.rapport-doc .rp-cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin:0 0 14px}
.rapport-doc .rp-card{border:1px solid #E3E6EB;border-radius:8px;padding:14px 16px;display:flex;flex-direction:column;gap:8px;break-inside:avoid}
.rapport-doc .rp-card-head{display:flex;justify-content:space-between;align-items:center;gap:8px}
.rapport-doc .rp-card-title{font-size:14px;font-weight:600}
.rapport-doc .rp-card-text{font-size:13px;line-height:1.6;color:#3A4354;word-break:break-word}
.rapport-doc .rp-kpis{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px 16px;margin:0 0 14px}
.rapport-doc .rp-kpi{border:1px solid #E3E6EB;border-radius:8px;padding:14px 16px;display:flex;flex-direction:column;gap:4px;break-inside:avoid}
.rapport-doc .rp-kpi-l,.rapport-doc .rp-kpi-s{font-size:12px;color:#5B6474}
.rapport-doc .rp-kpi-v{font-family:"Space Grotesk",Inter,sans-serif;font-size:22px;font-weight:700;color:#1B2333;line-height:1.25}
.rapport-doc .rp-kpi-b{margin-top:4px}
.rapport-doc .rp-two{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 24px;margin:0 0 14px}
.rapport-doc .rp-two>.rp-block{margin:0}
.rapport-doc .rp-block .rp-list,.rapport-doc .rp-block .rp-none{margin:0}
.rapport-doc .rp-block .rp-list{font-size:14px;line-height:1.6}
.rapport-doc .rp-annex-list.rp-decisions{margin:0 0 14px}
.rapport-doc .rp-list{margin:0 0 14px;padding-left:20px}
.rapport-doc .rp-annex-list{margin:0;padding-left:20px;font-size:14px;line-height:1.8}
.rapport-doc .rp-bar{flex:1;min-width:50px;height:10px;border-radius:5px;overflow:hidden;background:#F3F5F8}
.rapport-doc .rp-bar>span{display:block;height:100%;background:var(--brand)}
.rapport-doc .rp-barcell{display:flex;align-items:center;gap:8px}
.rapport-doc .rp-barcell>b{min-width:24px;text-align:right}
.rapport-doc table.rp-bars{width:100%;border-collapse:collapse;margin:0 0 14px;font-size:13px}
.rapport-doc .rp-bars td{padding:3px 4px}
.rapport-doc .rp-bars .rp-bars-l{width:45%}
.rapport-doc .rp-bars .rp-bars-v{width:36px;text-align:right;font-weight:600}
.rapport-doc table.rp-matrix td{height:56px;width:30%}
.rapport-doc .rp-matrix .rp-quick{background:#E7F5EC}
.rapport-doc .rp-matrix .rp-heavy{background:#FDF1E7}
.rapport-doc .rp-signatures{break-inside:avoid;page-break-inside:avoid}
.rapport-doc .rp-sign-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.rapport-doc .rp-sign{border:1px solid #E3E6EB;border-radius:8px;padding:14px 16px;display:flex;flex-direction:column;gap:4px}
.rapport-doc .rp-sign-valid{background:#F7F8FA}
.rapport-doc .rp-sign-t{font-size:12px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:#5B6474}
.rapport-doc .rp-sign-n{font-size:15px;font-weight:600;min-height:22px}
.rapport-doc .rp-sign-d{font-size:12px;color:#5B6474;min-height:18px}
.rapport-doc .rp-sign-box{height:84px;border-bottom:1px dashed #9AA2AF;margin-top:8px}
.rapport-doc .rp-sign-c{font-size:12px;color:#5B6474}
.rapport-doc .rp-sign-ok{margin-top:auto;display:inline-flex;align-self:flex-start;align-items:center;gap:6px;background:#E7F5EC;color:#146C3A;font-size:12px;font-weight:600;padding:4px 10px;border-radius:999px}
.rapport-doc .rp-sign-ko{margin-top:auto;display:inline-flex;align-self:flex-start;background:#FDECEA;color:#b3261e;font-size:12px;font-weight:600;padding:4px 10px;border-radius:999px}
.rapport-doc .rp-sign-img{display:block;width:100%;height:84px;object-fit:contain;object-position:left center;margin-top:8px;border-bottom:1px solid #E3E6EB}
.rapport-doc .rp-sign-res{font-size:12px;color:#a85a25;margin-top:4px;word-break:break-word}
.rapport-doc .rp-certificate{break-inside:avoid;page-break-inside:avoid}
.rapport-doc .rp-muted{color:#5B6474;font-size:11px}
.rapport-doc .rp-integrity{font-size:10px;color:#5B6474;word-break:break-all;margin:16px 0 0;border-top:1px solid #E3E6EB;padding-top:6px}
.rp-cover{background:#fff;color:#1B2333;font-family:Inter,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;display:flex;flex-direction:column;overflow:hidden;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.rp-cover-band{position:relative;display:flex;flex-direction:column;flex:none;height:620px;padding:48px 56px 56px;background:#1B2333}
.rp-cover-panel{position:absolute;top:0;right:0;bottom:0;width:260px;background:#222C40}
.rp-cover-top{position:relative;display:flex;justify-content:space-between;align-items:flex-start;gap:16px}
.rp-cover-logo{min-height:60px;display:flex;align-items:center}
.rp-cover-logo img{display:block;max-width:180px;max-height:60px;background:#fff;padding:6px 10px;border-radius:6px}
.rp-cover-brand{font-family:"Space Grotesk",Inter,sans-serif;font-size:28px;font-weight:700;color:#fff}
.rp-cover-conf{padding-top:22px;font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#fff;text-align:right}
.rp-cover-main{position:relative;margin-top:auto;max-width:520px}
.rp-cover-kicker{display:flex;align-items:center;gap:12px;margin-bottom:20px;font-size:13px;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:#F6A563}
.rp-cover-kicker:before{content:"";flex:none;width:32px;height:3px;background:var(--brand)}
.rp-cover h1{margin:0;font-family:"Space Grotesk",Inter,sans-serif;font-size:60px;line-height:1.02;font-weight:700;color:#fff;letter-spacing:-.02em;text-wrap:balance}
.rp-cover-sub{margin:20px 0 0;font-size:18px;line-height:1.5;color:#D5DAE3}
.rp-cover-ref{display:inline-flex;align-items:center;gap:10px;margin-top:32px;padding:10px 14px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.18);border-radius:6px}
.rp-cover-ref-l{font-size:12px;color:#C9CFDA;text-transform:uppercase;letter-spacing:.1em}
.rp-cover-ref .rp-mono{font-size:14px;color:#fff}
.rp-cover-bar{flex:none;height:8px;background:var(--brand)}
.rp-cover-body{flex:1;padding:40px 56px 0}
.rp-cover-cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));border:1px solid #E3E6EB;border-radius:8px;overflow:hidden}
.rp-cover-card{padding:18px 20px}
.rp-cover-card:nth-child(odd){border-right:1px solid #E3E6EB}
.rp-cover-card:nth-child(-n+2){border-bottom:1px solid #E3E6EB}
.rp-cover-card .rp-l{font-size:12px;color:#5B6474;margin-bottom:6px}
.rp-cover-card .rp-v{font-size:16px;font-weight:600;word-break:break-word}
.rp-cover-card .rp-s{font-size:12px;color:#5B6474;margin-top:2px}
@media screen and (max-width:900px){.rapport-doc.rp-compact .rp-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media screen and (max-width:600px){.rapport-doc.rp-compact .rp-grid,.rapport-doc.rp-compact .rp-cards,.rapport-doc.rp-compact .rp-two{grid-template-columns:1fr}}
CSS;
    }

    /**
     * Feuilles A4 (794 × 1123 px, marges de la maquette), dans GLPI comme dans la page
     * autonome : page de garde, puis feuilles avec en-tête en haut et pied en bas. À
     * l'impression, chaque feuille commence une page et le tableau répète l'en-tête si
     * elle déborde. Grilles resserrées seulement si la feuille elle-même rétrécit
     * (page autonome sur téléphone).
     */
    private static function sheetCss(): string
    {
        return <<<'CSS'
.rp-viewer{background:#EEF0F3;padding:24px;border-radius:8px;overflow-x:auto}
.rp-doc-root{width:794px;max-width:none;margin:0 auto;color:#1B2333;font-family:Inter,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;line-height:normal;container-type:inline-size}
.rp-doc-root>.rp-cover{width:794px;height:1123px;margin:0 0 24px;box-shadow:0 1px 3px rgba(0,0,0,.12)}
.rp-sheet{box-sizing:border-box;background:#fff;padding:36px 56px 28px;margin:0 0 24px;box-shadow:0 1px 3px rgba(0,0,0,.12);container-type:inline-size}
.rp-sheet:last-child{margin-bottom:0}
table.rp-page{width:100%;border-collapse:collapse;margin:0;background:none}
table.rp-page>*>tr>td{padding:0;border:0;background:none;vertical-align:top}
table.rp-page>thead>tr>td{padding-bottom:22px}
.rp-sheet .rapport-doc{padding:0;border-radius:0}
.rp-header{display:flex;justify-content:space-between;align-items:center;gap:12px;padding-bottom:12px;border-bottom:2px solid var(--brand);font-size:12px;color:#5B6474}
.rp-header-brand{font-family:"Space Grotesk",Inter,sans-serif;font-size:18px;font-weight:700;color:#1B2333}
.rp-header-doc{text-align:right}
.rp-header-doc .rp-mono{color:#1B2333}
.rp-footer{display:flex;justify-content:space-between;gap:12px;padding-top:12px;border-top:1px solid #E3E6EB;font-size:12px;color:#5B6474}
@media screen{
.rp-sheet{display:flex;flex-direction:column;min-height:1123px}
table.rp-page{display:flex;flex-direction:column;flex:1}
table.rp-page>thead,table.rp-page>tbody,table.rp-page>tfoot,table.rp-page>*>tr,table.rp-page>*>tr>td{display:block}
table.rp-page>tbody{flex:1;padding-bottom:16px}
}
@container (max-width:600px){.rapport-doc .rp-grid,.rapport-doc .rp-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.rapport-doc .rp-sign-grid{grid-template-columns:1fr}}
@container (max-width:440px){.rapport-doc .rp-grid,.rapport-doc .rp-kpis,.rapport-doc .rp-cards,.rapport-doc .rp-two,.rp-cover-cards{grid-template-columns:1fr}.rp-cover-card:nth-child(odd){border-right:0}.rp-cover-card:not(:last-child){border-bottom:1px solid #E3E6EB}.rp-cover-panel{display:none}}
@media print{
.rp-screen-only{display:none!important}
.rp-viewer{background:none;padding:0;overflow:visible}
.rp-doc-root{width:auto;margin:0}
.rp-doc-root>.rp-cover{width:210mm;height:296.5mm;margin:0;box-shadow:none;break-after:page;page-break-after:always}
.rp-sheet{padding:0;margin:0;box-shadow:none}
.rp-sheet+.rp-sheet{break-before:page;page-break-before:always}
}
CSS;
    }

    /**
     * Styles propres à la page autonome : format A4, page de garde sans marge ni pied,
     * pied dessiné dans la marge basse des pages suivantes, barre d'outils.
     *
     * @param array{name: string, color: string, logo: string} $brand
     */
    private static function pageCss(array $brand): string
    {
        $margin_box = 'font-family:Inter,"Segoe UI",Arial,sans-serif;font-size:9pt;color:#5B6474;vertical-align:top;padding-top:3mm;border-top:1px solid #E3E6EB';
        return '@page{size:A4;margin:9.5mm 14.8mm 14mm;'
            . '@bottom-left{content:' . self::cssString(self::footerText($brand)) . ';' . $margin_box . '}'
            . '@bottom-right{content:"Page " counter(page) " / " counter(pages);text-align:right;' . $margin_box . '}}'
            . '@page:first{margin:0;@bottom-left{content:none;border:0}@bottom-right{content:none;border:0}}'
            . <<<'CSS'
html,body{margin:0;padding:0}
body{background:#EEF0F3;color:#1B2333;font-family:Inter,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}
@media screen{.rp-doc-root{margin:24px auto}}
.rp-toolbar{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:center;background:#1B2333;color:#fff;padding:10px 16px;font-size:14px}
.rp-toolbar form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.rp-toolbar button,.rp-toolbar a.rp-btn{background:#EE7D22;color:#1B2333;font-weight:600;border:0;border-radius:6px;padding:8px 14px;font-size:14px;cursor:pointer;text-decoration:none}
.rp-toolbar a.rp-btn.rp-secondary{background:transparent;color:#fff;font-weight:400;border:1px solid #8a94a6}
.rp-toolbar input{padding:7px 8px;border-radius:6px;border:1px solid #ccd;min-width:14rem;max-width:100%}
.rp-toolbar .rp-done{color:#8ce99a;font-weight:600}
@media print{body{background:#fff}.no-print{display:none!important}}
@media screen and (max-width:820px){.rp-doc-root{width:100%;margin:0}.rp-doc-root>.rp-cover{width:100%;height:auto}.rp-doc-root>.rp-cover .rp-cover-band{height:auto;min-height:420px}.rp-sheet{padding:20px;min-height:0}}
CSS;
    }
}
