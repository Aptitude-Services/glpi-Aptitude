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
 * Champs masqués de la fiche utilisateur (création, modification) et de « Mon compte »,
 * pour tous les profils (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Restent toujours affichés : identifiant, nom, prénom, actif, authentification, courriels,
 * mots de passe, et le profil et l'entité de la première habilitation à la création (sans eux,
 * la fiche ne s'enregistre plus correctement).
 *
 *  - stockage : clé « user_fields_hidden » de la configuration (ex. ["mobile","timezone"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-21).
 */
class PluginCustombrandingUserfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'user_fields_hidden';

    public const SECTION = 'user_fields';

    public const DEFAULTS = [
        'middlename', 'begin_date', 'end_date', 'comment', 'phone2', 'mobile',
        'usercategories_id', 'groups_id', 'timezone',
    ];

    /** Fiche utilisateur (création, modification, depuis un ticket) et « Mon compte ». */
    protected const FORMS = [
        'form[action$="/front/user.form.php"]',
        'form[action$="/front/preference.php"]',
    ];

    protected const FIELD_NAMES = [
        'middlename', 'nickname', 'usertitles_id', 'usercategories_id', 'registration_number', 'comment',
        'begin_date', 'end_date', 'locations_id', 'users_id_supervisor',
        'profiles_id', 'entities_id', 'groups_id', 'language', 'timezone', 'use_mode',
        'phone', 'mobile', 'phone2',
    ];

    protected static function getCardTitle(): string
    {
        return __('User form fields', 'custombranding');
    }

    public static function getChoices(): array
    {
        $my_account = static function (string $label): string {
            return sprintf(__('%s (My account)', 'custombranding'), $label);
        };

        return [
            __('Identity', 'custombranding') => [
                'middlename'          => __('Middle name / Patronymic'),
                'nickname'            => sprintf(__('%s (if enabled)', 'custombranding'), __('Nickname')),
                'usertitles_id'       => _x('person', 'Title'),
                'usercategories_id'   => _n('Category', 'Categories', 1),
                'registration_number' => __('Administrative number'),
                'comment'             => __('Comments'),
            ],
            __('Account', 'custombranding') => [
                'begin_date'          => __('Valid since'),
                'end_date'            => __('Valid until'),
                'locations_id'        => _n('Location', 'Locations', 1),
                'users_id_supervisor' => __('Supervisor'),
            ],
            __('Preferences', 'custombranding') => [
                'profiles_id' => __('Default profile'),
                'entities_id' => __('Default entity'),
                'groups_id'   => __('Default group'),
                'language'    => $my_account(__('Language')),
                'timezone'    => __('Timezone'),
                'use_mode'    => $my_account(__('Use GLPI in mode')),
            ],
            __('Contact information', 'custombranding') => [
                'phone'  => _n('Phone', 'Phones', 1),
                'mobile' => __('Mobile phone'),
                'phone2' => __('Phone 2'),
            ],
        ];
    }
}
