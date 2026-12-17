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
 * Schéma des formulaires de saisie (un par type de rapport).
 *
 * Un schéma est une liste de sections ; chaque section contient des champs :
 *   ['key' => 'level', 'label' => '…', 'type' => 'select', 'options' => 'levels']
 * Types : text, textarea, date, datetime, int, decimal, select, table.
 * Un tableau (« table ») a des colonnes (mêmes types sauf table/textarea) et est
 * stocké comme une liste de lignes : [['col' => 'valeur', …], …].
 *
 * Tout ce qui est saisi est rangé dans le JSON `data` du rapport ; le schéma sert à
 * générer le formulaire et à nettoyer la saisie (clés inconnues ignorées, listes
 * restreintes à leurs valeurs, dates normalisées).
 */
class Schema
{
    /** Catégories de contrôles du préventif (reprises dans l'état du parc du trimestriel). */
    public const CONTROL_CATEGORIES = ['backup', 'updates', 'security', 'availability', 'capacity', 'accounts'];

    private const TEXT_MAX     = 1000;
    private const TEXTAREA_MAX = 20000;
    private const TABLE_MAX    = 300;

    // ------------------------------------------------------------------
    // Listes de valeurs
    // ------------------------------------------------------------------

    /** @return array<string, string> */
    public static function options(string $list): array
    {
        return match ($list) {
            'levels'              => ['N1' => 'N1', 'N2' => 'N2', 'N3' => 'N3', 'N3C' => __('N3 constructeur', 'rapport')],
            'diag_states'         => [
                'identified'   => __('Cause identifiée', 'rapport'),
                'probable'     => __('Cause probable', 'rapport'),
                'undetermined' => __('Cause non déterminée', 'rapport'),
            ],
            'workaround_states'   => [
                'not_needed' => __('Non nécessaire', 'rapport'),
                'applied'    => __('Appliquée', 'rapport'),
                'na'         => __('Non applicable', 'rapport'),
            ],
            'fix_states'          => [
                'applied' => __('Appliquée', 'rapport'),
                'planned' => __('Planifiée', 'rapport'),
                'pending' => __('En attente', 'rapport'),
            ],
            'test_results'        => ['ok' => __('Conforme', 'rapport'), 'ko' => __('Non conforme', 'rapport')],
            'recurrences'         => ['first' => __('Première occurrence', 'rapport'), 'recurrent' => __('Récurrent', 'rapport')],
            'satisfactions'       => [
                'very_satisfied' => __('Très satisfait', 'rapport'),
                'satisfied'      => __('Satisfait', 'rapport'),
                'unsatisfied'    => __('Insatisfait', 'rapport'),
                'not_given'      => __('Non exprimée', 'rapport'),
            ],
            'periodicity'         => [
                'monthly'   => __('Mensuelle', 'rapport'),
                'quarterly' => __('Trimestrielle', 'rapport'),
                'half'      => __('Semestrielle', 'rapport'),
                'yearly'    => __('Annuelle', 'rapport'),
                'oneoff'    => __('Ponctuelle', 'rapport'),
            ],
            'modes'               => ['remote' => __('À distance', 'rapport'), 'onsite' => __('Sur site', 'rapport')],
            'results'             => [
                'ok'    => __('Conforme', 'rapport'),
                'watch' => __('À surveiller', 'rapport'),
                'ko'    => __('Non conforme', 'rapport'),
                'na'    => __('N/A', 'rapport'),
            ],
            'categories'          => [
                'backup'       => __('Sauvegardes', 'rapport'),
                'updates'      => __('Mises à jour et correctifs', 'rapport'),
                'security'     => __('Sécurité', 'rapport'),
                'availability' => __('Disponibilité et performances', 'rapport'),
                'capacity'     => __('Capacité et stockage', 'rapport'),
                'accounts'     => __('Comptes et accès', 'rapport'),
            ],
            'priorities'          => ['high' => __('Haute', 'rapport'), 'medium' => __('Moyenne', 'rapport'), 'low' => __('Basse', 'rapport')],
            'efforts'             => ['low' => __('Faible', 'rapport'), 'medium' => __('Moyen', 'rapport'), 'high' => __('Élevé', 'rapport')],
            'cause_categories'    => self::causeCategories(),
            default               => [],
        };
    }

    /** Libellé d'une valeur de liste (la valeur elle-même si inconnue). */
    public static function label(string $list, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return self::options($list)[(string) $value] ?? (string) $value;
    }

    /**
     * Catégories de cause : la valeur stockée est le libellé (il reste lisible dans
     * le figé même si la catégorie est renommée ensuite).
     *
     * @return array<string, string>
     */
    private static function causeCategories(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach ($DB->request(['SELECT' => ['name'], 'FROM' => CauseCategory::getTable(), 'ORDER' => ['name ASC']]) as $row) {
                $name         = (string) $row['name'];
                $cache[$name] = $name;
            }
        }
        return $cache;
    }

    // ------------------------------------------------------------------
    // Schémas
    // ------------------------------------------------------------------

    /**
     * @return list<array{title: string, fields: list<array<string, mixed>>}>
     */
    public static function forType(string $type): array
    {
        return match ($type) {
            Report::TYPE_CURATIF     => self::curatif(),
            Report::TYPE_PREVENTIF   => self::preventif(),
            Report::TYPE_TRIMESTRIEL => self::trimestriel(),
            default                  => [],
        };
    }

    /**
     * Saisie du curatif, dans l'ordre et sous les intitulés du document (maquette
     * « Rapport curatif ») ; « number » = numéro de la section du document.
     *
     * @return list<array{title: string, number?: ?int, fields: list<array<string, mixed>>}>
     */
    private static function curatif(): array
    {
        return [
            [
                'title'  => __('Informations générales', 'rapport'),
                'number' => 1,
                'fields' => [
                    ['key' => 'level', 'label' => __('Niveau d\'intervention', 'rapport'), 'type' => 'select', 'options' => 'levels'],
                    ['key' => 'mode', 'label' => __('Mode d\'intervention', 'rapport'), 'type' => 'select', 'options' => 'modes'],
                    ['key' => 'equipment', 'label' => __('Équipement(s)', 'rapport'), 'type' => 'text',
                        'help' => __('Séparés par des virgules ; repris dans le top des équipements du trimestriel.', 'rapport')],
                ],
            ],
            [
                'title'  => __('Description et impact', 'rapport'),
                'number' => 2,
                'fields' => [
                    ['key' => 'incident_start', 'label' => __('Début de l\'incident', 'rapport'), 'type' => 'datetime'],
                    ['key' => 'degraded_services', 'label' => __('Service impacté', 'rapport'), 'type' => 'text', 'placeholder' => __('Service / application', 'rapport')],
                    ['key' => 'users_affected', 'label' => __('Utilisateurs touchés', 'rapport'), 'type' => 'text', 'placeholder' => __('Nombre / périmètre', 'rapport')],
                    ['key' => 'symptoms', 'label' => __('Symptômes signalés', 'rapport'), 'type' => 'textarea'],
                    ['key' => 'interruption', 'label' => __('Durée d\'interruption de service', 'rapport'), 'type' => 'text',
                        'placeholder' => '2 h 50', 'help' => __('Exemples : « 2 h 50 », « 45 min », « 1 j 3 h ». Non imprimée : sert au calcul de la disponibilité du trimestriel.', 'rapport')],
                ],
            ],
            [
                'title'  => __('Chronologie', 'rapport'),
                'number' => 3,
                'fields' => [
                    ['key' => 'timeline', 'label' => __('Chronologie', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'date', 'label' => __('Date', 'rapport'), 'type' => 'date', 'width' => '10rem'],
                        ['key' => 'time', 'label' => __('Heure', 'rapport'), 'type' => 'text', 'width' => '6rem', 'placeholder' => '09:30'],
                        ['key' => 'action', 'label' => __('Action', 'rapport'), 'type' => 'text'],
                    ]],
                ],
            ],
            [
                'title'  => __('Diagnostic', 'rapport'),
                'number' => 4,
                'fields' => [
                    ['key' => 'cause_category', 'label' => __('Catégorie de cause', 'rapport'), 'type' => 'select', 'options' => 'cause_categories', 'required' => true],
                    ['key' => 'diag_state', 'label' => __('État du diagnostic', 'rapport'), 'type' => 'select', 'options' => 'diag_states', 'required' => true],
                    ['key' => 'diagnosis', 'label' => __('Analyse', 'rapport'), 'type' => 'textarea',
                        'placeholder' => __('Vérifications effectuées, cause racine identifiée et éléments qui la confirment.', 'rapport')],
                ],
            ],
            [
                'title'  => __('Solution', 'rapport'),
                'number' => 5,
                'fields' => [
                    ['key' => 'workaround_state', 'label' => __('Solution temporaire', 'rapport'), 'type' => 'select', 'options' => 'workaround_states'],
                    ['key' => 'workaround', 'label' => __('Détail de la solution temporaire', 'rapport'), 'type' => 'textarea', 'rows' => 2],
                    ['key' => 'fix_state', 'label' => __('Correction définitive', 'rapport'), 'type' => 'select', 'options' => 'fix_states', 'required' => true],
                    ['key' => 'fix', 'label' => __('Détail de la correction définitive', 'rapport'), 'type' => 'textarea', 'rows' => 3],
                ],
            ],
            [
                'title'  => __('Tests de validation', 'rapport'),
                'number' => 7,
                'fields' => [
                    ['key' => 'tests', 'label' => __('Tests de validation', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'test', 'label' => __('Test effectué', 'rapport'), 'type' => 'text'],
                        ['key' => 'expected', 'label' => __('Résultat attendu', 'rapport'), 'type' => 'text'],
                        ['key' => 'result', 'label' => __('Résultat', 'rapport'), 'type' => 'select', 'options' => 'test_results', 'width' => '10rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Temps passé', 'rapport'),
                'number' => 8,
                'fields' => [
                    ['key' => 'time_spent', 'label' => __('Temps passé', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'date', 'label' => __('Date', 'rapport'), 'type' => 'date', 'width' => '10rem'],
                        ['key' => 'technician', 'label' => __('Intervenant', 'rapport'), 'type' => 'text', 'width' => '13rem'],
                        ['key' => 'phase', 'label' => __('Tâche', 'rapport'), 'type' => 'text'],
                        ['key' => 'duration', 'label' => __('Durée', 'rapport'), 'type' => 'text', 'width' => '8rem', 'placeholder' => '1 h 30'],
                    ]],
                ],
            ],
            [
                'title'  => __('Actions de suivi', 'rapport'),
                'number' => 9,
                'fields' => [
                    ['key' => 'followups', 'label' => __('Actions de suivi', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'action', 'label' => __('Action', 'rapport'), 'type' => 'text'],
                        ['key' => 'owner', 'label' => __('Responsable', 'rapport'), 'type' => 'text', 'width' => '12rem', 'placeholder' => __('Aptitude / Client', 'rapport')],
                        ['key' => 'due', 'label' => __('Échéance', 'rapport'), 'type' => 'date', 'width' => '10rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Clôture', 'rapport'),
                'number' => 10,
                'fields' => [
                    ['key' => 'recurrence', 'label' => __('Récurrence', 'rapport'), 'type' => 'select', 'options' => 'recurrences'],
                    ['key' => 'satisfaction', 'label' => __('Satisfaction client', 'rapport'), 'type' => 'select', 'options' => 'satisfactions'],
                    ['key' => 'closure_reason', 'label' => __('Motif de clôture', 'rapport'), 'type' => 'textarea', 'rows' => 2],
                ],
            ],
            [
                'title'  => __('Signatures et annexes', 'rapport'),
                'number' => null,
                'fields' => [
                    ['key' => 'client_rep_name', 'label' => __('Nom du représentant du client', 'rapport'), 'type' => 'text'],
                    ['key' => 'client_rep_role', 'label' => __('Fonction du représentant', 'rapport'), 'type' => 'text'],
                    ['key' => 'annexes', 'label' => __('Annexes', 'rapport'), 'type' => 'textarea', 'rows' => 2,
                        'help' => __('Une annexe par ligne.', 'rapport')],
                ],
            ],
        ];
    }

    /** @return list<array{title: string, number: int|null, fields: list<array<string, mixed>>}> */
    private static function preventif(): array
    {
        return [
            [
                'title'  => __('Contexte de la visite', 'rapport'),
                'number' => 1,
                'fields' => [
                    ['key' => 'visit_number', 'label' => __('Visite n°', 'rapport'), 'type' => 'int'],
                    ['key' => 'visits_planned', 'label' => __('Nombre de visites prévues (contrat)', 'rapport'), 'type' => 'int'],
                    ['key' => 'periodicity', 'label' => __('Périodicité', 'rapport'), 'type' => 'select', 'options' => 'periodicity'],
                    ['key' => 'planned_on', 'label' => __('Planifiée le', 'rapport'), 'type' => 'date'],
                    ['key' => 'start', 'label' => __('Début', 'rapport'), 'type' => 'datetime', 'required' => true],
                    ['key' => 'end', 'label' => __('Fin', 'rapport'), 'type' => 'datetime'],
                    ['key' => 'mode', 'label' => __('Mode d\'intervention', 'rapport'), 'type' => 'select', 'options' => 'modes'],
                    ['key' => 'level', 'label' => __('Niveau d\'intervention', 'rapport'), 'type' => 'select', 'options' => 'levels'],
                    ['key' => 'technicians', 'label' => __('Intervenant(s)', 'rapport'), 'type' => 'text'],
                ],
            ],
            [
                'title'  => __('Équipements', 'rapport'),
                'number' => 2,
                'fields' => [
                    ['key' => 'equipments', 'label' => __('Équipements', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'name', 'label' => __('Équipement', 'rapport'), 'type' => 'text'],
                        ['key' => 'serial', 'label' => __('N° de série', 'rapport'), 'type' => 'text', 'width' => '12rem'],
                        ['key' => 'location', 'label' => __('Site', 'rapport'), 'type' => 'text', 'width' => '14rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Synthèse', 'rapport'),
                'number' => 3,
                'fields' => [
                    ['key' => 'summary', 'label' => __('Synthèse de la visite', 'rapport'), 'type' => 'textarea', 'rows' => 5],
                ],
            ],
            [
                'title'  => __('Contrôles réalisés', 'rapport'),
                'number' => 4,
                'fields' => [
                    ['key' => 'controls', 'label' => __('Contrôles', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'category', 'label' => __('Catégorie', 'rapport'), 'type' => 'select', 'options' => 'categories', 'width' => '13rem'],
                        ['key' => 'control', 'label' => __('Contrôle', 'rapport'), 'type' => 'text'],
                        ['key' => 'equipment', 'label' => __('Équipement', 'rapport'), 'type' => 'text', 'width' => '11rem', 'placeholder' => __('tous', 'rapport')],
                        ['key' => 'result', 'label' => __('Résultat', 'rapport'), 'type' => 'select', 'options' => 'results', 'buttons' => true, 'width' => '20rem'],
                        ['key' => 'comment', 'label' => __('Commentaire', 'rapport'), 'type' => 'text'],
                    ]],
                ],
            ],
            [
                'title'  => __('Opérations réalisées', 'rapport'),
                'number' => 5,
                'fields' => [
                    ['key' => 'operations', 'label' => __('Opérations', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'time', 'label' => __('Heure', 'rapport'), 'type' => 'text', 'width' => '6rem', 'placeholder' => '10:15'],
                        ['key' => 'operation', 'label' => __('Opération', 'rapport'), 'type' => 'text'],
                        ['key' => 'equipment', 'label' => __('Équipement', 'rapport'), 'type' => 'text', 'width' => '14rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Anomalies et recommandations', 'rapport'),
                'number' => 6,
                'fields' => [
                    ['key' => 'recommendations', 'label' => __('Recommandations', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'recommendation', 'label' => __('Recommandation', 'rapport'), 'type' => 'text'],
                        ['key' => 'priority', 'label' => __('Priorité', 'rapport'), 'type' => 'select', 'options' => 'priorities', 'width' => '8rem'],
                        ['key' => 'effort', 'label' => __('Effort', 'rapport'), 'type' => 'select', 'options' => 'efforts', 'width' => '8rem'],
                        ['key' => 'owner', 'label' => __('Responsable', 'rapport'), 'type' => 'text', 'width' => '10rem'],
                        ['key' => 'due', 'label' => __('Échéance', 'rapport'), 'type' => 'date', 'width' => '10rem'],
                        ['key' => 'ticket', 'label' => __('Ticket curatif', 'rapport'), 'type' => 'text', 'width' => '7rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Indicateurs', 'rapport'),
                'number' => 7,
                'fields' => [
                    ['key' => 'indicators', 'label' => __('Indicateurs', 'rapport'), 'type' => 'table', 'columns' => [
                        ['key' => 'indicator', 'label' => __('Indicateur', 'rapport'), 'type' => 'text'],
                        ['key' => 'before', 'label' => __('Avant', 'rapport'), 'type' => 'text', 'width' => '10rem'],
                        ['key' => 'after', 'label' => __('Après', 'rapport'), 'type' => 'text', 'width' => '10rem'],
                    ]],
                ],
            ],
            [
                'title'  => __('Suite à donner', 'rapport'),
                'number' => 8,
                'fields' => [
                    ['key' => 'next_date', 'label' => __('Date de la prochaine intervention', 'rapport'), 'type' => 'date'],
                    ['key' => 'next_subject', 'label' => __('Objet de la prochaine intervention', 'rapport'), 'type' => 'text'],
                ],
            ],
            [
                'title'  => __('Signatures et annexes', 'rapport'),
                'number' => null,
                'fields' => [
                    ['key' => 'client_rep_name', 'label' => __('Nom du représentant du client', 'rapport'), 'type' => 'text'],
                    ['key' => 'client_rep_role', 'label' => __('Fonction du représentant', 'rapport'), 'type' => 'text'],
                    ['key' => 'annexes', 'label' => __('Annexes', 'rapport'), 'type' => 'textarea', 'rows' => 2,
                        'help' => __('Une annexe par ligne.', 'rapport')],
                ],
            ],
        ];
    }

    /** @return list<array{title: string, fields: list<array<string, mixed>>}> */
    private static function trimestriel(): array
    {
        return [
            [
                'title'  => __('Ajustements (facultatifs)', 'rapport'),
                'fields' => [
                    ['key' => 'assessment', 'label' => __('Appréciation générale', 'rapport'), 'type' => 'textarea', 'rows' => 3,
                        'help' => __('Vide = appréciation proposée automatiquement.', 'rapport')],
                    ['key' => 'availability', 'label' => __('Disponibilité (%)', 'rapport'), 'type' => 'decimal',
                        'help' => __('Vide = estimée à partir des durées d\'interruption des curatifs.', 'rapport')],
                    ['key' => 'availability_target', 'label' => __('Objectif de disponibilité (%)', 'rapport'), 'type' => 'decimal', 'placeholder' => '99.9'],
                    ['key' => 'ontime_target', 'label' => __('Objectif de traitement dans les délais (%)', 'rapport'), 'type' => 'decimal', 'placeholder' => '95'],
                    ['key' => 'comex_decisions', 'label' => __('Décisions attendues du COMEX (3 au plus)', 'rapport'), 'type' => 'table', 'max' => 3, 'columns' => [
                        ['key' => 'decision', 'label' => __('Décision', 'rapport'), 'type' => 'text'],
                        ['key' => 'detail', 'label' => __('Enjeu (présentation COMEX)', 'rapport'), 'type' => 'text'],
                    ]],
                    ['key' => 'next_meeting', 'label' => __('Prochain point', 'rapport'), 'type' => 'text', 'placeholder' => __('ex. 15/01/2027, comité de pilotage', 'rapport')],
                ],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Nettoyage de la saisie
    // ------------------------------------------------------------------

    /**
     * Ne garde que les clés du schéma, au bon format.
     *
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitize(string $type, array $input): array
    {
        $clean = [];
        foreach (self::forType($type) as $section) {
            foreach ($section['fields'] as $field) {
                if (!array_key_exists($field['key'], $input)) {
                    continue;
                }
                $value = $input[$field['key']];
                if ($field['type'] === 'table') {
                    $clean[$field['key']] = self::sanitizeTable($field, is_array($value) ? $value : []);
                } else {
                    $clean[$field['key']] = self::sanitizeValue($field, $value);
                }
            }
        }
        return $clean;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<mixed>         $rows
     * @return list<array<string, mixed>>
     */
    private static function sanitizeTable(array $field, array $rows): array
    {
        $max   = (int) ($field['max'] ?? self::TABLE_MAX);
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line  = [];
            $empty = true;
            foreach ($field['columns'] as $column) {
                $value                = self::sanitizeValue($column, $row[$column['key']] ?? '');
                $line[$column['key']] = $value;
                // Une ligne dont seules les listes sont renseignées est considérée comme vide.
                if ($value !== '' && $column['type'] !== 'select') {
                    $empty = false;
                }
            }
            if (!$empty) {
                $clean[] = $line;
            }
            if (count($clean) >= $max) {
                break;
            }
        }
        return $clean;
    }

    /** @param array<string, mixed> $field */
    private static function sanitizeValue(array $field, mixed $value): mixed
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }
        $value = trim((string) $value);
        switch ($field['type']) {
            case 'textarea':
                return mb_substr(str_replace("\r\n", "\n", $value), 0, self::TEXTAREA_MAX);
            case 'date':
                $date = \DateTime::createFromFormat('!Y-m-d', $value);
                return $date !== false && $date->format('Y-m-d') === $value ? $value : '';
            case 'datetime':
                return self::normalizeDateTime($value) ?? '';
            case 'int':
                return preg_match('/^-?\d{1,9}$/', $value) ? (int) $value : '';
            case 'decimal':
                $value = str_replace([',', ' '], ['.', ''], $value);
                return is_numeric($value) ? (string) round((float) $value, 3) : '';
            case 'select':
                $options = self::options((string) $field['options']);
                return isset($options[$value]) ? $value : '';
            default:
                return mb_substr(preg_replace('/\s+/u', ' ', $value) ?? '', 0, self::TEXT_MAX);
        }
    }

    /** Date-heure saisie (Y-m-d H:i[:s] ou Y-m-d\TH:i) au format GLPI, ou null si invalide. */
    public static function normalizeDateTime(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    /**
     * Champs obligatoires non renseignés (bloque la soumission).
     *
     * @param array<string, mixed> $data
     * @return list<string> libellés
     */
    public static function missingRequired(string $type, array $data): array
    {
        $missing = [];
        foreach (self::forType($type) as $section) {
            foreach ($section['fields'] as $field) {
                if (!empty($field['required']) && (string) ($data[$field['key']] ?? '') === '') {
                    $missing[] = $field['label'];
                }
            }
        }
        return $missing;
    }

    // ------------------------------------------------------------------
    // Formulaire
    // ------------------------------------------------------------------

    /**
     * Formulaire de saisie complet. Sections numérotées à partir de $first_number,
     * sauf celles qui donnent leur numéro (« number », null = sans numéro).
     *
     * @param array<string, mixed> $data
     */
    public static function renderForm(string $type, array $data, int $first_number = 1): string
    {
        $html = '';
        $num  = $first_number;
        foreach (self::forType($type) as $section) {
            $number = array_key_exists('number', $section) ? $section['number'] : $num++;
            $title  = $number === null ? $section['title'] : sprintf('%02d. %s', $number, $section['title']);
            $html .= '<div class="card mb-3"><div class="card-header"><h4 class="card-title">'
                . htmlescape($title) . '</h4></div><div class="card-body"><div class="row">';
            foreach ($section['fields'] as $field) {
                $html .= self::renderField($field, $data[$field['key']] ?? null);
            }
            $html .= '</div></div></div>';
        }
        return $html . self::tableEditorScript();
    }

    /** @param array<string, mixed> $field */
    private static function renderField(array $field, mixed $value): string
    {
        $id    = 'rapport_' . $field['key'];
        $label = htmlescape($field['label']) . (!empty($field['required']) ? ' <span class="text-danger">*</span>' : '');
        $help  = isset($field['help']) ? '<div class="form-text">' . htmlescape($field['help']) . '</div>' : '';
        $name  = 'data[' . $field['key'] . ']';

        if ($field['type'] === 'table') {
            // Champ caché : un tableau dont on a supprimé toutes les lignes est bien enregistré vide.
            return '<div class="col-12 mb-3"><div class="form-label fw-bold">' . $label . '</div>'
                . '<input type="hidden" name="' . htmlescape($name) . '" value="">'
                . self::renderTable($field, is_array($value) ? $value : []) . $help . '</div>';
        }
        $col = $field['type'] === 'textarea' ? 'col-12' : 'col-md-6 col-lg-4';
        return '<div class="' . $col . ' mb-3"><label class="form-label" for="' . htmlescape($id) . '">' . $label . '</label>'
            . self::renderInput($field, $name, $value, $id) . $help . '</div>';
    }

    /** @param array<string, mixed> $field */
    private static function renderInput(array $field, string $name, mixed $value, string $id, bool $small = false): string
    {
        $value = $value === null ? '' : (string) $value;
        $size  = $small ? ' form-control-sm' : '';
        $ph    = isset($field['placeholder']) ? ' placeholder="' . htmlescape((string) $field['placeholder']) . '"' : '';
        $attrs = ' id="' . htmlescape($id) . '" name="' . htmlescape($name) . '"';

        switch ($field['type']) {
            case 'textarea':
                return '<textarea class="form-control' . $size . '"' . $attrs . ' rows="' . (int) ($field['rows'] ?? 4) . '"' . $ph . '>'
                    . htmlescape($value) . '</textarea>';
            case 'date':
                return '<input type="date" class="form-control' . $size . '"' . $attrs . ' value="' . htmlescape($value) . '">';
            case 'datetime':
                $local = $value !== '' ? substr(str_replace(' ', 'T', $value), 0, 16) : '';
                return '<input type="datetime-local" class="form-control' . $size . '"' . $attrs . ' value="' . htmlescape($local) . '">';
            case 'int':
                return '<input type="number" step="1" class="form-control' . $size . '"' . $attrs . ' value="' . htmlescape($value) . '"' . $ph . '>';
            case 'decimal':
                return '<input type="text" inputmode="decimal" class="form-control' . $size . '"' . $attrs . ' value="' . htmlescape($value) . '"' . $ph . '>';
            case 'select':
                $options = self::options((string) $field['options']);
                if (!empty($field['buttons'])) {
                    return self::renderButtons($options, $name, $value, $id);
                }
                $select = '<select class="form-select' . ($small ? ' form-select-sm' : '') . '"' . $attrs . '><option value="">—</option>';
                foreach ($options as $key => $label) {
                    $select .= '<option value="' . htmlescape((string) $key) . '"' . ((string) $key === $value ? ' selected' : '') . '>'
                        . htmlescape($label) . '</option>';
                }
                return $select . '</select>';
            default:
                return '<input type="text" class="form-control' . $size . '"' . $attrs . ' value="' . htmlescape($value) . '"' . $ph . '>';
        }
    }

    /**
     * Résultat « en un clic » : groupe de boutons radio.
     *
     * @param array<string, string> $options
     */
    private static function renderButtons(array $options, string $name, string $value, string $id): string
    {
        $colors = ['ok' => 'success', 'watch' => 'warning', 'ko' => 'danger', 'na' => 'secondary'];
        $html   = '<div class="btn-group btn-group-sm flex-wrap" role="group">';
        foreach ($options as $key => $label) {
            $rid   = $id . '_' . $key;
            $html .= '<input type="radio" class="btn-check" name="' . htmlescape($name) . '" id="' . htmlescape($rid) . '" value="'
                . htmlescape((string) $key) . '" autocomplete="off"' . ((string) $key === $value ? ' checked' : '') . '>'
                . '<label class="btn btn-outline-' . ($colors[$key] ?? 'secondary') . '" for="' . htmlescape($rid) . '">' . htmlescape($label) . '</label>';
        }
        return $html . '</div>';
    }

    /**
     * Tableau éditable : lignes existantes + modèle de ligne pour l'ajout en JS.
     *
     * @param array<string, mixed> $field
     * @param array<mixed>         $rows
     */
    private static function renderTable(array $field, array $rows): string
    {
        $key  = (string) $field['key'];
        $max  = (int) ($field['max'] ?? self::TABLE_MAX);
        $html = '<div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-1" data-rapport-table="'
            . htmlescape($key) . '" data-rapport-max="' . $max . '"><thead class="table-light"><tr>';
        foreach ($field['columns'] as $column) {
            $style = isset($column['width']) ? ' style="width:' . htmlescape((string) $column['width']) . '"' : '';
            $html .= '<th' . $style . '>' . htmlescape($column['label']) . '</th>';
        }
        $html .= '<th style="width:2.5rem"></th></tr></thead><tbody>';
        foreach (array_values($rows) as $index => $row) {
            $html .= self::renderRow($field, (string) $index, is_array($row) ? $row : []);
        }
        $html .= '</tbody></table>';
        $html .= '<template data-rapport-template="' . htmlescape($key) . '">' . self::renderRow($field, '__INDEX__', []) . '</template>';
        $html .= '</div><button type="button" class="btn btn-sm btn-outline-secondary" data-rapport-add="' . htmlescape($key) . '">'
            . '<i class="ti ti-plus me-1"></i>' . htmlescape(__('Ajouter une ligne', 'rapport')) . '</button>';
        return $html;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $row
     */
    private static function renderRow(array $field, string $index, array $row): string
    {
        $html = '<tr>';
        foreach ($field['columns'] as $column) {
            $name  = sprintf('data[%s][%s][%s]', $field['key'], $index, $column['key']);
            $id    = sprintf('rapport_%s_%s_%s', $field['key'], $index, $column['key']);
            $html .= '<td>' . self::renderInput($column, $name, $row[$column['key']] ?? '', $id, true) . '</td>';
        }
        return $html . '<td class="text-center"><button type="button" class="btn btn-sm btn-ghost-danger" data-rapport-del title="'
            . htmlescape(__('Supprimer la ligne', 'rapport')) . '"><i class="ti ti-x"></i></button></td></tr>';
    }

    /** Ajout et suppression de lignes des tableaux (une seule fois par page). */
    private static function tableEditorScript(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        return Html::scriptBlock(<<<'JS'
            document.addEventListener('click', function (event) {
                var add = event.target.closest('[data-rapport-add]');
                if (add) {
                    var key = add.getAttribute('data-rapport-add');
                    var table = document.querySelector('table[data-rapport-table="' + key + '"]');
                    var template = document.querySelector('template[data-rapport-template="' + key + '"]');
                    if (!table || !template) { return; }
                    var max = parseInt(table.getAttribute('data-rapport-max'), 10) || 300;
                    if (table.tBodies[0].rows.length >= max) { return; }
                    var index = 'n' + Date.now() + Math.floor(Math.random() * 1000);
                    table.tBodies[0].insertAdjacentHTML('beforeend', template.innerHTML.replace(/__INDEX__/g, index));
                    return;
                }
                var del = event.target.closest('[data-rapport-del]');
                if (del) {
                    var row = del.closest('tr');
                    if (row && row.parentNode.tagName === 'TBODY') { row.remove(); }
                }
            });
        JS);
    }
}
