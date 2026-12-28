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
 * Champs masqués de la fiche ordinateur (création, modification, gabarits, lecture seule), pour
 * tous les profils (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Reste toujours affiché : le nom.
 *
 *  - stockage : clé « computer_fields_hidden » de la configuration (ex. ["uuid","networks_id"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-23 ; « Type » réaffiché le
 *    2026-12-28 pour distinguer les portables des postes de bureau).
 *
 * L'inventaire automatique continue de remplir les champs masqués. Le type sert au plugin
 * perimetre pour reconnaître les serveurs : masqué, il ne se choisit plus à la main.
 */
class PluginCustombrandingComputerfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'computer_fields_hidden';

    public const SECTION = 'computer_fields';

    public const DEFAULTS = [
        'groups_id', 'users_id_tech', 'groups_id_tech',
        'networks_id', 'uuid', 'autoupdatesystems_id',
    ];

    /** Seul un ordinateur a ce champ ; « .asset » entoure la fiche, modifiable ou en lecture seule. */
    protected const FORMS = ['.asset:has([name="computertypes_id"])'];

    protected const FIELD_NAMES = [
        'states_id', 'locations_id', 'comment',
        'computertypes_id', 'manufacturers_id', 'computermodels_id', 'serial', 'otherserial',
        'users_id', 'groups_id', 'contact', 'contact_num', 'users_id_tech', 'groups_id_tech',
        'networks_id', 'uuid', 'autoupdatesystems_id',
    ];

    /** Listes à choix multiple : GLPI ajoute « [] » au nom du champ. */
    private const MULTIPLE = ['groups_id', 'groups_id_tech'];

    protected static function getSelector(string $field): string
    {
        return parent::getSelector(in_array($field, self::MULTIPLE, true) ? $field . '[]' : $field);
    }

    protected static function getCardTitle(): string
    {
        return __('Computer form fields', 'custombranding');
    }

    public static function getChoices(): array
    {
        return [
            __('General', 'custombranding') => [
                'states_id'    => __('Status'),
                'locations_id' => _n('Location', 'Locations', 1),
                'comment'      => __('Comments'),
            ],
            __('Equipment', 'custombranding') => [
                'computertypes_id'  => _n('Type', 'Types', 1),
                'manufacturers_id'  => _n('Manufacturer', 'Manufacturers', 1),
                'computermodels_id' => _n('Model', 'Models', 1),
                'serial'            => __('Serial number'),
                'otherserial'       => __('Inventory number'),
            ],
            __('Users and managers', 'custombranding') => [
                'users_id'       => _n('User', 'Users', 1),
                'groups_id'      => _n('Group', 'Groups', 1),
                'contact'        => __('Alternate username'),
                'contact_num'    => __('Alternate username number'),
                'users_id_tech'  => __('Technician in charge'),
                'groups_id_tech' => __('Group in charge'),
            ],
            __('Network and inventory', 'custombranding') => [
                'networks_id'          => _n('Network', 'Networks', 1),
                'uuid'                 => __('UUID'),
                'autoupdatesystems_id' => _n('Update Source', 'Update Sources', 1),
            ],
        ];
    }
}
