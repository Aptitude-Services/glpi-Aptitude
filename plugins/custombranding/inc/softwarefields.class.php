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
 * Champs masqués de la fiche d'une application (menu « Software », les applicatifs de GLPI), pour
 * tous les profils (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Restent toujours affichés : le nom et « Associable à un ticket », sans lequel le client ne peut
 * pas ouvrir de ticket sur l'application.
 *
 *  - stockage : clé « software_fields_hidden » de la configuration (ex. ["contact","locations_id"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-31).
 */
class PluginCustombrandingSoftwarefields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'software_fields_hidden';

    public const SECTION = 'software_fields';

    public const DEFAULTS = [
        'locations_id', 'otherserial', 'users_id', 'groups_id', 'contact', 'contact_num',
        'users_id_tech', 'groups_id_tech', 'pictures', 'qrcode',
    ];

    /** Seule une application a ce champ ; « .asset » entoure la fiche, modifiable ou en lecture seule. */
    protected const FORMS = ['.asset:has([name="appliancetypes_id"])'];

    protected const FIELD_NAMES = [
        'states_id', 'locations_id', 'comment', 'pictures', 'qrcode',
        'appliancetypes_id', 'manufacturers_id', 'serial', 'otherserial', 'applianceenvironments_id',
        'users_id', 'groups_id', 'contact', 'contact_num', 'users_id_tech', 'groups_id_tech',
    ];

    protected const MULTIPLE = ['groups_id', 'groups_id_tech'];

    protected static function getCardTitle(): string
    {
        return __('Software form fields', 'custombranding');
    }

    public static function getChoices(): array
    {
        return [
            __('General', 'custombranding') => [
                'states_id'    => __('Status'),
                'locations_id' => _n('Location', 'Locations', 1),
                'comment'      => __('Comments'),
                'pictures'     => _n('Picture', 'Pictures', Session::getPluralNumber()),
                'qrcode'       => __('QR code', 'custombranding'),
            ],
            __('Application', 'custombranding') => [
                'appliancetypes_id'        => _n('Type', 'Types', 1),
                'manufacturers_id'         => _n('Manufacturer', 'Manufacturers', 1),
                'serial'                   => __('Serial number'),
                'otherserial'              => __('Inventory number'),
                'applianceenvironments_id' => _n('Appliance environment', 'Appliance environments', 1),
            ],
            __('Users and managers', 'custombranding') => [
                'users_id'       => _n('User', 'Users', 1),
                'groups_id'      => _n('Group', 'Groups', 1),
                'contact'        => __('Alternate username'),
                'contact_num'    => __('Alternate username number'),
                'users_id_tech'  => __('Technician in charge'),
                'groups_id_tech' => __('Group in charge'),
            ],
        ];
    }

    /**
     * QR code masqué : la colonne de droite, qui ne contient que lui et les images déjà envoyées,
     * disparaît si elle est vide, et les champs prennent toute la largeur.
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        $css = parent::getCssRules();
        if ($css === '' || !isset(self::getHidden()['qrcode'])) {
            return $css;
        }

        $form = self::FORMS[0] . ':not(:has(.asset-pictures h3))';
        return $css
            . $form . " div:has(> .asset-pictures) {\n    display: none !important;\n}\n"
            . $form . " .card-body > div:has(+ div > .asset-pictures) {\n    width: 100%;\n}\n";
    }

    protected static function getSelector(string $field): string
    {
        // Envoi d'images et QR code : blocs sans champ à leur nom.
        if ($field === 'pictures') {
            return '.form-field:has([name="_uploader_pictures[]"])';
        }
        if ($field === 'qrcode') {
            return '[data-testid="form-field-qrcode"]';
        }
        return parent::getSelector($field);
    }
}
