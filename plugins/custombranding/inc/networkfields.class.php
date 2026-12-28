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
 * Champs masqués de la fiche matériel réseau (création, modification, gabarits, lecture seule),
 * pour tous les profils (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Reste toujours affiché : le nom.
 *
 *  - stockage : clé « network_fields_hidden » de la configuration (ex. ["uuid","ram"]),
 *    chaîne vide = réglage d'origine (DEFAULTS : aucun champ masqué).
 *
 * L'inventaire automatique continue de remplir les champs masqués.
 */
class PluginCustombrandingNetworkfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'network_fields_hidden';

    public const SECTION = 'network_fields';

    /** Seul un matériel réseau a ce champ ; « .asset » entoure la fiche, modifiable ou en lecture seule. */
    protected const FORMS = ['.asset:has([name="networkequipmenttypes_id"])'];

    protected const FIELD_NAMES = [
        'states_id', 'locations_id', 'comment',
        'networkequipmenttypes_id', 'manufacturers_id', 'networkequipmentmodels_id', 'serial', 'otherserial', 'ram',
        'users_id', 'groups_id', 'contact', 'contact_num', 'users_id_tech', 'groups_id_tech',
        'networks_id', 'uuid', 'sysdescr', 'snmpcredentials_id', 'autoupdatesystems_id',
    ];

    protected const MULTIPLE = ['groups_id', 'groups_id_tech'];

    protected static function getCardTitle(): string
    {
        return __('Network device form fields', 'custombranding');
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
                'networkequipmenttypes_id'  => _n('Type', 'Types', 1),
                'manufacturers_id'          => _n('Manufacturer', 'Manufacturers', 1),
                'networkequipmentmodels_id' => _n('Model', 'Models', 1),
                'serial'                    => __('Serial number'),
                'otherserial'               => __('Inventory number'),
                'ram'                       => sprintf(__('%1$s (%2$s)'), _n('Memory', 'Memories', 1), __('Mio')),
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
                'sysdescr'             => __('Sysdescr'),
                'snmpcredentials_id'   => _n('SNMP credential', 'SNMP credentials', 1),
                'autoupdatesystems_id' => _n('Update Source', 'Update Sources', 1),
            ],
        ];
    }
}
