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
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-21 : Statut, Lieu, Numéro comptable ;
 *    Heures d'intervention depuis le 2026-12-22).
 *
 * « support_hours » n'est pas un champ mais le bloc « Heures d'intervention » (semaine, samedi,
 * dimanche). GLPI ne s'en sert dans aucun calcul : les délais viennent des SLA des formules. Les
 * valeurs saisies restent en base.
 */
class PluginCustombrandingContractfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'contract_fields_hidden';

    public const SECTION = 'contract_fields';

    /** Bloc « Heures d'intervention ». */
    private const SUPPORT_HOURS = 'support_hours';

    public const DEFAULTS = ['states_id', 'locations_id', 'accounting_number', self::SUPPORT_HOURS];

    protected const FORMS = [
        'form[action$="/front/contract.form.php"]',
        // Compte client : fiche en lecture seule, sans balise « form ». Seul un contrat a ce champ.
        '.asset:has([name="week_begin_hour"])',
    ];

    protected const FIELD_NAMES = [
        'states_id', 'locations_id', 'num', 'comment',
        'begin_date', 'duration', 'notice', 'periodicity', 'renewal', 'alert',
        'accounting_number', 'billing', 'max_links_allowed',
        self::SUPPORT_HOURS,
    ];

    /**
     * Installation et mise à jour : un réglage enregistré avant que le bloc « Heures d'intervention »
     * ne fasse partie de ceux d'origine le laissait affiché. Il y est ajouté une seule fois : le
     * réafficher ensuite est respecté.
     *
     * @return void
     */
    public static function hideSupportHoursOnce(): void
    {
        $context = PluginCustombrandingConfig::CONTEXT;
        $marker  = 'support_hours_hidden_once';
        $stored  = Config::getConfigurationValues($context, [self::CONFIG_KEY, $marker]);
        if (!empty($stored[$marker])) {
            return;
        }
        $fields = json_decode((string) ($stored[self::CONFIG_KEY] ?? ''), true);
        if (is_array($fields) && !in_array(self::SUPPORT_HOURS, $fields, true)) {
            $fields[] = self::SUPPORT_HOURS;
            Config::setConfigurationValues($context, [self::CONFIG_KEY => (string) json_encode(array_values($fields))]);
        }
        Config::setConfigurationValues($context, [$marker => '1']);
    }

    protected static function getSelector(string $field): string
    {
        return $field === self::SUPPORT_HOURS
            ? '.row:has(> .form-field [name="week_begin_hour"])'
            : parent::getSelector($field);
    }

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
                self::SUPPORT_HOURS => __('Support hours'),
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
