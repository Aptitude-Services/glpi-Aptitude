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
 * Champs masqués d'un formulaire de GLPI, pour tous les profils (GLPI 11 et 12). Base commune
 * des fiches utilisateur (PluginCustombrandingUserfields), contrat (PluginCustombrandingContractfields),
 * ordinateur (PluginCustombrandingComputerfields), matériel réseau (PluginCustombrandingNetworkfields),
 * application (PluginCustombrandingSoftwarefields) et ticket (PluginCustombrandingTicketfields).
 *
 * GLPI n'offre aucun moyen de retirer un champ d'un formulaire du cœur : la feuille de style du
 * plugin cache le bloc de chaque champ coché (« .form-field » qui contient le champ), dès le
 * premier affichage. Les champs restent dans la page et sont renvoyés tels quels : enregistrer
 * une fiche ne vide pas une valeur déjà saisie.
 *
 *  - stockage : clé CONFIG_KEY de la configuration = liste JSON de noms de champs
 *    (ex. ["mobile","timezone"]), « [] » = aucun champ masqué, chaîne vide = réglage d'origine
 *    (DEFAULTS) ;
 *  - GLPI 10 : formulaires d'une autre forme, rien n'est masqué.
 *
 * Chaque fiche déclare ses constantes (CONFIG_KEY, SECTION, DEFAULTS, FORMS, FIELD_NAMES) et
 * ses méthodes getCardTitle() et getChoices().
 */
abstract class PluginCustombrandingFormfields
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = '';

    /** Préfixe des champs du formulaire de configuration (« <SECTION>_form », « <SECTION>_hidden[] »). */
    public const SECTION = '';

    /** Champs masqués tant que le réglage n'a pas été enregistré. */
    public const DEFAULTS = [];

    /** Formulaires visés (sélecteurs CSS). */
    protected const FORMS = [];

    /** Noms des champs proposés, dans l'ordre du formulaire (sans libellés : aucune traduction chargée). */
    protected const FIELD_NAMES = [];

    /** Listes à choix multiple parmi ces champs : GLPI ajoute « [] » à leur nom. */
    protected const MULTIPLE = [];

    /**
     * Titre de la carte du formulaire de configuration.
     *
     * @return string
     */
    abstract protected static function getCardTitle(): string;

    /**
     * Champs proposés, par rubrique, avec les libellés de GLPI (traduits dans la langue de
     * l'administrateur).
     *
     * @return array<string, array<string, string>> rubrique => [nom du champ => libellé]
     */
    abstract public static function getChoices(): array;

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
     * Champs masqués, revalidés à la lecture.
     *
     * @return array<string, true> nom => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(static::CONFIG_KEY);
        return static::normalize($raw === '' ? static::DEFAULTS : json_decode($raw, true));
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque champ prend l'état de sa case.
     *
     * @param mixed $posted    Valeur reçue pour « <SECTION>_hidden » : [nom, …]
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
        $json = json_encode(array_keys(static::normalize($names)), JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '[]';
    }

    /**
     * Carte « Champs de la fiche … » du formulaire de configuration (dans le formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $supported = static::isSupported();
        $hidden    = static::getHidden();
        $name      = static::SECTION . '_hidden[]';

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-forms me-2"></i>'
            . PluginCustombrandingToolbox::e(static::getCardTitle()) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        // Pas de repère sous GLPI 10 (cases grisées, jamais envoyées) : le réglage reste intact.
        if ($supported) {
            echo '<input type="hidden" name="' . PluginCustombrandingToolbox::e(static::SECTION . '_form') . '" value="1">';
        } else {
            echo '<div class="small text-muted mb-2">'
                . PluginCustombrandingToolbox::e(__('Requires GLPI 11 or later.', 'custombranding')) . '</div>';
        }

        echo '<div class="row g-3">';
        foreach (static::getChoices() as $section => $fields) {
            echo '<div class="col-12 col-sm-6 col-xl-3">';
            echo '<div class="fw-bold mb-2">' . PluginCustombrandingToolbox::e($section) . '</div>';
            foreach ($fields as $field => $label) {
                echo '<label class="form-check mb-1">'
                    . '<input type="checkbox" class="form-check-input" name="' . PluginCustombrandingToolbox::e($name) . '"'
                    . ' value="' . PluginCustombrandingToolbox::e($field) . '"'
                    . (isset($hidden[$field]) ? ' checked' : '')
                    . ($supported ? '' : ' disabled') . '>'
                    . '<span class="form-check-label">' . PluginCustombrandingToolbox::e($label) . '</span>'
                    . '</label>';
            }
            echo '</div>';
        }
        echo '</div>';

        PluginCustombrandingToolbox::showDefaultsButton($name, static::DEFAULTS, $supported);

        echo '</div></div>';
    }

    /**
     * Règles de la feuille de style : bloc de chaque champ masqué.
     *
     * @return string
     */
    public static function getCssRules(): string
    {
        $hidden = static::getHidden();
        if (!static::isSupported() || count($hidden) === 0) {
            return '';
        }

        $selectors = [];
        foreach (static::FORMS as $form) {
            foreach (array_keys($hidden) as $field) {
                $selectors[] = $form . ' ' . static::getSelector((string) $field);
            }
        }

        // Règle à part : un navigateur sans « :has() » l'ignore sans perdre les autres.
        return '/* Champs masqués : ' . static::SECTION . " */\n"
            . implode(",\n", $selectors) . " {\n    display: none !important;\n}\n";
    }

    /**
     * @param string $field nom d'un champ proposé
     *
     * @return string sélecteur CSS du bloc à cacher, dans le formulaire
     */
    protected static function getSelector(string $field): string
    {
        $name = in_array($field, static::MULTIPLE, true) ? $field . '[]' : $field;
        return '.form-field:has([name="' . $name . '"])';
    }

    /**
     * Valide une liste de noms : champs proposés seulement, dans l'ordre du formulaire.
     *
     * @param mixed $raw [nom, …]
     *
     * @return array<string, true>
     */
    protected static function normalize($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $names  = array_flip(array_filter($raw, 'is_string'));
        $hidden = [];
        foreach (static::FIELD_NAMES as $field) {
            if (isset($names[$field])) {
                $hidden[$field] = true;
            }
        }
        return $hidden;
    }
}
