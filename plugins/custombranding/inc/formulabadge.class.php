<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Formule du compte client, dans l'en-tête de chaque page (GLPI 12, plugin formule) :
 * « Assistance 24x7 » ou « Assistance 8x5 », juste à gauche de la cloche (portail
 * self-service moderne) ou du menu utilisateur (interface standard, sans cloche).
 *
 * La couverture vient des contrats en cours de l'entité active : contrat → type de contrat
 * (la formule, plugin formule) → SLA de la formule → couverture 8x5 ou 24x7 de son onglet
 * « Objectifs SLA ». Un contrat est en cours selon la règle du plugin formule : ni supprimé
 * ni modèle, et reconduction tacite, ou sans date de début, ou sans durée, ou pas encore
 * échu. Comptent les contrats de l'entité et ceux de ses entités parentes marqués
 * « sous-entités », sauf l'entité racine (contrats d'Aptitude).
 *
 * Plusieurs contrats de couvertures différentes : les deux s'affichent (24x7 d'abord), le
 * détail de chaque formule est dans l'info-bulle.
 *
 * Transmis à la page par une balise <meta> (hook « add_header_tag », valeurs échappées par
 * GLPI) que lit public/js/formula.js ; style : public/css/formula.css.
 */
class PluginCustombrandingFormulabadge
{
    public const META_NAME = 'custombranding-formula';

    /** Ordre d'affichage des couvertures. */
    private const ORDER = ['24x7', '8x5'];

    /** Jours de la semaine dans l'ordre de l'onglet « Objectifs SLA » (0 = dimanche). */
    private const DAY_ORDER = [1, 2, 3, 4, 5, 6, 0];

    private const FORMULA_CLASS = 'GlpiPlugin\\Formule\\Formula';
    private const SLA_CLASS     = 'GlpiPlugin\\Formule\\SlaObjective';

    /**
     * Balise à ajouter à la page en cours (hook « add_header_tag »), vide si rien à
     * afficher : pas une page, pas un compte client, plugin formule absent, aucun contrat
     * à formule.
     *
     * @return array<int, array{tag: string, properties: array<string, string>}>
     */
    public static function headerTags(): array
    {
        if (!self::isPageRequest() || !PluginCustombrandingClientaccount::isClient() || !self::isFormuleAvailable()) {
            return [];
        }

        $badge = self::forEntity(Session::getActiveEntity());
        $json  = $badge === null ? false : json_encode($badge, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return [];
        }

        return [[
            'tag'        => 'meta',
            'properties' => ['name' => self::META_NAME, 'content' => $json],
        ]];
    }

    /**
     * Couverture des contrats en cours d'une entité.
     *
     * @param int $entities_id
     *
     * @return array{coverages: list<string>, word: string, label: string, details: list<string>}|null
     */
    public static function forEntity(int $entities_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities_id <= 0 || !self::isFormuleAvailable()) {
            return null;
        }

        $entity_criteria = [['glpi_contracts.entities_id' => $entities_id]];
        $ancestors = array_values(array_filter(
            array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id))),
            static function (int $id): bool {
                return $id > 0;
            }
        ));
        if ($ancestors !== []) {
            $entity_criteria[] = ['glpi_contracts.entities_id' => $ancestors, 'glpi_contracts.is_recursive' => 1];
        }

        $formula_class = self::FORMULA_CLASS;
        $sla_class     = self::SLA_CLASS;
        $formulas      = $formula_class::getTable();
        $rows = $DB->request([
            'SELECT'     => [
                'glpi_contracttypes.name AS formula',
                $formulas . '.slms_id',
            ],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_contracts',
            'INNER JOIN' => [
                $formulas => [
                    'ON' => [$formulas => 'contracttypes_id', 'glpi_contracts' => 'contracttypes_id'],
                ],
                'glpi_contracttypes' => [
                    'ON' => ['glpi_contracttypes' => 'id', 'glpi_contracts' => 'contracttypes_id'],
                ],
            ],
            'WHERE'      => [
                'glpi_contracts.is_deleted'  => 0,
                'glpi_contracts.is_template' => 0,
                $formulas . '.slms_id'       => ['>', 0],
                ['OR' => $entity_criteria],
                ['OR' => [
                    'glpi_contracts.renewal'    => 1,
                    'glpi_contracts.begin_date' => null,
                    'glpi_contracts.duration'   => 0,
                    new \Glpi\DBAL\QueryExpression(
                        'DATE_ADD(' . $DB->quoteName('glpi_contracts.begin_date') . ', INTERVAL '
                        . $DB->quoteName('glpi_contracts.duration') . ' MONTH) >= CURDATE()'
                    ),
                ]],
            ],
            'ORDER'      => ['glpi_contracttypes.name'],
        ]);

        $details = [];
        foreach ($rows as $row) {
            $settings = $sla_class::getSettings((int) $row['slms_id']);
            $coverage = $settings['coverage'] === $sla_class::COVERAGE_8X5 ? '8x5' : '24x7';
            $text     = $coverage === '24x7'
                ? __('support 24/7', 'custombranding')
                : sprintf(
                    __('support %1$s, from %2$s to %3$s', 'custombranding'),
                    self::formatDays($settings['days']),
                    $settings['begin'],
                    $settings['end']
                );
            $details[$coverage][] = sprintf(__('%1$s formula: %2$s', 'custombranding'), trim((string) $row['formula']), $text);
        }

        $coverages = array_values(array_filter(self::ORDER, static function (string $coverage) use ($details): bool {
            return isset($details[$coverage]);
        }));
        if ($coverages === []) {
            return null;
        }

        $lines = [];
        foreach ($coverages as $coverage) {
            foreach (array_unique($details[$coverage]) as $line) {
                $lines[] = $line;
            }
        }

        return [
            'coverages' => $coverages,
            'word'      => __('Support', 'custombranding'),
            'label'     => sprintf(__('Support %s', 'custombranding'), implode(' · ', $coverages)),
            'details'   => $lines,
        ];
    }

    /**
     * Jours couverts, en clair : « du lundi au vendredi », « lundi, mercredi et vendredi ».
     *
     * @param int[] $days 0 = dimanche … 6 = samedi
     *
     * @return string
     */
    public static function formatDays(array $days): string
    {
        $names = [
            0 => __('Sunday', 'custombranding'),
            1 => __('Monday', 'custombranding'),
            2 => __('Tuesday', 'custombranding'),
            3 => __('Wednesday', 'custombranding'),
            4 => __('Thursday', 'custombranding'),
            5 => __('Friday', 'custombranding'),
            6 => __('Saturday', 'custombranding'),
        ];

        $positions = [];
        foreach (array_unique(array_map('intval', $days)) as $day) {
            $position = array_search($day, self::DAY_ORDER, true);
            if ($position !== false) {
                $positions[] = $position;
            }
        }
        sort($positions);
        if ($positions === []) {
            return __('no day covered', 'custombranding');
        }

        $labels = [];
        foreach ($positions as $position) {
            $labels[] = $names[self::DAY_ORDER[$position]];
        }
        $count = count($positions);
        if ($count === 1) {
            return sprintf(__('on %s', 'custombranding'), $labels[0]);
        }
        if ($count >= 3 && $positions[$count - 1] - $positions[0] === $count - 1) {
            return sprintf(__('from %1$s to %2$s', 'custombranding'), $labels[0], $labels[$count - 1]);
        }
        $last = array_pop($labels);
        return sprintf(__('%1$s and %2$s', 'custombranding'), implode(', ', $labels), $last);
    }

    /**
     * @return bool page HTML complète (seule à afficher l'en-tête) : ni appel AJAX, ni API,
     *              ni script ou feuille de style servis par PHP, ni ligne de commande
     */
    private static function isPageRequest(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return false;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return preg_match('#/(ajax|api)/|/apirest\.php|/api\.php|\.(js|css)\.php$#', $path) !== 1;
    }

    /**
     * @return bool
     */
    private static function isFormuleAvailable(): bool
    {
        return Plugin::isPluginActive('formule')
            && class_exists(self::FORMULA_CLASS)
            && class_exists(self::SLA_CLASS);
    }
}
