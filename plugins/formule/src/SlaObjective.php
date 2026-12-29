<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use Calendar;
use CalendarSegment;
use CommonGLPI;
use ContractType;
use Html;
use Rule;
use RuleAction;
use RuleCriteria;
use RuleTicket;
use Session;
use SLA;
use SLM;

/**
 * Onglet « Objectifs SLA » d'un SLA (niveau de service GLPI).
 *
 * On y règle, comme dans l'application Aptitude :
 *  - la couverture : 8x5 (horaires, pause et jours ouvrés, 5 jours au plus) ou 24x7 ;
 *  - la grille P1–P4 : délai de réponse, délai d'intervention, délai de résolution.
 *
 * À l'enregistrement, le plugin tient à jour ce que GLPI utilise vraiment :
 *  - le calendrier « Couverture <SLA> » (8x5) ou aucun calendrier (24x7) ;
 *  - un SLA GLPI par priorité et par délai : « Temps de prise en charge » pour le
 *    délai de réponse, « Temps de résolution » pour le délai de résolution ;
 *  - une règle métier par formule et par priorité, qui pose ces deux SLA sur le
 *    ticket (à l'ouverture et quand la priorité change).
 * Le délai d'intervention n'a pas d'équivalent dans GLPI : il est seulement enregistré.
 */
class SlaObjective extends CommonGLPI
{
    public const COVERAGE_8X5  = '8x5';
    public const COVERAGE_24X7 = '24x7';

    /** Nombre maximal de jours ouvrés d'une couverture 8x5. */
    public const MAX_DAYS = 5;

    public const RESPONSE     = 'response';
    public const INTERVENTION = 'intervention';
    public const RESOLUTION   = 'resolution';

    /** Délais de la grille, dans l'ordre des colonnes. */
    public const KINDS = [self::RESPONSE, self::INTERVENTION, self::RESOLUTION];

    /** Unités proposées (valeurs de definition_time des SLA GLPI). */
    public const UNITS = ['minute', 'hour', 'day'];

    /** Niveaux de la grille. */
    public const LEVELS = [1, 2, 3, 4];

    /**
     * Priorité GLPI => niveau de la grille.
     * P1 = très haute (5) ou majeure (6), P2 = haute, P3 = moyenne, P4 = basse ou très basse.
     */
    public const PRIORITY_LEVELS = [6 => 1, 5 => 1, 4 => 2, 3 => 3, 2 => 4, 1 => 4];

    /**
     * Nom des priorités dans le nom des règles générées : fixe, quelle que soit la langue
     * de la session qui enregistre (la console d'installation est en anglais).
     */
    private const PRIORITY_NAMES = [
        6 => 'majeure',
        5 => 'très haute',
        4 => 'haute',
        3 => 'moyenne',
        2 => 'basse',
        1 => 'très basse',
    ];

    /** Jours GLPI (0 = dimanche) dans l'ordre d'affichage, lundi d'abord. */
    private const DAY_ORDER = [1, 2, 3, 4, 5, 6, 0];

    private const DEFAULT_BEGIN = '08:00';
    private const DEFAULT_END   = '17:00';
    private const DEFAULT_DAYS  = [1, 2, 3, 4, 5];

    /**
     * Grille de départ : celle de l'application Aptitude, identique pour toutes les formules.
     *
     * @var array<int, array<string, array{0: int, 1: string}>>
     */
    private const DEFAULT_GRID = [
        1 => [self::RESPONSE => [30, 'minute'], self::INTERVENTION => [2, 'hour'], self::RESOLUTION => [2, 'hour']],
        2 => [self::RESPONSE => [30, 'minute'], self::INTERVENTION => [3, 'hour'], self::RESOLUTION => [4, 'hour']],
        3 => [self::RESPONSE => [2, 'hour'],    self::INTERVENTION => [4, 'hour'], self::RESOLUTION => [8, 'hour']],
        4 => [self::RESPONSE => [4, 'hour'],    self::INTERVENTION => [8, 'hour'], self::RESOLUTION => [24, 'hour']],
    ];

    private const SETTINGS_TABLE = 'glpi_plugin_formule_slmcoverages';
    private const TARGETS_TABLE  = 'glpi_plugin_formule_slatargets';
    private const RULES_TABLE    = 'glpi_plugin_formule_slarules';

    public static function getTypeName($nb = 0)
    {
        return __('Objectifs SLA', 'formule');
    }

    public static function getIcon()
    {
        return 'ti ti-clock-check';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof SLM || $item->isNewItem() || !SLM::canView()) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(1), 0, $item::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof SLM) {
            self::showForSlm($item);
        }
        return true;
    }

    // ---------------------------------------------------------------------
    // Libellés
    // ---------------------------------------------------------------------

    public static function getKindLabel(string $kind): string
    {
        return match ($kind) {
            self::RESPONSE     => __('Délai de réponse', 'formule'),
            self::INTERVENTION => __('Délai d\'intervention', 'formule'),
            default            => __('Délai de résolution', 'formule'),
        };
    }

    /**
     * @return array<string, string>
     */
    private static function getUnitLabels(): array
    {
        return [
            'minute' => __('min', 'formule'),
            'hour'   => __('h', 'formule'),
            'day'    => __('jours', 'formule'),
        ];
    }

    /**
     * @return array<int, string> jour GLPI => abréviation, lundi d'abord
     */
    private static function getDayLabels(): array
    {
        $labels = [
            1 => __('Lun', 'formule'),
            2 => __('Mar', 'formule'),
            3 => __('Mer', 'formule'),
            4 => __('Jeu', 'formule'),
            5 => __('Ven', 'formule'),
            6 => __('Sam', 'formule'),
            0 => __('Dim', 'formule'),
        ];
        $ordered = [];
        foreach (self::DAY_ORDER as $day) {
            $ordered[$day] = $labels[$day];
        }
        return $ordered;
    }

    /**
     * Délai de la grille, pour l'affichage : « 30 min », « 4 h », « 1 jour », « — » s'il n'est pas défini.
     *
     * @param array{number: ?int, unit: string, slas_id: int} $target
     */
    public static function formatDelay(array $target): string
    {
        if ($target['number'] === null) {
            return '—';
        }
        $unit = $target['unit'] === 'day' && $target['number'] < 2
            ? __('jour', 'formule')
            : self::getUnitLabels()[$target['unit']];
        return $target['number'] . ' ' . $unit;
    }

    /**
     * Heures d'intervention d'une couverture : « 24 h sur 24, 7 jours sur 7 », ou
     * « Lun, Mar, Mer, Jeu, Ven, de 08:00 à 17:00, pause de 12:00 à 13:00 ».
     *
     * @param array{coverage: string, begin: string, end: string, break_begin: string, break_end: string, days: int[]} $settings
     */
    public static function describeHours(array $settings): string
    {
        if ($settings['coverage'] !== self::COVERAGE_8X5) {
            return __('24 h sur 24, 7 jours sur 7', 'formule');
        }
        $days = array_intersect_key(self::getDayLabels(), array_flip($settings['days']));
        $hours = sprintf(__('%1$s, de %2$s à %3$s', 'formule'), implode(', ', $days), $settings['begin'], $settings['end']);
        return $settings['break_begin'] === ''
            ? $hours
            : sprintf(__('%1$s, pause de %2$s à %3$s', 'formule'), $hours, $settings['break_begin'], $settings['break_end']);
    }

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * Couverture d'un SLA, valeurs par défaut si elle n'a jamais été enregistrée.
     * Pause : deux heures « HH:MM », ou deux chaînes vides s'il n'y en a pas.
     *
     * @return array{coverage: string, begin: string, end: string, break_begin: string, break_end: string, days: int[], calendars_id: int, exists: bool}
     */
    public static function getSettings(int $slms_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'FROM'  => self::SETTINGS_TABLE,
            'WHERE' => ['slms_id' => $slms_id],
            'LIMIT' => 1,
        ])->current();

        if (!$row) {
            return [
                'coverage'     => self::coverageFromSlmCalendar($slms_id),
                'begin'        => self::DEFAULT_BEGIN,
                'end'          => self::DEFAULT_END,
                'break_begin'  => '',
                'break_end'    => '',
                'days'         => self::DEFAULT_DAYS,
                'calendars_id' => 0,
                'exists'       => false,
            ];
        }

        $days = array_values(array_filter(
            array_map('intval', explode(',', (string) $row['days'])),
            static fn(int $day): bool => $day >= 0 && $day <= 6
        ));

        return [
            'coverage'     => $row['coverage'] === self::COVERAGE_8X5 ? self::COVERAGE_8X5 : self::COVERAGE_24X7,
            'begin'        => substr((string) $row['begin'], 0, 5),
            'end'          => substr((string) $row['end'], 0, 5),
            'break_begin'  => substr((string) $row['break_begin'], 0, 5),
            'break_end'    => substr((string) $row['break_end'], 0, 5),
            'days'         => $days,
            'calendars_id' => (int) $row['calendars_id'],
            'exists'       => true,
        ];
    }

    /**
     * SLA déjà configuré à la main : un calendrier vaut 8x5, aucun vaut 24x7.
     */
    private static function coverageFromSlmCalendar(int $slms_id): string
    {
        $slm = new SLM();
        if ($slm->getFromDB($slms_id) && ((int) $slm->fields['calendars_id'] > 0 || !empty($slm->fields['use_ticket_calendar']))) {
            return self::COVERAGE_8X5;
        }
        return self::COVERAGE_24X7;
    }

    /**
     * Grille P1–P4 d'un SLA ; grille de départ si elle n'a jamais été enregistrée.
     *
     * @return array<int, array<string, array{number: ?int, unit: string, slas_id: int}>>
     */
    public static function getGrid(int $slms_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $grid = [];
        $rows = $DB->request(['FROM' => self::TARGETS_TABLE, 'WHERE' => ['slms_id' => $slms_id]]);
        if (count($rows) === 0) {
            foreach (self::DEFAULT_GRID as $level => $kinds) {
                foreach ($kinds as $kind => [$number, $unit]) {
                    $grid[$level][$kind] = ['number' => $number, 'unit' => $unit, 'slas_id' => 0];
                }
            }
            return $grid;
        }

        foreach (self::LEVELS as $level) {
            foreach (self::KINDS as $kind) {
                $grid[$level][$kind] = ['number' => null, 'unit' => 'hour', 'slas_id' => 0];
            }
        }
        foreach ($rows as $row) {
            $level = (int) $row['priority'];
            $kind  = (string) $row['kind'];
            if (!isset($grid[$level][$kind])) {
                continue;
            }
            $grid[$level][$kind] = [
                'number'  => $row['number_time'] === null ? null : (int) $row['number_time'],
                'unit'    => in_array($row['definition_time'], self::UNITS, true) ? (string) $row['definition_time'] : 'hour',
                'slas_id' => (int) $row['slas_id'],
            ];
        }
        return $grid;
    }

    public static function getCoverage(int $slms_id): string
    {
        return self::getSettings($slms_id)['coverage'];
    }

    // ---------------------------------------------------------------------
    // Affichage
    // ---------------------------------------------------------------------

    public static function showForSlm(SLM $slm): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $slms_id  = $slm->getID();
        $canedit  = $slm->can($slms_id, UPDATE);
        $disabled = $canedit ? '' : ' disabled';
        $settings = self::getSettings($slms_id);
        $grid     = self::getGrid($slms_id);
        $uid      = 'formule_sla_' . $slms_id . '_' . mt_rand();
        $is_8x5   = $settings['coverage'] === self::COVERAGE_8X5;

        echo '<form method="post" id="' . $uid . '" class="formule-sla p-2" action="'
            . htmlescape($CFG_GLPI['root_doc'] . '/plugins/formule/front/slaobjective.form.php') . '">';
        echo Html::hidden('slms_id', ['value' => $slms_id]);

        // Couverture.
        echo '<div class="d-flex flex-wrap align-items-center gap-3 mb-3">';
        echo '<span class="fw-bold formule-sla-label" id="' . $uid . '_cov">' . htmlescape(__('Couverture', 'formule')) . '</span>';
        echo '<div class="btn-group" role="group" aria-labelledby="' . $uid . '_cov">';
        foreach ([self::COVERAGE_8X5, self::COVERAGE_24X7] as $coverage) {
            $id = $uid . '_' . str_replace('x', '_', $coverage);
            echo '<input type="radio" class="btn-check" name="coverage" id="' . $id . '" value="' . $coverage . '" autocomplete="off"'
                . ($settings['coverage'] === $coverage ? ' checked' : '') . $disabled . '>';
            echo '<label class="btn btn-outline-primary px-4" for="' . $id . '">' . $coverage . '</label>';
        }
        echo '</div></div>';

        // Horaires et jours ouvrés (8x5 seulement).
        echo '<div class="formule-sla-hours border rounded p-3 mb-4"' . ($is_8x5 ? '' : ' hidden') . '>';
        echo '<div class="d-flex flex-wrap align-items-center gap-3 mb-2">';
        echo '<span class="fw-medium formule-sla-label">' . htmlescape(__('Horaires ouvrés', 'formule')) . '</span>';
        echo '<label class="form-label m-0" for="' . $uid . '_begin">' . htmlescape(__('De', 'formule')) . '</label>';
        echo '<input type="time" class="form-control w-auto" id="' . $uid . '_begin" name="begin" value="' . htmlescape($settings['begin']) . '"' . $disabled . '>';
        echo '<label class="form-label m-0" for="' . $uid . '_end">' . htmlescape(__('à', 'formule')) . '</label>';
        echo '<input type="time" class="form-control w-auto" id="' . $uid . '_end" name="end" value="' . htmlescape($settings['end']) . '"' . $disabled . '>';
        echo '</div>';
        // Pause : même présentation, facultative.
        echo '<div class="d-flex flex-wrap align-items-center gap-3 mb-2" role="group" aria-labelledby="' . $uid . '_break">';
        echo '<span class="fw-medium formule-sla-label" id="' . $uid . '_break">' . htmlescape(__('Pause', 'formule')) . '</span>';
        echo '<label class="form-label m-0" for="' . $uid . '_break_begin">' . htmlescape(__('De', 'formule')) . '</label>';
        echo '<input type="time" class="form-control w-auto" id="' . $uid . '_break_begin" name="break_begin" value="' . htmlescape($settings['break_begin']) . '"' . $disabled . '>';
        echo '<label class="form-label m-0" for="' . $uid . '_break_end">' . htmlescape(__('à', 'formule')) . '</label>';
        echo '<input type="time" class="form-control w-auto" id="' . $uid . '_break_end" name="break_end" value="' . htmlescape($settings['break_end']) . '"' . $disabled . '>';
        echo '<span class="text-muted">' . htmlescape(__('Non comptée dans les délais. Laissez vide s\'il n\'y en a pas.', 'formule')) . '</span>';
        echo '</div>';
        echo '<fieldset class="d-flex flex-wrap align-items-center gap-3 m-0">';
        echo '<legend class="fw-medium formule-sla-label float-none w-auto fs-4 m-0">' . htmlescape(__('Jours ouvrés', 'formule')) . '</legend>';
        foreach (self::getDayLabels() as $day => $label) {
            $id = $uid . '_day' . $day;
            echo '<div class="form-check form-check-inline m-0">';
            echo '<input class="form-check-input" type="checkbox" name="days[]" id="' . $id . '" value="' . $day . '"'
                . (in_array($day, $settings['days'], true) ? ' checked' : '') . $disabled . '>';
            echo '<label class="form-check-label" for="' . $id . '">' . htmlescape($label) . '</label>';
            echo '</div>';
        }
        echo '</fieldset>';
        echo '</div>';

        // Grille P1–P4.
        echo '<h3 class="h4 mb-2">' . htmlescape(__('Délais par priorité', 'formule')) . '</h3>';
        echo '<div class="table-responsive border rounded mb-3">';
        echo '<table class="table table-vcenter mb-0 formule-sla-grid">';
        echo '<thead><tr><th scope="col">' . htmlescape(__('Priorité', 'formule')) . '</th>';
        foreach (self::KINDS as $kind) {
            echo '<th scope="col">' . htmlescape(self::getKindLabel($kind)) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach (self::LEVELS as $level) {
            echo '<tr><th scope="row" class="fw-bold">P' . $level . '</th>';
            foreach (self::KINDS as $kind) {
                $cell  = $grid[$level][$kind];
                $name  = 'grid[' . $level . '][' . $kind . ']';
                $label = sprintf('P%d, %s', $level, mb_strtolower(self::getKindLabel($kind)));
                echo '<td><div class="d-flex gap-2">';
                echo '<input type="number" min="0" step="1" class="form-control formule-sla-number" name="' . $name . '[number]" value="'
                    . htmlescape($cell['number'] === null ? '' : (string) $cell['number']) . '" aria-label="' . htmlescape($label) . '"' . $disabled . '>';
                echo '<select class="form-select w-auto" name="' . $name . '[unit]" aria-label="' . htmlescape(sprintf(__('%s, unité', 'formule'), $label)) . '"' . $disabled . '>';
                foreach (self::getUnitLabels() as $unit => $unit_label) {
                    echo '<option value="' . $unit . '"' . ($cell['unit'] === $unit ? ' selected' : '') . '>' . htmlescape($unit_label) . '</option>';
                }
                echo '</select></div></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';

        if ($canedit) {
            echo '<button type="submit" name="save" class="btn btn-primary">'
                . '<i class="ti ti-device-floppy me-1"></i>' . htmlescape(_x('button', 'Save')) . '</button>';
        }
        Html::closeForm();

        // 8x5 : horaires visibles et 5 jours cochés au plus. 24x7 : horaires masqués.
        $max      = self::MAX_DAYS;
        $editable = $canedit ? 'true' : 'false';
        echo Html::scriptBlock(<<<JS
            (function () {
                const form = document.getElementById('{$uid}');
                if (!form) {
                    return;
                }
                const editable = {$editable};
                const hours = form.querySelector('.formule-sla-hours');
                const days = Array.from(form.querySelectorAll('input[name="days[]"]'));
                const refresh = () => {
                    const coverage = form.querySelector('input[name="coverage"]:checked');
                    const is8x5 = coverage !== null && coverage.value === '8x5';
                    hours.hidden = !is8x5;
                    if (!editable) {
                        return;
                    }
                    const full = days.filter((day) => day.checked).length >= {$max};
                    days.forEach((day) => {
                        day.disabled = !day.checked && full;
                    });
                };
                form.addEventListener('change', refresh);
                refresh();
            })();
JS);
    }

    // ---------------------------------------------------------------------
    // Enregistrement
    // ---------------------------------------------------------------------

    public static function handlePost(array $post): bool
    {
        $slms_id = (int) ($post['slms_id'] ?? 0);
        $slm = new SLM();
        if (!$slm->getFromDB($slms_id) || !$slm->can($slms_id, UPDATE)) {
            Session::addMessageAfterRedirect(__('SLA introuvable ou non modifiable.', 'formule'), false, ERROR);
            return false;
        }

        $coverage = ($post['coverage'] ?? '') === self::COVERAGE_8X5 ? self::COVERAGE_8X5 : self::COVERAGE_24X7;
        $settings = self::getSettings($slms_id);
        $settings['coverage'] = $coverage;

        if ($coverage === self::COVERAGE_8X5) {
            $begin = (string) ($post['begin'] ?? '');
            $end   = (string) ($post['end'] ?? '');
            if (!self::isTime($begin) || !self::isTime($end) || $begin >= $end) {
                Session::addMessageAfterRedirect(__('Horaires ouvrés invalides : l\'heure de début doit précéder l\'heure de fin.', 'formule'), false, ERROR);
                return false;
            }
            $break_begin = (string) ($post['break_begin'] ?? '');
            $break_end   = (string) ($post['break_end'] ?? '');
            if (
                ($break_begin !== '' || $break_end !== '')
                && (!self::isTime($break_begin) || !self::isTime($break_end)
                    || $break_begin <= $begin || $break_begin >= $break_end || $break_end >= $end)
            ) {
                Session::addMessageAfterRedirect(__('Pause invalide : saisissez son début et sa fin, à l\'intérieur des horaires ouvrés (ou laissez les deux vides).', 'formule'), false, ERROR);
                return false;
            }
            $days = array_values(array_unique(array_filter(
                array_map('intval', (array) ($post['days'] ?? [])),
                static fn(int $day): bool => $day >= 0 && $day <= 6
            )));
            if ($days === []) {
                Session::addMessageAfterRedirect(__('Cochez au moins un jour ouvré.', 'formule'), false, ERROR);
                return false;
            }
            if (count($days) > self::MAX_DAYS) {
                Session::addMessageAfterRedirect(sprintf(__('Une couverture 8x5 compte %d jours ouvrés au plus.', 'formule'), self::MAX_DAYS), false, ERROR);
                return false;
            }
            $settings['begin'] = $begin;
            $settings['end']   = $end;
            $settings['days']  = $days;
            $settings['break_begin'] = $break_begin;
            $settings['break_end']   = $break_end;
        }

        $grid = self::getGrid($slms_id);
        foreach (self::LEVELS as $level) {
            foreach (self::KINDS as $kind) {
                $cell   = (array) ($post['grid'][$level][$kind] ?? []);
                $number = trim((string) ($cell['number'] ?? ''));
                $unit   = (string) ($cell['unit'] ?? 'hour');
                if ($number !== '' && !ctype_digit($number)) {
                    Session::addMessageAfterRedirect(
                        sprintf(__('P%1$d, %2$s : saisissez un nombre entier (ou laissez vide).', 'formule'), $level, mb_strtolower(self::getKindLabel($kind))),
                        false,
                        ERROR
                    );
                    return false;
                }
                $grid[$level][$kind]['number'] = $number === '' || (int) $number === 0 ? null : (int) $number;
                $grid[$level][$kind]['unit']   = in_array($unit, self::UNITS, true) ? $unit : 'hour';
            }
        }

        self::store($slm, $settings, $grid);
        Session::addMessageAfterRedirect(__('Objectifs SLA enregistrés : SLA et règles métier mis à jour.', 'formule'));
        return true;
    }

    /**
     * Enregistre couverture et grille, puis met à jour calendrier, SLA et règles.
     *
     * @param array{coverage: string, begin: string, end: string, break_begin: string, break_end: string, days: int[], calendars_id: int, exists: bool} $settings
     * @param array<int, array<string, array{number: ?int, unit: string, slas_id: int}>> $grid
     */
    public static function store(SLM $slm, array $settings, array $grid): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $slms_id = $slm->getID();

        $settings['calendars_id'] = self::syncCalendar($slm, $settings);

        $row = [
            'coverage'     => $settings['coverage'],
            'begin'        => $settings['begin'] . ':00',
            'end'          => $settings['end'] . ':00',
            'break_begin'  => $settings['break_begin'] === '' ? null : $settings['break_begin'] . ':00',
            'break_end'    => $settings['break_end'] === '' ? null : $settings['break_end'] . ':00',
            'days'         => implode(',', $settings['days']),
            'calendars_id' => $settings['calendars_id'],
            'date_mod'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];
        if (countElementsInTable(self::SETTINGS_TABLE, ['slms_id' => $slms_id]) > 0) {
            $DB->update(self::SETTINGS_TABLE, $row, ['slms_id' => $slms_id]);
        } else {
            $DB->insert(self::SETTINGS_TABLE, $row + ['slms_id' => $slms_id, 'date_creation' => $row['date_mod']]);
        }

        $grid = self::syncSlas($slm, $grid);

        $DB->delete(self::TARGETS_TABLE, ['slms_id' => $slms_id]);
        foreach ($grid as $level => $kinds) {
            foreach ($kinds as $kind => $cell) {
                $DB->insert(self::TARGETS_TABLE, [
                    'slms_id'         => $slms_id,
                    'priority'        => $level,
                    'kind'            => $kind,
                    'number_time'     => $cell['number'],
                    'definition_time' => $cell['unit'],
                    'slas_id'         => $cell['slas_id'],
                ]);
            }
        }

        self::syncRulesForSlm($slms_id);
    }

    /**
     * Grille de départ de la formule, appliquée une fois (installation).
     */
    public static function initialize(SLM $slm, string $coverage): void
    {
        $settings = self::getSettings($slm->getID());
        if ($settings['exists']) {
            return;
        }
        $settings['coverage'] = $coverage;
        self::store($slm, $settings, self::getGrid($slm->getID()));
    }

    // ---------------------------------------------------------------------
    // Calendrier
    // ---------------------------------------------------------------------

    private static function isTime(string $value): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    /**
     * Le moment tombe-t-il dans la pause de la couverture qui tient ce calendrier ?
     */
    public static function isBreak(int $calendars_id, int $timestamp): bool
    {
        $time = date('H:i:s', $timestamp);
        return $calendars_id > 0 && countElementsInTable(self::SETTINGS_TABLE, [
            'calendars_id' => $calendars_id,
            'coverage'     => self::COVERAGE_8X5,
            'break_begin'  => ['<=', $time],
            'break_end'    => ['>=', $time],
            // « 1,2,3,4,5 » : un chiffre par jour, 0 = dimanche.
            'days'         => ['LIKE', '%' . date('w', $timestamp) . '%'],
        ]) > 0;
    }

    /**
     * 8x5 : calendrier « Couverture <SLA> » tenu à jour et posé sur le SLA.
     * 24x7 : aucun calendrier sur le SLA (le calendrier gardé n'est plus utilisé).
     *
     * @return int id du calendrier tenu par le plugin (0 s'il n'y en a pas encore)
     */
    private static function syncCalendar(SLM $slm, array $settings): int
    {
        $calendars_id = (int) $settings['calendars_id'];

        if ($settings['coverage'] === self::COVERAGE_8X5) {
            $calendar = new Calendar();
            $name = sprintf(__('Couverture %s', 'formule'), $slm->fields['name']);
            if ($calendars_id > 0 && $calendar->getFromDB($calendars_id)) {
                if ($calendar->fields['name'] !== $name) {
                    $calendar->update(['id' => $calendars_id, 'name' => $name]);
                }
            } else {
                $calendars_id = (int) $calendar->add([
                    'name'         => $name,
                    'entities_id'  => (int) $slm->fields['entities_id'],
                    'is_recursive' => 1,
                    'comment'      => __('Tenu à jour par le plugin Formules depuis l\'onglet « Objectifs SLA ».', 'formule'),
                ]);
            }

            if ($calendars_id > 0) {
                $segment = new CalendarSegment();
                $segment->deleteByCriteria(['calendars_id' => $calendars_id], true);
                // Avec une pause, chaque jour a deux plages : GLPI ne décompte pas ce qui les sépare.
                $ranges = $settings['break_begin'] === ''
                    ? [[$settings['begin'], $settings['end']]]
                    : [[$settings['begin'], $settings['break_begin']], [$settings['break_end'], $settings['end']]];
                foreach ($settings['days'] as $day) {
                    foreach ($ranges as [$begin, $end]) {
                        $segment->add([
                            'calendars_id' => $calendars_id,
                            'entities_id'  => (int) $slm->fields['entities_id'],
                            'is_recursive' => 1,
                            'day'          => $day,
                            'begin'        => $begin . ':00',
                            'end'          => $end . ':00',
                        ]);
                    }
                }
            }
            $target = $calendars_id;
        } else {
            $target = 0;
        }

        if ((int) $slm->fields['calendars_id'] !== $target || !empty($slm->fields['use_ticket_calendar'])) {
            // Le SLM recopie son calendrier sur chacun de ses SLA.
            $slm->update(['id' => $slm->getID(), 'calendars_id' => $target]);
            $slm->getFromDB($slm->getID());
        }

        return $calendars_id;
    }

    // ---------------------------------------------------------------------
    // SLA GLPI
    // ---------------------------------------------------------------------

    /**
     * Un SLA GLPI par priorité : délai de réponse = « Temps de prise en charge »,
     * délai de résolution = « Temps de résolution ». Case vide = SLA supprimé.
     *
     * @param array<int, array<string, array{number: ?int, unit: string, slas_id: int}>> $grid
     * @return array<int, array<string, array{number: ?int, unit: string, slas_id: int}>>
     */
    private static function syncSlas(SLM $slm, array $grid): array
    {
        $types = [self::RESPONSE => SLM::TTO, self::RESOLUTION => SLM::TTR];

        foreach ($grid as $level => $kinds) {
            foreach ($types as $kind => $type) {
                $cell = $kinds[$kind];
                $sla  = new SLA();
                $has  = $cell['slas_id'] > 0 && $sla->getFromDB($cell['slas_id']);

                if ($cell['number'] === null) {
                    if ($has) {
                        $sla->delete(['id' => $cell['slas_id']], true);
                    }
                    $grid[$level][$kind]['slas_id'] = 0;
                    continue;
                }

                $fields = [
                    'name'            => sprintf('%s – P%d – %s', $slm->fields['name'], $level, self::getKindLabel($kind)),
                    'type'            => $type,
                    'number_time'     => $cell['number'],
                    'definition_time' => $cell['unit'],
                ];
                if ($has) {
                    $sla->update(['id' => $cell['slas_id']] + $fields);
                } else {
                    $grid[$level][$kind]['slas_id'] = (int) $sla->add($fields + [
                        'slms_id'            => $slm->getID(),
                        'entities_id'        => (int) $slm->fields['entities_id'],
                        'is_recursive'       => (int) $slm->fields['is_recursive'],
                        'end_of_working_day' => 0,
                        'comment'            => __('Tenu à jour par le plugin Formules depuis l\'onglet « Objectifs SLA ».', 'formule'),
                    ]);
                }
            }
        }
        return $grid;
    }

    // ---------------------------------------------------------------------
    // Règles métier des tickets
    // ---------------------------------------------------------------------

    public static function syncRulesForSlm(int $slms_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (
            $DB->request([
                'SELECT' => 'contracttypes_id',
                'FROM'   => Formula::getTable(),
                'WHERE'  => ['slms_id' => $slms_id],
            ]) as $row
        ) {
            self::syncRulesForFormula((int) $row['contracttypes_id']);
        }
    }

    /**
     * Règles « SLA <formule> – P<n> » : formule du contrat ET priorité → SLA du ticket.
     * Une règle par valeur de priorité GLPI (P1 = très haute ou majeure, P4 = basse ou très basse).
     */
    public static function syncRulesForFormula(int $contracttypes_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $formula = Formula::getForContractType($contracttypes_id);
        $type    = new ContractType();
        $slms_id = $formula !== null ? (int) $formula['slms_id'] : 0;
        $grid    = $slms_id > 0 && $type->getFromDB($contracttypes_id) ? self::getStoredSlaIds($slms_id) : [];

        $existing = [];
        foreach ($DB->request(['FROM' => self::RULES_TABLE, 'WHERE' => ['contracttypes_id' => $contracttypes_id]]) as $row) {
            $existing[(int) $row['priority']] = (int) $row['rules_id'];
        }

        foreach (self::PRIORITY_LEVELS as $priority => $level) {
            $tto = (int) ($grid[$level][self::RESPONSE] ?? 0);
            $ttr = (int) ($grid[$level][self::RESOLUTION] ?? 0);
            $rules_id = $existing[$priority] ?? 0;

            if ($tto === 0 && $ttr === 0) {
                if ($rules_id > 0) {
                    (new RuleTicket())->delete(['id' => $rules_id], true);
                    $DB->delete(self::RULES_TABLE, ['contracttypes_id' => $contracttypes_id, 'priority' => $priority]);
                }
                continue;
            }

            $rules_id = self::saveRule($rules_id, [
                'name'    => sprintf('SLA %1$s – P%2$d (%3$s)', $type->fields['name'], $level, self::PRIORITY_NAMES[$priority]),
                'comment' => 'Créée par le plugin Formules depuis l\'onglet « Objectifs SLA » du SLA : modifiez les délais là-bas, pas ici.',
            ], [
                [Coverage::RULE_CRITERION, $contracttypes_id],
                ['priority', $priority],
            ], array_filter(['slas_id_tto' => $tto, 'slas_id_ttr' => $ttr]));

            if (!isset($existing[$priority])) {
                $DB->insert(self::RULES_TABLE, [
                    'contracttypes_id' => $contracttypes_id,
                    'priority'         => $priority,
                    'rules_id'         => $rules_id,
                ]);
            } elseif ($existing[$priority] !== $rules_id) {
                $DB->update(self::RULES_TABLE, ['rules_id' => $rules_id], ['contracttypes_id' => $contracttypes_id, 'priority' => $priority]);
            }
        }
    }

    /**
     * @return array<int, array<string, int>> niveau => délai => id du SLA GLPI
     */
    private static function getStoredSlaIds(int $slms_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach (
            $DB->request([
                'FROM'  => self::TARGETS_TABLE,
                'WHERE' => ['slms_id' => $slms_id, 'slas_id' => ['>', 0]],
            ]) as $row
        ) {
            $ids[(int) $row['priority']][(string) $row['kind']] = (int) $row['slas_id'];
        }
        return $ids;
    }

    /** SLA GLPI créé depuis un onglet « Objectifs SLA », et non à la main. */
    public static function isManagedSla(int $slas_id): bool
    {
        return $slas_id > 0 && countElementsInTable(self::TARGETS_TABLE, ['slas_id' => $slas_id]) > 0;
    }

    /**
     * Crée ou remplace une règle métier des tickets (critères et actions refaits).
     *
     * @param array<int, array{0: string, 1: int}> $criteria
     * @param array<string, int>                   $actions champ => id du SLA
     */
    private static function saveRule(int $rules_id, array $fields, array $criteria, array $actions): int
    {
        $rule = new RuleTicket();
        if ($rules_id > 0 && $rule->getFromDB($rules_id)) {
            $rule->update(['id' => $rules_id] + $fields);
            (new RuleCriteria())->deleteByCriteria(['rules_id' => $rules_id], true);
            (new RuleAction())->deleteByCriteria(['rules_id' => $rules_id], true);
        } else {
            $rules_id = (int) $rule->add($fields + [
                'sub_type'     => RuleTicket::class,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'is_active'    => 1,
                'match'        => Rule::AND_MATCHING,
                'condition'    => RuleTicket::ONADD | RuleTicket::ONUPDATE,
            ]);
        }

        foreach ($criteria as [$criterion, $pattern]) {
            (new RuleCriteria())->add([
                'rules_id'  => $rules_id,
                'criteria'  => $criterion,
                'condition' => Rule::PATTERN_IS,
                'pattern'   => $pattern,
            ]);
        }
        foreach ($actions as $field => $value) {
            (new RuleAction())->add([
                'rules_id'    => $rules_id,
                'action_type' => 'assign',
                'field'       => $field,
                'value'       => $value,
            ]);
        }
        return $rules_id;
    }

    // ---------------------------------------------------------------------
    // Nettoyage
    // ---------------------------------------------------------------------

    /**
     * Hook item_purge du SLA GLPI : ses réglages et ses règles disparaissent avec lui.
     */
    public static function cleanForSlm(SLM $slm): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $slms_id = $slm->getID();
        $DB->delete(self::TARGETS_TABLE, ['slms_id' => $slms_id]);
        $DB->delete(self::SETTINGS_TABLE, ['slms_id' => $slms_id]);
        self::syncRulesForSlm($slms_id);
    }
}
