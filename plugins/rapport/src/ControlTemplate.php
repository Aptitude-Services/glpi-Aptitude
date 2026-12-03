<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonDropdown;

/**
 * Contrôle type proposé d'office dans chaque nouveau rapport préventif.
 * Les contrôles actifs sont copiés, dans l'ordre de « ranking », à la
 * création du rapport : modifier la liste n'altère pas les rapports existants.
 */
class ControlTemplate extends CommonDropdown
{
    public static function getTypeName($nb = 0)
    {
        return _n('Contrôle type', 'Contrôles types', $nb, 'rapport');
    }

    public function getAdditionalFields()
    {
        return [
            [
                'name'  => 'ranking',
                'type'  => 'integer',
                'label' => __('Ordre', 'rapport'),
            ],
            [
                'name'  => 'is_active',
                'type'  => 'bool',
                'label' => __('Active'),
            ],
        ];
    }

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'       => '1001',
            'table'    => $this->getTable(),
            'field'    => 'ranking',
            'name'     => __('Ordre', 'rapport'),
            'datatype' => 'integer',
        ];
        $tab[] = [
            'id'       => '1002',
            'table'    => $this->getTable(),
            'field'    => 'is_active',
            'name'     => __('Active'),
            'datatype' => 'bool',
        ];

        return $tab;
    }
}
