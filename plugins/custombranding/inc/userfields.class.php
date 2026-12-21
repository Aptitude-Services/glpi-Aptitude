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
 * pour tous les profils (GLPI 11 et 12).
 *
 * GLPI n'offre aucun moyen de retirer un champ de ce formulaire : la feuille de style du
 * plugin cache le bloc de chaque champ coché (« .form-field » qui contient le champ), dès le
 * premier affichage. Les champs restent dans la page et sont renvoyés tels quels : enregistrer
 * une fiche ne vide pas une valeur déjà saisie.
 *
 * Restent toujours affichés : identifiant, nom, prénom, actif, authentification, courriels,
 * mots de passe, et le profil et l'entité de la première habilitation à la création (sans eux,
 * la fiche ne s'enregistre plus correctement).
 *
 *  - stockage : clé « user_fields_hidden » de la configuration = liste JSON de noms de champs
 *    (ex. ["mobile","timezone"]), « [] » = aucun champ masqué, chaîne vide = réglage d'origine
 *    (DEFAULTS, choix du 2026-12-21) ;
 *  - GLPI 10 : formulaire d'une autre forme, rien n'est masqué.
 */
class PluginCustombrandingUserfields
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'user_fields_hidden';

    /** Champs masqués tant que le réglage n'a pas été enregistré. */
    public const DEFAULTS = [
        'middlename', 'begin_date', 'end_date', 'comment', 'phone2', 'mobile',
        'usercategories_id', 'groups_id', 'timezone',
    ];

    /** Formulaires visés : fiche utilisateur (création, modification, depuis un ticket) et « Mon compte ». */
    private const FORMS = [
        'form[action$="/front/user.form.php"]',
        'form[action$="/front/preference.php"]',
    ];

    /**
     * Le formulaire de GLPI a la forme attendue (GLPI 11 et 12) ?
     *
     * @return bool
     */
    public static function isSupported(): bool
    {
        return PluginCustombrandingToolbox::isGlpi11OrLater();
    }

    /**
     * Champs proposés, par rubrique, avec les libellés de GLPI (traduits dans la langue de
     * l'administrateur).
     *
     * @return array<string, array<string, string>> rubrique => [nom du champ => libellé]
     */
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

    /**
     * Champs masqués, revalidés à la lecture.
     *
     * @return array<string, true> nom => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(self::CONFIG_KEY);
        return self::normalize($raw === '' ? self::DEFAULTS : json_decode($raw, true));
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque champ prend l'état de sa case.
     *
     * @param mixed $posted    Valeur reçue pour « user_fields_hidden » : [nom, …]
     * @param bool  $is_glpi10 GLPI 10 transmet $_POST échappé pour SQL et encodé en HTML
     *
     * @return string valeur à stocker (JSON, « [] » si aucun champ n'est masqué)
     */
    public static function buildFromPost($posted, bool $is_glpi10): string
    {
        $names = [];
        if (is_array($posted)) {
            foreach ($posted as $name) {
                if (!is_string($name)) {
                    continue;
                }
                if ($is_glpi10) {
                    $name = html_entity_decode(stripslashes($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $names[] = $name;
            }
        }
        $json = json_encode(array_keys(self::normalize($names)), JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '[]';
    }

    /**
     * Carte « Champs de la fiche utilisateur » du formulaire de configuration (dans le
     * formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $supported = self::isSupported();
        $hidden    = self::getHidden();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-forms me-2"></i>'
            . PluginCustombrandingToolbox::e(__('User form fields', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        // Pas de repère sous GLPI 10 (cases grisées, jamais envoyées) : le réglage reste intact.
        if ($supported) {
            echo '<input type="hidden" name="user_fields_form" value="1">';
        } else {
            echo '<div class="small text-muted mb-2">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }

        echo '<div class="row g-3">';
        foreach (self::getChoices() as $section => $fields) {
            echo '<div class="col-12 col-sm-6 col-xl-3">';
            echo '<div class="fw-bold mb-2">' . PluginCustombrandingToolbox::e($section) . '</div>';
            foreach ($fields as $name => $label) {
                echo '<label class="form-check mb-1">'
                    . '<input type="checkbox" class="form-check-input" name="user_fields_hidden[]"'
                    . ' value="' . PluginCustombrandingToolbox::e($name) . '"'
                    . (isset($hidden[$name]) ? ' checked' : '')
                    . ($supported ? '' : ' disabled') . '>'
                    . '<span class="form-check-label">' . PluginCustombrandingToolbox::e($label) . '</span>'
                    . '</label>';
            }
            echo '</div>';
        }
        echo '</div>';

        PluginCustombrandingToolbox::showDefaultsButton('user_fields_hidden[]', self::DEFAULTS, $supported);

        echo '</div></div>';
    }

    /**
     * Règles de la feuille de style : bloc de chaque champ masqué.
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        $hidden = self::getHidden();
        if (!self::isSupported() || count($hidden) === 0) {
            return '';
        }

        $selectors = [];
        foreach (self::FORMS as $form) {
            foreach (array_keys($hidden) as $name) {
                $selectors[] = $form . ' .form-field:has([name="' . $name . '"])';
            }
        }

        // Règle à part : un navigateur sans « :has() » l'ignore sans perdre les autres.
        return "/* Champs masqués de la fiche utilisateur */\n"
            . implode(",\n", $selectors) . " {\n    display: none !important;\n}\n";
    }

    /**
     * Valide une liste de noms : champs proposés seulement, dans l'ordre du formulaire.
     *
     * @param mixed $raw [nom, …]
     *
     * @return array<string, true>
     */
    private static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $names  = array_flip(array_filter($raw, 'is_string'));
        $hidden = [];
        foreach (self::getFieldNames() as $name) {
            if (isset($names[$name])) {
                $hidden[$name] = true;
            }
        }
        return $hidden;
    }

    /**
     * Noms des champs proposés, sans libellés (aucune traduction chargée).
     *
     * @return string[]
     */
    private static function getFieldNames(): array
    {
        return [
            'middlename', 'nickname', 'usertitles_id', 'usercategories_id', 'registration_number', 'comment',
            'begin_date', 'end_date', 'locations_id', 'users_id_supervisor',
            'profiles_id', 'entities_id', 'groups_id', 'language', 'timezone', 'use_mode',
            'phone', 'mobile', 'phone2',
        ];
    }
}
