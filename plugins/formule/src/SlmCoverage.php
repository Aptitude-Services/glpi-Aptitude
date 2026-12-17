<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDBTM;
use Dropdown;

/**
 * Couverture d'un SLA (8x5 ou 24x7), réglée dans l'onglet « Objectifs SLA ».
 * Table glpi_plugin_formule_slmcoverages, une ligne par SLA GLPI.
 *
 * Sert aussi à la colonne et au filtre « Couverture » de la liste des SLA.
 */
class SlmCoverage extends CommonDBTM
{
    /** Numéro de l'option de recherche ajoutée aux SLA (plage réservée au plugin). */
    public const SEARCH_OPTION = 31501;

    public static string $rightname = 'slm';

    public static function getTypeName($nb = 0)
    {
        return __('Couverture', 'formule');
    }

    /**
     * @return array<string, string>
     */
    public static function getCoverages(): array
    {
        return [
            SlaObjective::COVERAGE_8X5  => SlaObjective::COVERAGE_8X5,
            SlaObjective::COVERAGE_24X7 => SlaObjective::COVERAGE_24X7,
        ];
    }

    /**
     * Option « Couverture » de la liste des SLA (hook getAddSearchOptionsNew).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getSearchOptionsForSlm(): array
    {
        return [[
            'id'            => self::SEARCH_OPTION,
            'table'         => self::getTable(),
            'field'         => 'coverage',
            'name'          => self::getTypeName(1),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            // « est 8x5 » compare la couverture, pas l'identifiant de la ligne.
            'searchequalsonfield' => true,
            'massiveaction' => false,
            'nosort'        => false,
            // Jointure sur glpi_plugin_formule_slmcoverages.slms_id.
            'joinparams'    => ['jointype' => 'child'],
        ]];
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'coverage') {
            $coverage = (string) ($values[$field] ?? '');
            $class = $coverage === SlaObjective::COVERAGE_24X7 ? 'bg-purple-lt' : 'bg-blue-lt';
            return isset(self::getCoverages()[$coverage])
                ? '<span class="badge ' . $class . '">' . htmlescape($coverage) . '</span>'
                : '';
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'coverage') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, self::getCoverages(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
