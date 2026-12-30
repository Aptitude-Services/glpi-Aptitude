<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDropdown;

/**
 * Catégorie du catalogue (Support & Niveaux, Supervision…).
 * Sert à regrouper les cases à cocher dans les formules et les contrats.
 */
class CriterionCategory extends CommonDropdown
{
    use SharedCatalog;

    public static function getTypeName($nb = 0)
    {
        return _n('Catégorie de critère', 'Catégories de critère', $nb, 'formule');
    }

    public function getAdditionalFields()
    {
        return [
            [
                'name'  => 'ranking',
                'label' => __('Ordre', 'formule'),
                'type'  => 'integer',
                'min'   => 0,
            ],
        ];
    }
}
