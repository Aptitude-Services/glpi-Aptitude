<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use DateTimeImmutable;
use GlpiPlugin\Rapport\Pptx\Chart;
use GlpiPlugin\Rapport\Pptx\Deck;
use GlpiPlugin\Rapport\Pptx\Slide;
use RuntimeException;

/**
 * Présentation COMEX (PowerPoint) d'un rapport trimestriel validé ou envoyé.
 *
 * Mise en page : celle du modèle templates/comex.pptx (charte Aptitude, 13,33 × 7,5 po).
 * Données : le contenu figé du trimestriel (snapshot « quarterly » calculé par Quarterly,
 * saisies du rédacteur). Rien n'est recalculé ici : la présentation reprend exactement
 * les chiffres du rapport validé.
 *
 *  1. Couverture                 7. Réalisations
 *  2. Synthèse                   8. Recommandations (matrice impact / effort)
 *  3. Tickets                    9. Feuille de route
 *  4. Engagements de service    10. Plan d'action (une diapositive par tranche de 7 actions)
 *  5. Incidents                 11. Décisions attendues du comité
 *  6. Préventif
 */
final class ComexDeck
{
    public const TEMPLATE = 'templates/comex.pptx';

    private const LAYOUT_COVER   = 'slideLayout3.xml';
    private const LAYOUT_CONTENT = 'slideLayout2.xml';

    // Couleurs du thème du modèle.
    private const GREEN  = 'accent3'; // 4D704C
    private const ORANGE = 'accent1'; // F58436
    private const BROWN  = 'accent2'; // A85A25
    private const RED    = 'accent6'; // B3261E
    private const GREY   = 'accent5'; // 5F5F66
    private const CREAM  = 'bg2';     // FAF7F4
    private const BORDER = 'E6E2DC';
    private const TRACK  = 'ECEEF0';

    private const ACTIONS_PER_SLIDE = 7;
    private const MONTHS_SHORT      = [1 => 'Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];
    private const HEALTH_LABELS     = [
        'backup'       => 'Sauvegardes',
        'updates'      => 'Correctifs',
        'security'     => 'Sécurité',
        'availability' => 'Disponibilité',
        'capacity'     => 'Capacité',
        'accounts'     => 'Comptes',
    ];

    private Deck $deck;

    /** @var array<string, mixed> contenu du rapport (Report::getContent()) */
    private array $c;

    /** @var array<string, mixed> indicateurs figés (snapshot « quarterly ») */
    private array $q;

    private int $quarter;
    private int $year;
    private string $company = 'Aptitude';
    private ?string $check  = null;

    /** @param array<string, mixed> $content Report::getContent() d'un trimestriel */
    public function __construct(array $content, ?string $template = null)
    {
        if (($content['type'] ?? '') !== Report::TYPE_TRIMESTRIEL) {
            throw new RuntimeException('La présentation COMEX se construit à partir d\'un rapport trimestriel.');
        }
        $this->c       = $content;
        $this->q       = is_array($content['snapshot']['quarterly'] ?? null) ? $content['snapshot']['quarterly'] : [];
        $begin         = (string) ($content['date_begin'] ?: ($this->q['period']['begin'] ?? 'now'));
        $this->year    = (int) date('Y', (int) strtotime($begin));
        $this->quarter = intdiv((int) date('n', (int) strtotime($begin)) - 1, 3) + 1;
        $this->deck    = new Deck($template ?? dirname(__DIR__) . '/' . self::TEMPLATE);

        if (preg_match('#<Company>([^<]+)</Company>#', (string) $this->deck->templatePart('docProps/app.xml'), $m)) {
            $this->company = html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }
    }

    public static function forReport(Report $report): self
    {
        return new self($report->getContent());
    }

    /** Nom du fichier proposé au téléchargement. */
    public function filename(): string
    {
        $reference = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($this->c['reference'] ?: 'trimestriel-' . $this->c['id']));
        return 'COMEX_' . $reference . '.pptx';
    }

    /** Construit la présentation et l'écrit dans $file. */
    public function build(string $file): void
    {
        // Pied de page de la disposition « CONTENU » : trimestre du rapport.
        $this->deck->replaceRegex(
            'ppt/slideLayouts/' . self::LAYOUT_CONTENT,
            '/Rapport trimestriel T\d \d{4}/u',
            sprintf('Rapport trimestriel %s', $this->quarterLabel())
        );
        $logo        = $this->deck->templateImage(1);
        $this->check = $this->deck->templateImage(7);

        $this->cover($logo);
        $this->summary();
        $this->tickets();
        $this->commitments();
        $this->incidents();
        $this->preventive();
        $this->achievements();
        $this->recommendations();
        $this->roadmap();
        $this->actionPlan();
        $this->decisions();

        $client = $this->clientName();
        $this->deck->save(
            $file,
            sprintf('Rapport trimestriel %s — %s', $this->quarterLabel(), $client),
            $this->company
        );
    }

    // ------------------------------------------------------------------
    // 1. Couverture
    // ------------------------------------------------------------------

    private function cover(?string $logo): void
    {
        $s        = new Slide(self::LAYOUT_COVER, 'Couverture');
        $snapshot = $this->c['snapshot'] ?? [];
        $contract = is_array($snapshot['contract'] ?? null) ? $snapshot['contract'] : [];

        $s->shape(8.60, 0, 4.73, 7.50, ['fill' => self::ORANGE, 'name' => 'Bloc période']);
        if ($logo !== null) {
            $s->picture($logo, 0.70, 0.60, 2.79, 0.65, $this->company);
        }
        $s->text(0.70, 2.30, 7.40, 0.40, __('RAPPORT TRIMESTRIEL · COMITÉ DE DIRECTION', 'rapport'), ['size' => 14, 'bold' => true, 'color' => self::BROWN, 'spc' => 200]);

        $title = trim((string) ($contract['name'] ?? '')) ?: (string) $this->c['name'];
        [$title, $size] = Slide::fit($title, 7.60, 1.00, 40, 26, true);
        $s->text(0.70, 2.80, 7.60, 1.00, $title, ['size' => $size, 'bold' => true, 'anchor' => 'ctr']);

        [$client, $size] = Slide::fit($this->clientName(), 7.60, 0.50, 24, 16);
        $s->text(0.70, 4.00, 7.60, 0.50, $client, ['size' => $size]);

        $period = sprintf(__('Période du %1$s au %2$s', 'rapport'), self::date($this->c['date_begin']), self::date($this->c['date_end']));
        $num    = trim((string) ($contract['num'] ?? ''));
        if ($num !== '') {
            $period .= ' · ' . sprintf(__('Contrat %s', 'rapport'), $num);
        }
        $s->text(0.70, 4.70, 7.60, 0.40, Slide::truncate($period, 7.60, 0.40, 14), ['size' => 14, 'color' => self::GREY]);

        $s->text(8.90, 2.20, 4.10, 1.70, 'T' . $this->quarter, ['size' => 96, 'bold' => true, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);
        $s->text(8.90, 3.90, 4.10, 0.90, (string) $this->year, ['size' => 48, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);

        $s->notes(__('Présentation du bilan du trimestre : activité, engagements de service, incidents, plan d\'action et décisions attendues.', 'rapport'));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 2. Synthèse
    // ------------------------------------------------------------------

    private function summary(): void
    {
        $s       = $this->content('Synthèse');
        $state   = $this->state();
        $titles  = [
            'none'  => __('Aucune intervention sur la période', 'rapport'),
            'late'  => __('Service assuré, des engagements à surveiller', 'rapport'),
            'watch' => __('Engagements tenus, avec des points d\'attention ciblés', 'rapport'),
            'ok'    => __('Engagements tenus, parc sain', 'rapport'),
        ];
        $dots    = ['none' => self::GREY, 'late' => self::RED, 'watch' => self::ORANGE, 'ok' => self::GREEN];
        $this->title($s, $titles[$state]);

        // Bandeau : appréciation générale (saisie du rédacteur ou proposée).
        $s->shape(0.60, 1.50, 12.13, 0.65, ['geom' => 'roundRect', 'fill' => self::CREAM, 'line' => self::BORDER, 'name' => 'Bandeau état général']);
        $s->shape(0.85, 1.70, 0.25, 0.25, ['geom' => 'ellipse', 'fill' => $dots[$state], 'line' => $dots[$state], 'name' => 'Voyant état']);
        [$text, $size] = Slide::fit((string) ($this->q['assessment'] ?? ''), 11.00, 0.60, 16, 11, true);
        $s->text(1.30, 1.50, 11.00, 0.65, $text, ['size' => $size, 'bold' => true, 'anchor' => 'ctr']);

        // Indicateurs.
        $t        = $this->tickets_();
        $targets  = $this->targets();
        $avail    = $this->availability();
        $ttr      = $this->rate('ttr');
        $prev     = $this->q['preventive'] ?? [];
        $planned  = (int) ($prev['planned'] ?? 0);
        $done     = (int) ($prev['done'] ?? 0);
        $open     = $t['total'] - $t['resolved'];
        $cards    = [
            [
                self::pct($avail, 2),
                $avail >= $targets['availability'] ? self::GREEN : self::BROWN,
                __('Disponibilité des services', 'rapport'),
                sprintf(__('Objectif %s', 'rapport'), self::pct($targets['availability'], 2)),
            ],
            [
                $t['total'] > 0 ? $t['resolved'] . ' / ' . $t['total'] : '0',
                'tx1',
                __('Tickets résolus', 'rapport'),
                $t['total'] === 0 ? __('Aucun ticket sur la période', 'rapport')
                    : ($open > 0 ? sprintf(_n('%d encore ouvert', '%d encore ouverts', $open, 'rapport'), $open) : __('Tous résolus', 'rapport')),
            ],
            [
                self::pct($ttr, 1),
                $ttr === null ? 'tx1' : ($ttr >= $targets['ontime'] ? self::GREEN : self::BROWN),
                __('Résolution dans les délais', 'rapport'),
                sprintf(__('Objectif %s', 'rapport'), self::pct($targets['ontime'], 1)),
            ],
            [
                $planned > 0 ? $done . ' / ' . $planned : (string) $done,
                $done < $planned ? self::BROWN : 'tx1',
                __('Visites préventives réalisées', 'rapport'),
                $planned === 0 && $done === 0 ? __('Aucune visite prévue', 'rapport')
                    : ($done < $planned ? sprintf(_n('%d non réalisée', '%d non réalisées', $planned - $done, 'rapport'), $planned - $done) : __('Toutes réalisées', 'rapport')),
            ],
        ];
        foreach ($cards as $i => [$value, $color, $label, $sub]) {
            $x = 0.60 + $i * 3.08;
            $this->card($s, $x, 2.40, 2.90, 1.75, 'Carte indicateur ' . ($i + 1));
            $s->text($x + 0.20, 2.50, 2.50, 0.80, $value, ['size' => 32, 'bold' => true, 'color' => $color, 'anchor' => 'ctr']);
            $s->text($x + 0.20, 3.30, 2.50, 0.50, Slide::truncate($label, 2.50, 0.50, 12, true), ['size' => 12, 'bold' => true]);
            $s->text($x + 0.20, 3.78, 2.50, 0.30, Slide::truncate($sub, 2.50, 0.30, 11), ['size' => 11, 'color' => self::GREY]);
        }

        // Faits marquants et points d'attention.
        foreach (
            [
                [0.60, __('Faits marquants', 'rapport'), (array) ($this->q['highlights'] ?? []), __('Aucun fait marquant sur la période.', 'rapport')],
                [6.76, __('Points d\'attention', 'rapport'), Builder::withTicketReferences((array) ($this->q['attention'] ?? [])), __('Aucun point d\'attention.', 'rapport')],
            ] as [$x, $heading, $items, $empty]
        ) {
            $this->card($s, $x, 4.40, 5.97, 2.40, 'Carte ' . $heading);
            $s->text($x + 0.25, 4.50, 5.40, 0.40, $heading, ['size' => 15, 'bold' => true]);
            $this->bullets($s, $x + 0.25, 4.95, 5.50, 1.80, array_map('strval', $items), 13, 11, 6, $empty);
        }

        $s->notes(implode("\n", array_filter([
            (string) ($this->q['assessment'] ?? ''),
            sprintf(
                __('Objectifs du contrat : disponibilité %1$s, traitement dans les délais %2$s.', 'rapport'),
                self::pct($targets['availability'], 2),
                self::pct($targets['ontime'], 1)
            ),
        ])));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 3. Tickets
    // ------------------------------------------------------------------

    private function tickets(): void
    {
        $s = $this->content('Tickets');
        $t = $this->tickets_();
        $this->title($s, $t['total'] > 0
            ? sprintf(
                _n('%1$d ticket traité ce trimestre, %2$d %% résolu', '%1$d tickets traités ce trimestre, %2$d %% résolus', $t['total'], 'rapport'),
                $t['total'],
                (int) round(100 * $t['resolved'] / $t['total'])
            )
            : __('Aucun ticket ce trimestre', 'rapport'));

        // Ouverts / résolus par mois.
        $this->card($s, 0.60, 1.50, 6.50, 5.30, 'Carte tickets par mois');
        $s->text(0.85, 1.62, 6.00, 0.40, __('Tickets ouverts et résolus par mois', 'rapport'), ['size' => 15, 'bold' => true]);
        $months = $this->months();
        if ($t['total'] > 0 && $months !== []) {
            $byMonth = (array) ($this->q['tickets']['by_month'] ?? []);
            $chart   = Chart::bar(array_values($months), [
                ['name' => __('Ouverts', 'rapport'), 'color' => 'F58436', 'values' => array_map(static fn($ym) => (int) ($byMonth[$ym]['opened'] ?? 0), array_keys($months))],
                ['name' => __('Résolus', 'rapport'), 'color' => '4D704C', 'values' => array_map(static fn($ym) => (int) ($byMonth[$ym]['resolved'] ?? 0), array_keys($months))],
            ]);
            $s->chart($this->deck->addChart($chart), 0.80, 2.10, 6.10, 4.55, 'Tickets par mois');
        } else {
            $this->empty($s, 0.85, 3.80, 6.00, __('Aucun ticket sur la période.', 'rapport'));
        }

        // Statut.
        $this->card($s, 7.30, 1.50, 5.43, 3.30, 'Carte statut des tickets');
        $s->text(7.55, 1.62, 5.00, 0.40, __('Statut des tickets', 'rapport'), ['size' => 15, 'bold' => true]);
        $statuses = array_filter([
            __('Résolus', 'rapport')           => [$t['resolved'], '4D704C'],
            __('Nouveaux', 'rapport')          => [$t['new'], 'A85A25'],
            __('En cours', 'rapport')          => [$t['in_progress'], 'F58436'],
            __('Attente client', 'rapport')    => [$t['waiting_client'], '0C848C'],
            __('Attente prérequis', 'rapport') => [$t['waiting_prereq'], '5F5F66'],
        ], static fn($v) => $v[0] > 0);
        if ($statuses !== []) {
            $chart = Chart::doughnut(array_keys($statuses), array_column(array_values($statuses), 0), array_column(array_values($statuses), 1), __('Statut', 'rapport'));
            $s->chart($this->deck->addChart($chart), 7.40, 2.00, 5.20, 2.70, 'Statut des tickets');
        } else {
            $this->empty($s, 7.55, 2.90, 5.00, __('Aucun ticket sur la période.', 'rapport'));
        }

        // Résolus / ouverts par priorité (de la plus critique à la plus basse).
        $this->card($s, 7.30, 5.00, 5.43, 1.80, 'Carte priorités');
        $s->text(7.55, 5.08, 5.00, 0.35, __('Résolus / ouverts par priorité', 'rapport'), ['size' => 13, 'bold' => true]);
        $priorities = (array) ($this->q['by_priority'] ?? []);
        usort($priorities, static fn($a, $b) => (int) $b['priority'] <=> (int) $a['priority']);
        $n = count($priorities);
        if ($n === 0) {
            $this->empty($s, 7.55, 5.60, 5.00, __('Aucun ticket sur la période.', 'rapport'));
        }
        $w      = $n > 0 ? min(1.20, (5.04 - ($n - 1) * 0.08) / $n) : 0;
        $values = array_map(static fn($p) => isset($p['resolved']) ? (int) $p['resolved'] . ' / ' . (int) $p['count'] : (string) (int) $p['count'], $priorities);
        $size   = 22;
        foreach ($values as $value) {
            $size = min($size, Slide::fit($value, $w, 0.55, 22, 12, true)[1]);
        }
        foreach ($priorities as $i => $p) {
            $x     = 7.55 + $i * ($w + 0.08);
            $value = $values[$i];
            $late  = (int) ($p['ttr_ok'] ?? 0) < (int) ($p['ttr_total'] ?? 0);
            $s->text($x, 5.50, $w, 0.55, $value, ['size' => $size, 'bold' => true, 'color' => $late ? self::BROWN : 'tx1']);
            $s->text($x, 6.05, $w, 0.60, Slide::truncate((string) $p['label'], $w, 0.60, 11), ['size' => 11, 'color' => self::GREY]);
        }

        $open = $t['total'] - $t['resolved'];
        $s->notes($t['total'] === 0 ? __('Aucun ticket sur la période.', 'rapport') : sprintf(
            __('%1$d tickets résolus sur %2$d. Restants : %3$d nouveau(x), %4$d en cours, %5$d en attente du client, %6$d en attente de prérequis.', 'rapport'),
            $t['resolved'],
            $t['total'],
            $t['new'],
            $t['in_progress'],
            $t['waiting_client'],
            $t['waiting_prereq']
        ) . ($open === 0 ? ' ' . __('Tous les tickets sont résolus.', 'rapport') : ''));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 4. Engagements de service
    // ------------------------------------------------------------------

    private function commitments(): void
    {
        $s       = $this->content('Engagements');
        $targets = $this->targets();
        $rows    = [
            ['tto', __('Prise en charge dans les délais', 'rapport'), $this->rate('tto'), $targets['ontime'], 1, __('le délai de prise en charge', 'rapport')],
            ['ttr', __('Résolution dans les délais', 'rapport'), $this->rate('ttr'), $targets['ontime'], 1, __('le délai de résolution', 'rapport')],
            ['availability', __('Disponibilité des services', 'rapport'), $this->availability(), $targets['availability'], 2, __('la disponibilité', 'rapport')],
        ];

        $missed   = array_values(array_map(static fn($r) => $r[5], array_filter($rows, static fn($r) => $r[2] !== null && $r[2] < $r[3])));
        $measured = count(array_filter($rows, static fn($r) => $r[2] !== null));
        $title    = match (true) {
            $measured === 0     => __('Engagements de service', 'rapport'),
            $missed === []      => __('Les engagements de service sont tenus', 'rapport'),
            count($missed) === 1 => sprintf(__('Les engagements sont tenus, sauf %s', 'rapport'), $missed[0]),
            default             => sprintf(__('Engagements à surveiller : %s sous l\'objectif', 'rapport'), self::join(array_map(static fn($m) => preg_replace('/^(le|la) /u', '', $m), $missed))),
        };
        $this->title($s, $title);

        $this->card($s, 0.60, 1.50, 6.50, 5.30, 'Carte engagements');
        $s->text(0.85, 1.62, 6.00, 0.40, __('Résultats par rapport aux objectifs du contrat', 'rapport'), ['size' => 15, 'bold' => true]);
        foreach ($rows as $i => [$key, $label, $value, $target, $decimals]) {
            $y     = 2.25 + $i * 1.50;
            $met   = $value !== null && $value >= $target;
            $color = $value === null ? self::GREY : ($met ? self::GREEN : self::RED);
            $s->text(0.85, $y, 4.20, 0.35, $label, ['size' => 14, 'bold' => true]);
            $s->text(5.05, $y, 1.50, 0.35, self::pct($value, $decimals), ['size' => 18, 'bold' => true, 'color' => $color, 'align' => 'r']);
            $s->shape(0.85, $y + 0.50, 5.70, 0.26, ['geom' => 'roundRect', 'radius' => 0.13, 'fill' => self::TRACK, 'name' => 'Piste ' . ($i + 1)]);
            if ($value !== null) {
                $s->shape(0.85, $y + 0.50, max(0.26, 5.70 * self::gauge($value, $target)), 0.26, ['geom' => 'roundRect', 'radius' => 0.13, 'fill' => $color, 'name' => 'Valeur ' . ($i + 1)]);
            }
            $s->shape(0.85 + 5.70 * self::gauge($target, $target) - 0.015, $y + 0.40, 0.03, 0.46, ['fill' => 'tx1', 'name' => 'Objectif ' . ($i + 1)]);
            $s->text(0.85, $y + 0.90, 3.00, 0.30, sprintf(__('Objectif %s', 'rapport'), self::pct($target, $decimals)), ['size' => 11, 'color' => self::GREY]);
            $s->text(3.85, $y + 0.90, 2.70, 0.30, $value === null ? __('Pas de mesure', 'rapport') : ($met ? __('Objectif atteint', 'rapport') : __('Sous l\'objectif', 'rapport')), ['size' => 11, 'bold' => true, 'color' => $color, 'align' => 'r']);
        }

        // Disponibilité mensuelle.
        $this->card($s, 7.30, 1.50, 5.43, 3.20, 'Carte disponibilité');
        $s->text(7.55, 1.62, 5.00, 0.40, __('Disponibilité mensuelle', 'rapport'), ['size' => 15, 'bold' => true]);
        $months  = $this->months();
        $byMonth = (array) ($this->q['availability']['by_month'] ?? []);
        if ($months !== []) {
            $values = array_map(static fn($ym) => (float) ($byMonth[$ym] ?? 100), array_keys($months));
            $labels = [];
            foreach (array_values($months) as $i => $month) {
                $labels[] = $month . "\n" . self::pct($values[$i], 2);
            }
            $low   = min([...$values, $targets['availability']]);
            $min   = floor(($low - max(0.1, (100 - $low) * 0.5)) * 10) / 10;
            $max   = 100 + max(0.1, round((100 - $min) * 0.15, 1));
            $chart = Chart::line($labels, [
                ['name' => __('Disponibilité', 'rapport'), 'color' => 'F58436', 'values' => $values],
                ['name' => __('Objectif', 'rapport'), 'color' => '111111', 'values' => array_fill(0, count($values), $targets['availability'])],
            ], $min, $max, $max - $min < 5 ? '0.0' : '0');
            $s->chart($this->deck->addChart($chart), 7.40, 2.05, 5.20, 2.55, 'Disponibilité mensuelle');
        }

        // Dépassements.
        $this->card($s, 7.30, 4.90, 5.43, 1.90, 'Carte dépassements');
        $s->text(7.55, 5.00, 5.00, 0.35, __('Dépassements du trimestre', 'rapport'), ['size' => 14, 'bold' => true]);
        $overruns = array_map([self::class, 'overrun'], (array) ($this->q['overruns'] ?? []));
        $this->bullets($s, 7.55, 5.40, 5.00, 1.35, $overruns, 12, 10, 4, __('Aucun dépassement de délai sur le trimestre.', 'rapport'));

        $notes = [];
        foreach ($months as $ym => $month) {
            $notes[] = $month . ' : ' . self::pct((float) ($byMonth[$ym] ?? 100), 2);
        }
        $s->notes(($notes !== [] ? __('Disponibilité par mois', 'rapport') . ' — ' . implode(' ; ', $notes) . "\n" : '')
            . ($overruns !== [] ? implode("\n", $overruns) : __('Aucun dépassement de délai.', 'rapport'))
            . (!empty($this->q['availability']['manual']) ? "\n" . __('Disponibilité globale saisie par le rédacteur.', 'rapport') : ''));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 5. Incidents
    // ------------------------------------------------------------------

    private function incidents(): void
    {
        $s          = $this->content('Incidents');
        $categories = self::counts($this->q['categories'] ?? []);
        $causes     = self::counts($this->q['causes'] ?? []);
        $byCategory = $categories !== [] && array_keys($categories) !== [__('Non catégorisé', 'rapport')];
        $ranking    = $byCategory ? $categories : $causes;

        $top = array_slice(array_keys($ranking), 0, 2);
        $this->title($s, $top === []
            ? __('Analyse des incidents', 'rapport')
            : sprintf(
                __('Incidents : %s en tête', 'rapport'),
                count($top) === 2 && (str_contains($top[0], ' et ') || str_contains($top[1], ' et '))
                    ? self::lower($top[0]) . ', ' . __('puis', 'rapport') . ' ' . self::lower($top[1])
                    : self::join(array_map([self::class, 'lower'], $top))
            ));

        foreach (
            [
                [0.60, $byCategory ? __('Tickets par catégorie', 'rapport') : __('Tickets par cause', 'rapport'), array_slice($ranking, 0, 6, true), 'F58436', __('Aucun ticket sur la période.', 'rapport')],
                [6.76, __('Équipements les plus concernés', 'rapport'), array_slice(self::counts($this->q['equipments'] ?? []), 0, 5, true), 'A85A25', __('Aucun équipement renseigné.', 'rapport')],
            ] as [$x, $heading, $data, $color, $empty]
        ) {
            $this->card($s, $x, 1.50, 5.97, 3.40, 'Carte ' . $heading);
            $s->text($x + 0.25, 1.60, 5.40, 0.40, $heading, ['size' => 15, 'bold' => true]);
            if ($data === []) {
                $this->empty($s, $x + 0.25, 3.00, 5.40, $empty);
                continue;
            }
            $labels = array_map(static fn($l) => mb_strlen((string) $l) > 42 ? mb_substr((string) $l, 0, 41) . '…' : (string) $l, array_keys($data));
            $chart  = Chart::bar($labels, [['name' => $heading, 'color' => $color, 'values' => array_values($data)]], true, false);
            $s->chart($this->deck->addChart($chart), $x + 0.10, 2.00, 5.75, 2.80, $heading);
        }

        // Incidents récurrents (même cause sur 2 tickets ou plus).
        $s->text(0.60, 5.05, 6.00, 0.35, __('Incidents récurrents', 'rapport'), ['size' => 14, 'bold' => true]);
        $recurrent = (array) ($this->q['recurrent'] ?? []);
        usort($recurrent, static fn($a, $b) => (int) $b['count'] <=> (int) $a['count']);
        if ($recurrent === []) {
            $s->text(0.60, 5.50, 12.13, 0.40, __('Aucun incident récurrent sur la période.', 'rapport'), ['size' => 12, 'color' => self::GREY]);
        }
        foreach (array_slice($recurrent, 0, 3) as $i => $r) {
            $x = 0.60 + $i * 4.10;
            $this->card($s, $x, 5.45, 3.93, 1.40, 'Carte récurrence ' . ($i + 1), self::CREAM);
            [$name, $size] = Slide::fit((string) $r['cause'], 2.85, 0.60, 12, 10, true);
            $s->text($x + 0.20, 5.52, 2.85, 0.60, $name, ['size' => $size, 'bold' => true]);
            $s->text($x + 3.00, 5.52, 0.80, 0.30, sprintf(__('%d fois', 'rapport'), (int) $r['count']), ['size' => 12, 'bold' => true, 'color' => self::BROWN, 'align' => 'r']);
            $refs = sprintf(__('Rapports : %s', 'rapport'), implode(', ', array_map('strval', (array) ($r['tickets'] ?? []))));
            $s->text($x + 0.20, 6.15, 3.55, 0.65, Slide::truncate($refs, 3.55, 0.65, 10), ['size' => 10, 'color' => self::GREY]);
        }

        $parts = [];
        foreach (array_slice($causes, 0, 5, true) as $cause => $count) {
            $parts[] = $cause . ' (' . $count . ')';
        }
        $s->notes($parts !== [] ? __('Causes des incidents', 'rapport') . ' : ' . implode(', ', $parts) . '.' : __('Aucune cause renseignée.', 'rapport'));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 6. Préventif
    // ------------------------------------------------------------------

    private function preventive(): void
    {
        $s       = $this->content('Préventif');
        $p       = $this->q['preventive'] ?? [];
        $planned = (int) ($p['planned'] ?? 0);
        $done    = (int) ($p['done'] ?? 0);
        $checks  = (int) ($p['controls'] ?? 0);
        $ok      = (int) ($p['compliant'] ?? 0);
        $anom    = (int) ($p['anomalies'] ?? 0);
        $ko      = count((array) ($this->q['nonconform'] ?? []));

        $this->title($s, match (true) {
            $checks > 0 => sprintf(__('Préventif : %1$d contrôles conformes sur %2$d', 'rapport'), $ok, $checks),
            $done > 0   => sprintf(_n('Préventif : %d visite, aucun contrôle saisi', 'Préventif : %d visites, aucun contrôle saisi', $done, 'rapport'), $done),
            default     => __('Préventif : aucune visite sur la période', 'rapport'),
        });

        foreach (
            [
                [$planned > 0 ? $done . ' / ' . $planned : (string) $done, $done < $planned ? self::BROWN : 'tx1', __('Visites réalisées', 'rapport')],
                [(string) $checks, 'tx1', __('Contrôles effectués', 'rapport')],
                [(string) $anom, $anom > 0 ? self::BROWN : 'tx1', __('Anomalies relevées', 'rapport')],
                [(string) $ko, $ko > 0 ? self::RED : 'tx1', __('Non-conformités', 'rapport')],
            ] as $i => [$value, $color, $label]
        ) {
            $x = 0.60 + $i * 3.08;
            $this->card($s, $x, 1.50, 2.90, 1.15, 'Carte préventif ' . ($i + 1));
            $s->text($x + 0.20, 1.55, 2.50, 0.65, $value, ['size' => 28, 'bold' => true, 'color' => $color, 'anchor' => 'ctr']);
            $s->text($x + 0.20, 2.20, 2.50, 0.35, $label, ['size' => 12]);
        }

        // Santé du parc par site.
        $this->card($s, 0.60, 2.90, 12.13, 3.90, 'Carte santé du parc');
        $s->text(0.85, 3.00, 6.00, 0.40, __('Santé du parc par site', 'rapport'), ['size' => 15, 'bold' => true]);
        $health = (array) ($p['health'] ?? []);
        $notes  = [];
        if ($health === []) {
            $this->empty($s, 0.85, 4.40, 11.50, __('Aucun contrôle préventif sur la période.', 'rapport'));
        } else {
            $columns = array_keys(self::HEALTH_LABELS);
            foreach ($columns as $j => $category) {
                $s->text(4.00 + $j * 1.45, 3.50, 1.40, 0.40, __(self::HEALTH_LABELS[$category], 'rapport'), ['size' => 12, 'bold' => true, 'align' => 'ctr', 'anchor' => 'ctr']);
            }
            $sites = array_slice($health, 0, 4, true);
            $rowH  = min(0.85, 2.45 / count($sites));
            $cellH = min(0.60, $rowH - 0.10);
            $i     = 0;
            foreach ($sites as $site => $states) {
                $y = 4.00 + $i++ * $rowH;
                [$label, $size] = Slide::fit((string) $site, 3.00, $rowH, 14, 10, true);
                $s->text(0.85, $y, 3.00, $rowH, $label, ['size' => $size, 'bold' => true, 'anchor' => 'ctr']);
                foreach ($columns as $j => $category) {
                    [$fill, $color, $text] = match ($states[$category] ?? 'na') {
                        'ok'    => ['E8F1E7', '4D704C', __('OK', 'rapport')],
                        'warn'  => ['FDEEE0', 'A85A25', __('Attention', 'rapport')],
                        default => [self::TRACK, '555B61', __('N/A', 'rapport')],
                    };
                    $x  = 4.05 + $j * 1.45;
                    $cy = $y + ($rowH - $cellH) / 2;
                    $s->shape($x, $cy, 1.30, $cellH, ['geom' => 'roundRect', 'fill' => $fill, 'name' => 'Cellule ' . $site . ' ' . $category]);
                    $s->text($x, $cy, 1.30, $cellH, $text, ['size' => 12, 'bold' => true, 'color' => $color, 'align' => 'ctr', 'anchor' => 'ctr']);
                }
            }
            if (count($health) > 4) {
                $notes[] = sprintf(__('+ %d autre(s) site(s) : détail dans le rapport trimestriel.', 'rapport'), count($health) - 4);
            }
        }
        if ($done < $planned) {
            array_unshift($notes, sprintf(_n('%d visite prévue non réalisée sur la période.', '%d visites prévues non réalisées sur la période.', $planned - $done, 'rapport'), $planned - $done));
        }
        if ($notes !== []) {
            $s->text(0.85, 6.48, 11.50, 0.30, Slide::truncate(implode(' ', $notes), 11.50, 0.30, 11), ['size' => 11, 'color' => self::GREY]);
        }

        $s->notes(sprintf(
            __('%1$d visite(s) réalisée(s) sur %2$d prévue(s). %3$d contrôle(s), dont %4$d conforme(s), %5$d anomalie(s) relevée(s) et %6$d non-conformité(s).', 'rapport'),
            $done,
            $planned,
            $checks,
            $ok,
            $anom,
            $ko
        ));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 7. Réalisations
    // ------------------------------------------------------------------

    private function achievements(): void
    {
        $s        = $this->content('Réalisations');
        $t        = $this->tickets_();
        $counters = $this->q['done_counters'] ?? [];
        $this->title($s, __('Ce que nous avons réalisé ce trimestre', 'rapport'));

        $fixes      = (int) ($counters['fixes'] ?? 0);
        $operations = (int) ($counters['operations'] ?? 0);
        $controls   = (int) ($this->q['preventive']['controls'] ?? 0);
        foreach (
            [
                [$t['resolved'], _n('ticket résolu', 'tickets résolus', $t['resolved'], 'rapport')],
                [$fixes, _n('correction définitive appliquée', 'corrections définitives appliquées', $fixes, 'rapport')],
                [$operations, _n('opération préventive réalisée', 'opérations préventives réalisées', $operations, 'rapport')],
                [$controls, _n('contrôle préventif effectué', 'contrôles préventifs effectués', $controls, 'rapport')],
            ] as $i => [$value, $label]
        ) {
            $x = 0.60 + $i * 3.08;
            $this->card($s, $x, 1.50, 2.90, 1.90, 'Carte réalisation ' . ($i + 1), self::CREAM);
            $s->text($x + 0.25, 1.60, 2.40, 0.95, (string) $value, ['size' => 48, 'bold' => true, 'color' => self::BROWN, 'anchor' => 'ctr']);
            $s->text($x + 0.25, 2.60, 2.45, 0.70, $label, ['size' => 13]);
        }

        $actions = array_values(array_filter(array_map(static fn($a) => trim((string) ($a['action'] ?? '')), (array) ($this->q['done_actions'] ?? []))));
        if ($actions === []) {
            $s->text(0.60, 3.85, 12.13, 0.40, __('Aucune action réalisée enregistrée sur la période.', 'rapport'), ['size' => 13, 'color' => self::GREY]);
        }
        $shown = count($actions) > 5 ? array_merge(array_slice($actions, 0, 4), [sprintf(__('+ %d autres réalisations : détail dans le rapport trimestriel.', 'rapport'), count($actions) - 4)]) : $actions;
        foreach ($shown as $i => $action) {
            $y = 3.75 + $i * 0.60;
            $s->shape(0.60, $y + 0.05, 0.40, 0.40, ['geom' => 'ellipse', 'fill' => self::GREEN, 'name' => 'Pastille ' . ($i + 1)]);
            if ($this->check !== null) {
                $s->picture($this->check, 0.70, $y + 0.15, 0.20, 0.20, __('Réalisé', 'rapport'));
            }
            [$text, $size] = Slide::fit($action, 11.40, 0.50, 15, 11);
            $s->text(1.25, $y, 11.40, 0.50, $text, ['size' => $size, 'anchor' => 'ctr']);
        }

        $s->notes(sprintf(
            __('%1$d action(s) réalisée(s) sur la période : %2$d correction(s) définitive(s) et %3$d opération(s) préventive(s).', 'rapport'),
            count($actions),
            $fixes,
            $operations
        ));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 8. Recommandations
    // ------------------------------------------------------------------

    private function recommendations(): void
    {
        $s     = $this->content('Recommandations');
        $levels = ['high', 'medium', 'low'];
        $recos  = [];
        foreach ((array) ($this->q['recommendations'] ?? []) as $r) {
            if (trim((string) ($r['recommendation'] ?? '')) === '') {
                continue;
            }
            $recos[] = [
                'recommendation' => trim((string) $r['recommendation']),
                'priority'       => in_array($r['priority'] ?? '', $levels, true) ? $r['priority'] : 'medium',
                'effort'         => in_array($r['effort'] ?? '', $levels, true) ? $r['effort'] : 'medium',
                'owner'          => (string) ($r['owner'] ?? ''),
                'due'            => (string) ($r['due'] ?? ''),
            ];
        }
        $impactRank = ['high' => 0, 'medium' => 1, 'low' => 2];
        $effortRank = ['low' => 0, 'medium' => 1, 'high' => 2];
        usort($recos, static fn($a, $b) => [$impactRank[$a['priority']], $effortRank[$a['effort']]] <=> [$impactRank[$b['priority']], $effortRank[$b['effort']]]);
        $n = count($recos);

        if ($n === 0) {
            $this->title($s, __('Aucune recommandation ce trimestre', 'rapport'));
            $this->empty($s, 0.60, 3.50, 12.13, __('Aucune recommandation n\'a été émise lors des visites préventives du trimestre.', 'rapport'));
            $s->notes(__('Aucune recommandation sur la période.', 'rapport'));
            $this->deck->addSlide($s);
            return;
        }
        $this->title($s, sprintf(
            _n('%s recommandation, priorisée par impact et effort', '%s recommandations, priorisées par impact et effort', $n, 'rapport'),
            self::ucfirst(self::word($n, true))
        ));

        $listed  = array_slice($recos, 0, 5);
        $impact  = static fn($r) => match ($r['priority'] ?? 'medium') {
            'high'  => 'high',
            'low'   => 'low',
            default => 'medium',
        };
        $impacts = ['high', 'medium'];
        foreach ($listed as $r) {
            if ($impact($r) === 'low') {
                $impacts[] = 'low';
                break;
            }
        }
        $efforts = ['low', 'medium', 'high'];
        foreach ($efforts as $j => $effort) {
            $s->text(1.75 + $j * 1.90, 1.55, 1.80, 0.35, [__('Effort faible', 'rapport'), __('Effort moyen', 'rapport'), __('Effort élevé', 'rapport')][$j], ['size' => 12, 'bold' => true, 'color' => self::GREY, 'align' => 'ctr']);
        }
        $rowH = (4.30 - (count($impacts) - 1) * 0.10) / count($impacts);
        foreach ($impacts as $r => $level) {
            $y = 2.00 + $r * ($rowH + 0.10);
            $s->text(0.60, $y, 1.05, $rowH, [__('Impact', 'rapport'), ['high' => __('élevé', 'rapport'), 'medium' => __('moyen', 'rapport'), 'low' => __('faible', 'rapport')][$level]], ['size' => 12, 'bold' => true, 'color' => self::GREY, 'align' => 'ctr', 'anchor' => 'ctr']);
            foreach ($efforts as $j => $effort) {
                $x = 1.75 + $j * 1.90;
                [$fill, $line, $label] = match ($level . '-' . $effort) {
                    'high-low'  => ['E8F1E7', '4D704C', __('Gains rapides', 'rapport')],
                    'high-high' => ['FDEEE0', 'F58436', __('Projets structurants', 'rapport')],
                    default     => ['FAF7F4', self::BORDER, ''],
                };
                $s->shape($x, $y, 1.80, $rowH, ['geom' => 'roundRect', 'fill' => $fill, 'line' => $line, 'name' => 'Quadrant ' . $level . ' ' . $effort]);
                if ($label !== '') {
                    $s->text($x + 0.12, $y + 0.10, 1.55, 0.55, $label, ['size' => 12, 'bold' => true]);
                }
                // Repères numérotés : 2 par ligne, sous l'intitulé du quadrant.
                $top   = $rowH >= 1.8 ? 1.00 : 0.62;
                $lines = max(1, (int) floor(($rowH - $top - 0.05 + 0.10) / 0.62));
                $k     = 0;
                foreach ($listed as $num => $reco) {
                    if ($impact($reco) !== $level || $reco['effort'] !== $effort) {
                        continue;
                    }
                    if ($k >= 2 * $lines) {
                        break;
                    }
                    $mx = $x + 0.25 + ($k % 2) * 0.62;
                    $my = $y + $top + intdiv($k, 2) * 0.62;
                    $s->shape($mx, $my, 0.52, 0.52, ['geom' => 'ellipse', 'fill' => self::BROWN, 'name' => 'Repère ' . ($num + 1)]);
                    $s->text($mx, $my, 0.52, 0.52, (string) ($num + 1), ['size' => 16, 'bold' => true, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);
                    $k++;
                }
            }
        }

        // Liste numérotée.
        $priorities = Schema::options('priorities');
        $effortsLbl = Schema::options('efforts');
        foreach ($listed as $i => $reco) {
            $y = 1.55 + $i * 1.02;
            $s->shape(7.85, $y + 0.06, 0.46, 0.46, ['geom' => 'ellipse', 'fill' => self::BROWN, 'name' => 'Numéro ' . ($i + 1)]);
            $s->text(7.85, $y + 0.06, 0.46, 0.46, (string) ($i + 1), ['size' => 14, 'bold' => true, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);
            [$text, $size] = Slide::fit((string) $reco['recommendation'], 4.25, 0.60, 13, 11, true);
            $s->text(8.50, $y, 4.25, 0.60, $text, ['size' => $size, 'bold' => true]);
            $meta = array_filter([
                trim($reco['owner']),
                self::date($reco['due']) !== '' ? sprintf(__('avant le %s', 'rapport'), self::date($reco['due'])) : '',
            ]);
            if ($meta === []) {
                $meta = [sprintf(__('Priorité %1$s, effort %2$s', 'rapport'), mb_strtolower($priorities[$reco['priority']] ?? ''), mb_strtolower($effortsLbl[$reco['effort']] ?? ''))];
            }
            $s->text(8.50, $y + 0.62, 4.25, 0.30, Slide::truncate(implode(' · ', $meta), 4.25, 0.30, 11), ['size' => 11, 'color' => self::GREY]);
        }
        if ($n > 5) {
            $s->text(7.85, 6.62, 4.90, 0.25, sprintf(__('+ %d autre(s) recommandation(s) dans le plan d\'action.', 'rapport'), $n - 5), ['size' => 10, 'color' => self::GREY]);
        }

        $quick = array_filter($recos, static fn($r) => $impact($r) === 'high' && $r['effort'] === 'low');
        $big   = array_filter($recos, static fn($r) => $impact($r) === 'high' && $r['effort'] === 'high');
        $s->notes(sprintf(
            __('%1$d recommandation(s) : %2$d gain(s) rapide(s) à lancer tout de suite, %3$d projet(s) structurant(s) qui demandent une décision du comité.', 'rapport'),
            $n,
            count($quick),
            count($big)
        ));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 9. Feuille de route
    // ------------------------------------------------------------------

    private function roadmap(): void
    {
        $s = $this->content('Feuille de route');
        $this->title($s, __('Feuille de route des prochains mois', 'rapport'));

        // Fenêtre : les 4 mois qui suivent la fin du trimestre (ou la validation, si plus tard).
        $after = max((int) strtotime((string) $this->c['date_end']), (int) strtotime((string) ($this->c['date_validation'] ?: $this->c['date_end'])));
        $start = new DateTimeImmutable(date('Y-m-01', $after));
        $start = $start->modify('+1 month');
        $end   = $start->modify('+4 months');
        $span  = max(1, $end->getTimestamp() - $start->getTimestamp());
        $x0    = 3.00;
        $width = 9.73;
        $xAt   = static fn(DateTimeImmutable $d) => $x0 + $width * max(0, min(1, ($d->getTimestamp() - $start->getTimestamp()) / $span));

        for ($m = 0; $m < 4; $m++) {
            $month = $start->modify('+' . $m . ' months');
            $x     = $x0 + $m * $width / 4;
            $fill  = $m % 2 === 0 ? self::BROWN : self::ORANGE;
            $s->shape($x, 1.50, $width / 4, 0.45, ['fill' => $fill, 'name' => 'Mois ' . $m]);
            $s->text($x, 1.50, $width / 4, 0.45, self::MONTHS_SHORT[(int) $month->format('n')] . ' ' . $month->format('Y'), ['size' => 13, 'bold' => true, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);
        }

        // Actions datées, par priorité.
        $lanes   = ['high' => [], 'medium' => [], 'low' => []];
        $undated = 0;
        foreach ((array) ($this->q['action_plan'] ?? []) as $action) {
            $due = self::parseDate((string) ($action['due'] ?? ''));
            if ($due === null) {
                $undated++;
                continue;
            }
            $priority             = in_array($action['priority'] ?? '', ['high', 'low'], true) ? $action['priority'] : 'medium';
            $lanes[$priority][]   = ['label' => trim((string) $action['action']), 'due' => $due];
        }
        foreach ($lanes as &$tasks) {
            usort($tasks, static fn($a, $b) => $a['due'] <=> $b['due']);
        }
        unset($tasks);
        $lanes = array_filter($lanes);

        // Jalon : prochain rapport trimestriel (début du mois qui suit le trimestre suivant).
        $nextQ     = $this->quarter === 4 ? 1 : $this->quarter + 1;
        $nextYear  = $this->quarter === 4 ? $this->year + 1 : $this->year;
        $milestone = (new DateTimeImmutable(sprintf('%04d-%02d-01', $nextYear, ($nextQ - 1) * 3 + 1)))->modify('+3 months')->modify('+4 days');
        $milestones = $milestone >= $start && $milestone < $end ? [[sprintf(__('Rapport trimestriel T%1$d %2$d', 'rapport'), $nextQ, $nextYear), $milestone]] : [];

        // Hauteurs : 0,40 po par action, 4,35 po disponibles ; les actions en trop sont signalées.
        $available = 4.35 - ($milestones !== [] ? 0.70 + 0.08 : 0);
        $hidden    = 0;
        $height    = static fn(array $l) => array_sum(array_map(static fn($t) => count($t) * 0.40 + 0.12 + 0.08, $l));
        while ($lanes !== [] && $height($lanes) > $available) {
            // Retire d'abord dans la ligne la plus chargée, la moins prioritaire à égalité.
            $counts  = array_map('count', $lanes);
            $biggest = array_search(max($counts), array_reverse($counts, true), true);
            array_pop($lanes[$biggest]);
            $hidden++;
            if ($lanes[$biggest] === []) {
                unset($lanes[$biggest]);
            }
        }

        $names = ['high' => __('Priorité haute', 'rapport'), 'medium' => __('Priorité moyenne', 'rapport'), 'low' => __('Priorité basse', 'rapport')];
        $color = ['high' => self::BROWN, 'medium' => self::ORANGE, 'low' => self::GREY];
        $y     = 2.10;
        $lane  = 0;
        foreach ($lanes as $priority => $tasks) {
            $h = count($tasks) * 0.40 + 0.12;
            $s->shape(0.60, $y, 12.13, $h, ['fill' => $lane++ % 2 === 0 ? self::CREAM : 'bg1', 'line' => self::BORDER, 'lineW' => 0.5, 'name' => 'Ligne ' . $names[$priority]]);
            $s->text(0.80, $y, 2.10, $h, $names[$priority], ['size' => 14, 'bold' => true, 'anchor' => 'ctr']);
            foreach ($tasks as $k => $task) {
                $ty      = $y + 0.06 + $k * 0.40;
                $overdue = $task['due'] < $start;
                $bx      = $x0;
                $bw      = max(0.25, $xAt($task['due']) - $x0);
                $fill    = $overdue ? self::RED : $color[$priority];
                $label   = $overdue ? sprintf(__('%1$s (échue le %2$s)', 'rapport'), $task['label'], $task['due']->format('d/m/Y')) : $task['label'];
                $s->shape($bx, $ty, $bw, 0.32, ['geom' => 'roundRect', 'radius' => 0.06, 'fill' => $fill, 'name' => 'Tâche ' . $task['label']]);
                $needed = mb_strlen($label) * 11.5 * 0.62 / 72 + 0.16;
                if ($needed <= $bw) {
                    $s->text($bx + 0.08, $ty, $bw - 0.10, 0.32, $label, ['size' => 11.5, 'bold' => true, 'color' => 'bg1', 'anchor' => 'ctr']);
                } else {
                    $room = 12.73 - ($bx + $bw + 0.10);
                    if ($room >= 1.20) {
                        $s->text($bx + $bw + 0.10, $ty, $room, 0.32, Slide::truncate($label, $room, 0.32, 11.5, true), ['size' => 11.5, 'bold' => true, 'anchor' => 'ctr']);
                    } else {
                        $s->text($bx + 0.08, $ty, $bw - 0.10, 0.32, Slide::truncate($label, $bw - 0.10, 0.32, 11.5, true), ['size' => 11.5, 'bold' => true, 'color' => 'bg1', 'anchor' => 'ctr']);
                    }
                }
            }
            $y += $h + 0.08;
        }
        if ($lanes === []) {
            $this->empty($s, $x0, 2.40, $width, __('Aucune action datée : les échéances se renseignent dans les recommandations et les actions de suivi.', 'rapport'));
            $y = 3.20;
        }
        if ($milestones !== []) {
            $s->shape(0.60, $y, 12.13, 0.70, ['fill' => $lane % 2 === 0 ? self::CREAM : 'bg1', 'line' => self::BORDER, 'lineW' => 0.5, 'name' => 'Ligne Pilotage']);
            $s->text(0.80, $y, 2.10, 0.70, __('Pilotage', 'rapport'), ['size' => 14, 'bold' => true, 'anchor' => 'ctr']);
            foreach ($milestones as [$label, $date]) {
                $mx = $xAt($date);
                $s->shape($mx - 0.17, $y + 0.18, 0.34, 0.34, ['geom' => 'diamond', 'fill' => self::ORANGE, 'name' => 'Jalon ' . $label]);
                $s->text($mx + 0.25, $y + 0.15, min(2.60, 12.73 - $mx - 0.25), 0.40, $label, ['size' => 11.5, 'bold' => true, 'anchor' => 'ctr']);
            }
        }

        $foot = array_filter([
            $hidden > 0 ? sprintf(__('+ %d action(s) non affichée(s) : voir le plan d\'action.', 'rapport'), $hidden) : '',
            $undated > 0 ? sprintf(__('%d action(s) sans échéance.', 'rapport'), $undated) : '',
        ]);
        if ($foot !== []) {
            $s->text(0.60, 6.55, 12.13, 0.28, implode(' ', $foot), ['size' => 10, 'color' => self::GREY]);
        }
        $s->notes(__('Feuille de route tirée du plan d\'action : chaque action est placée jusqu\'à son échéance. Le détail figure sur la diapositive suivante.', 'rapport'));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // 10. Plan d'action
    // ------------------------------------------------------------------

    private function actionPlan(): void
    {
        $plan       = array_values((array) ($this->q['action_plan'] ?? []));
        $priorities = Schema::options('priorities');
        $colors     = ['high' => 'B3261E', 'medium' => 'A85A25', 'low' => '5F5F66'];
        $widths     = [5.50, 1.20, 2.45, 1.30, 1.68];
        $header     = [__('Action', 'rapport'), __('Priorité', 'rapport'), __('Responsable', 'rapport'), __('Échéance', 'rapport'), __('Statut', 'rapport')];
        $pages      = $plan === [] ? [[]] : array_chunk($plan, self::ACTIONS_PER_SLIDE);
        $high       = count(array_filter($plan, static fn($a) => ($a['priority'] ?? '') === 'high'));

        foreach ($pages as $page => $actions) {
            $s = $this->content('Plan d\'action');
            $this->title($s, __('Plan d\'action et responsabilités', 'rapport') . ($page > 0 ? ' ' . __('(suite)', 'rapport') : ''));
            if ($actions === []) {
                $this->empty($s, 0.60, 3.50, 12.13, __('Aucune action à planifier ou en cours.', 'rapport'));
            } else {
                $rows = [$header];
                foreach ($actions as $a) {
                    $priority = in_array($a['priority'] ?? '', ['high', 'medium', 'low'], true) ? $a['priority'] : 'medium';
                    $due      = self::parseDate((string) ($a['due'] ?? ''));
                    $rows[]   = [
                        Slide::truncate(trim((string) $a['action']), $widths[0] - 0.20, 0.42, 12),
                        ['text' => $priorities[$priority] ?? '', 'bold' => true, 'color' => $colors[$priority]],
                        Slide::truncate(trim((string) ($a['owner'] ?? '')) ?: '—', $widths[2] - 0.20, 0.42, 12),
                        $due !== null ? $due->format('d/m/Y') : '—',
                        Slide::truncate((string) ($a['status'] ?? ''), $widths[4] - 0.20, 0.42, 12),
                    ];
                }
                $s->table(0.60, 1.55, $widths, $rows, 0.56, 12, 'Plan d\'action');
            }
            if ($page === 0) {
                $s->notes($plan === [] ? __('Aucune action.', 'rapport') : sprintf(
                    _n('%1$d action, dont %2$d de priorité haute.', '%1$d actions, dont %2$d de priorité haute.', count($plan), 'rapport'),
                    count($plan),
                    $high
                ) . ' ' . __('Les actions du client sont à confirmer avec le référent désigné.', 'rapport'));
            }
            $this->deck->addSlide($s);
        }
    }

    // ------------------------------------------------------------------
    // 11. Décisions attendues
    // ------------------------------------------------------------------

    private function decisions(): void
    {
        $s         = $this->content('Décisions');
        $decisions = [];
        foreach ((array) ($this->c['data']['comex_decisions'] ?? []) as $row) {
            $decision = trim((string) (is_array($row) ? ($row['decision'] ?? '') : $row));
            if ($decision !== '') {
                $decisions[] = ['decision' => $decision, 'detail' => trim((string) (is_array($row) ? ($row['detail'] ?? '') : ''))];
            }
        }
        $decisions = array_slice($decisions, 0, 3);
        $n         = count($decisions);
        $next      = trim((string) ($this->q['next_meeting'] ?? ''));

        if ($n === 0) {
            $this->title($s, __('Aucune décision attendue du comité ce trimestre', 'rapport'));
            $this->empty($s, 0.60, 3.20, 12.13, __('Aucune décision n\'est soumise au comité de direction pour ce trimestre.', 'rapport'));
        } else {
            $this->title($s, sprintf(
                _n('%s décision attendue du comité de direction', '%s décisions attendues du comité de direction', $n, 'rapport'),
                self::ucfirst(self::word($n, true))
            ));
            $total = $n * 3.93 + ($n - 1) * 0.17;
            $x0    = 0.60 + (12.13 - $total) / 2;
            foreach ($decisions as $i => $d) {
                $x = $x0 + $i * 4.10;
                $this->card($s, $x, 1.60, 3.93, 4.00, 'Carte décision ' . ($i + 1), self::CREAM);
                $s->shape($x + 0.30, 1.90, 0.80, 0.80, ['geom' => 'ellipse', 'fill' => self::ORANGE, 'name' => 'Numéro décision ' . ($i + 1)]);
                $s->text($x + 0.30, 1.90, 0.80, 0.80, (string) ($i + 1), ['size' => 28, 'bold' => true, 'color' => 'bg1', 'align' => 'ctr', 'anchor' => 'ctr']);
                [$title, $size] = Slide::fit($d['decision'], 3.35, 1.00, 19, 13, true);
                $s->text($x + 0.30, 2.95, 3.35, 1.00, $title, ['size' => $size, 'bold' => true]);
                if ($d['detail'] !== '') {
                    [$detail, $size] = Slide::fit($d['detail'], 3.35, 1.50, 15, 11);
                    $s->text($x + 0.30, 4.00, 3.35, 1.50, $detail, ['size' => $size]);
                }
            }
        }
        if ($next !== '') {
            $s->text(0.60, 5.95, 12.00, 0.40, Slide::truncate(sprintf(__('Prochain point : %s', 'rapport'), $next), 12.00, 0.40, 14), ['size' => 14, 'color' => self::GREY]);
        }

        $s->notes($n === 0 ? __('Aucune décision attendue.', 'rapport') : implode("\n", array_map(
            static fn($d, $i) => ($i + 1) . '. ' . $d['decision'] . ($d['detail'] !== '' ? ' — ' . $d['detail'] : ''),
            $decisions,
            array_keys($decisions)
        )));
        $this->deck->addSlide($s);
    }

    // ------------------------------------------------------------------
    // Éléments communs
    // ------------------------------------------------------------------

    /** Diapositive de contenu (disposition « CONTENU » : logo, pied de page) avec son numéro. */
    private function content(string $name): Slide
    {
        $s = new Slide(self::LAYOUT_CONTENT, $name);
        $s->slideNumber($this->deck->count() + 1);
        return $s;
    }

    private function title(Slide $s, string $title): void
    {
        [$title, $size] = Slide::fit($title, 9.68, 0.95, 26, 20, true);
        $s->text(0.60, 0.30, 9.68, 0.95, $title, ['size' => $size, 'bold' => true, 'anchor' => 'ctr', 'name' => 'Titre']);
    }

    private function card(Slide $s, float $x, float $y, float $w, float $h, string $name, string $fill = 'bg1'): void
    {
        $s->shape($x, $y, $w, $h, ['geom' => 'roundRect', 'fill' => $fill, 'line' => self::BORDER, 'name' => $name]);
    }

    private function empty(Slide $s, float $x, float $y, float $w, string $text): void
    {
        $s->text($x, $y, $w, 0.50, Slide::truncate($text, $w, 0.50, 13), ['size' => 13, 'color' => self::GREY, 'align' => 'ctr', 'anchor' => 'ctr']);
    }

    /** @param list<string> $items */
    private function bullets(Slide $s, float $x, float $y, float $w, float $h, array $items, float $size, float $min, float $after, string $empty): void
    {
        $items = array_values(array_filter(array_map('trim', $items), static fn($i) => $i !== ''));
        if ($items === []) {
            $s->text($x, $y, $w, 0.40, $empty, ['size' => $min + 1, 'color' => self::GREY]);
            return;
        }
        [$items, $size] = Slide::fitBullets($items, $w, $h, $size, $min, $after, 3, __('+ %d autre(s) (voir le rapport trimestriel)', 'rapport'));
        $s->text($x, $y, $w, $h, $items, ['size' => $size, 'bullet' => true, 'after' => $after]);
    }

    // ------------------------------------------------------------------
    // Données
    // ------------------------------------------------------------------

    /** @return array{total: int, resolved: int, new: int, in_progress: int, waiting_client: int, waiting_prereq: int} */
    private function tickets_(): array
    {
        $t   = (array) ($this->q['tickets'] ?? []);
        $out = [];
        foreach (['total', 'resolved', 'new', 'in_progress', 'waiting_client', 'waiting_prereq'] as $key) {
            $out[$key] = (int) ($t[$key] ?? 0);
        }
        return $out;
    }

    /** @return array{availability: float, ontime: float} */
    private function targets(): array
    {
        return [
            'availability' => (float) ($this->q['targets']['availability'] ?? Quarterly::DEFAULT_AVAILABILITY_TARGET),
            'ontime'       => (float) ($this->q['targets']['ontime'] ?? Quarterly::DEFAULT_ONTIME_TARGET),
        ];
    }

    private function availability(): float
    {
        return (float) ($this->q['availability']['global'] ?? 100);
    }

    private function rate(string $kind): ?float
    {
        $rate = $this->q['rates'][$kind] ?? null;
        return $rate === null ? null : (float) $rate;
    }

    /** @return array<string, string> 'YYYY-MM' => libellé */
    private function months(): array
    {
        return array_map('strval', (array) ($this->q['period']['months'] ?? []));
    }

    /** none | late | watch | ok (même règle que l'appréciation proposée). */
    private function state(): string
    {
        $t       = $this->tickets_();
        $targets = $this->targets();
        if ($t['total'] === 0 && (int) ($this->q['preventive']['done'] ?? 0) === 0) {
            return 'none';
        }
        $tto = $this->rate('tto');
        $ttr = $this->rate('ttr');
        if (($tto !== null && $tto < $targets['ontime']) || ($ttr !== null && $ttr < $targets['ontime']) || $this->availability() < $targets['availability']) {
            return 'late';
        }
        if ((int) ($this->q['preventive']['anomalies'] ?? 0) > 0 || $t['total'] > $t['resolved'] || !empty($this->q['recurrent'])) {
            return 'watch';
        }
        return 'ok';
    }

    private function clientName(): string
    {
        $snapshot = $this->c['snapshot'] ?? [];
        return EntityConfig::shortName(trim((string) ($snapshot['client'] ?? '')) ?: trim((string) ($snapshot['esn'] ?? ''))) ?: (string) $this->c['name'];
    }

    private function quarterLabel(): string
    {
        return 'T' . $this->quarter . ' ' . $this->year;
    }

    // ------------------------------------------------------------------
    // Mise en forme
    // ------------------------------------------------------------------

    /** Pourcentage à la française (« 99,92 % »), « — » sans mesure. */
    private static function pct(?float $value, int $decimals): string
    {
        return $value === null ? '—' : number_format($value, $decimals, ',', "\u{00A0}") . "\u{00A0}%";
    }

    private static function date(mixed $value): string
    {
        $date = self::parseDate((string) $value);
        return $date !== null ? $date->format('d/m/Y') : '';
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $format === 'Y-m-d' ? substr($value, 0, 10) : $value);
            if ($date !== false) {
                return $date;
            }
        }
        return null;
    }

    /**
     * Part de la jauge (0 à 1) : l'échelle va de 100 − 3 × (100 − objectif) à 100 %,
     * pour que l'écart à l'objectif reste lisible (objectif 95 % → échelle 85–100 %).
     */
    private static function gauge(float $value, float $target): float
    {
        $span = max(100 - $target, 0.1) * 3;
        return max(0.0, min(1.0, ($value - (100 - $span)) / $span));
    }

    /** « P2 : résolution dépassée de 1 h 10 – titre du ticket ». */
    private static function overrun(array $o): string
    {
        $ttr  = is_array($o['ttr'] ?? null) ? $o['ttr'] : null;
        $tto  = is_array($o['tto'] ?? null) ? $o['tto'] : null;
        $late = $ttr !== null && ($ttr['respected'] ?? null) === 0 ? $ttr : $tto;
        $kind = $late === $ttr ? __('résolution', 'rapport') : __('prise en charge', 'rapport');
        $over = $late !== null ? max(0.0, (float) ($late['elapsed_h'] ?? 0) - (float) ($late['allowed_h'] ?? 0)) : 0.0;
        return sprintf(__('%1$s : %2$s dépassée de %3$s – %4$s', 'rapport'), (string) ($o['priority'] ?? ''), $kind, self::duration($over), (string) ($o['title'] ?? ''));
    }

    /** Heures → « 45 min », « 3 h », « 1 h 10 », « 2 j 3 h ». */
    private static function duration(float $hours): string
    {
        $minutes = (int) round($hours * 60);
        if ($minutes < 60) {
            return $minutes . ' min';
        }
        if ($minutes >= 1440) {
            $days = intdiv($minutes, 1440);
            $h    = intdiv($minutes % 1440, 60);
            return $days . ' j' . ($h > 0 ? ' ' . $h . ' h' : '');
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h . ' h' . ($m > 0 ? ' ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) : '');
    }

    /**
     * Tableau libellé => nombre, trié par nombre décroissant.
     *
     * @return array<string, int>
     */
    private static function counts(mixed $values): array
    {
        $out = [];
        foreach ((array) $values as $label => $count) {
            if ((string) $label !== '' && (int) $count > 0) {
                $out[(string) $label] = (int) $count;
            }
        }
        arsort($out);
        return $out;
    }

    /** @param list<string> $items « a », « a et b », « a, b et c » */
    private static function join(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' ' . __('et', 'rapport') . ' ' . $last;
    }

    /** Minuscule initiale, sauf pour un sigle (« Réseau » → « réseau », « VPN » reste « VPN »). */
    private static function lower(string $text): string
    {
        $second = mb_substr($text, 1, 1);
        return $second !== '' && mb_strtolower($second) === $second ? mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1) : $text;
    }

    private static function ucfirst(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** Nombre en toutes lettres jusqu'à dix (« une », « deux »…), en chiffres au-delà. */
    private static function word(int $n, bool $feminine = false): string
    {
        $words = [1 => $feminine ? 'une' : 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix'];
        return $words[$n] ?? (string) $n;
    }
}
