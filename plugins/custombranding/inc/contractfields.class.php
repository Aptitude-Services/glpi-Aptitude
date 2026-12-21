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
 * Champs masqués de la fiche contrat (création, modification, gabarits), pour tous les profils
 * (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Restent toujours affichés : le nom, et le type (la formule du client, lue par les plugins
 * formule et rapport).
 *
 *  - stockage : clé « contract_fields_hidden » de la configuration (ex. ["states_id","locations_id"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-21 : Statut, Lieu, Numéro comptable).
 */
class PluginCustombrandingContractfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'contract_fields_hidden';

    public const SECTION = 'contract_fields';

    public const DEFAULTS = ['states_id', 'locations_id', 'accounting_number'];

    protected const FORMS = [
        'form[action$="/front/contract.form.php"]',
    ];

    protected const FIELD_NAMES = [
        'states_id', 'locations_id', 'num', 'comment',
        'begin_date', 'duration', 'notice', 'periodicity', 'renewal', 'alert',
        'accounting_number', 'billing', 'max_links_allowed',
    ];

    protected static function getCardTitle(): string
    {
        return __('Contract form fields', 'custombranding');
    }

    public static function getChoices(): array
    {
        return [
            __('General', 'custombranding') => [
                'states_id'    => __('Status'),
                'locations_id' => _n('Location', 'Locations', 1),
                'num'          => _x('phone', 'Number'),
                'comment'      => __('Comments'),
            ],
            __('Dates and renewal', 'custombranding') => [
                'begin_date'  => __('Start date'),
                'duration'    => __('Initial contract period'),
                'notice'      => __('Notice'),
                'periodicity' => __('Contract renewal period'),
                'renewal'     => __('Renewal'),
                'alert'       => __('Email alarms'),
            ],
            __('Billing', 'custombranding') => [
                'accounting_number' => __('Account number'),
                'billing'           => __('Invoice period'),
                'max_links_allowed' => __('Max number of items'),
            ],
        ];
    }
}
