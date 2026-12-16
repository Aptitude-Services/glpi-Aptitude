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
 * Langues proposées : les listes de langues n'offrent que celles choisies dans la configuration.
 *
 * GLPI propose toutes les langues dont le fichier de traduction est installé, sans réglage
 * pour en retirer. Le plugin retire les autres des listes « language » à l'affichage :
 * menu utilisateur, préférences, fiche utilisateur, valeurs par défaut et formulaires de
 * traduction (la page de connexion de GLPI n'affiche pas de liste de langues).
 * Ce n'est qu'un filtre d'affichage : la langue déjà choisie par un utilisateur reste
 * affichée dans sa liste (et en vigueur) tant qu'il n'en change pas.
 *
 *  - stockage : clé « languages » de la configuration, codes séparés par des virgules
 *    (ex. « fr_FR,en_GB ») ; chaîne vide = toutes les langues installées ;
 *  - script : resources/languages.js, servi par front/languages.js.php précédé des codes
 *    retenus, sur les pages authentifiées.
 */
class PluginCustombrandingLanguage
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'languages';

    /** Script du filtre. */
    private const JS_FILE = __DIR__ . '/../resources/languages.js';

    /**
     * Une liste de langues a été choisie ? (lecture seule de la configuration, sans
     * vérifier les fichiers de traduction : appelé à chaque requête par setup.php)
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PluginCustombrandingConfig::get(self::CONFIG_KEY) !== '';
    }

    /**
     * Langues proposées, dans l'ordre enregistré, limitées aux langues installées.
     *
     * @return string[] codes (ex. « fr_FR ») ; tableau vide = toutes les langues
     */
    public static function getOffered(): array
    {
        return self::cleanCodes(explode(',', PluginCustombrandingConfig::get(self::CONFIG_KEY)));
    }

    /**
     * Valeur à enregistrer depuis le formulaire de configuration.
     *
     * @param mixed $posted codes reçus pour « languages »
     *
     * @return string codes séparés par des virgules, chaîne vide = toutes les langues
     */
    public static function buildFromPost($posted): string
    {
        return implode(',', self::cleanCodes(is_array($posted) ? $posted : []));
    }

    /**
     * Garde les codes de langues installées, sans doublon.
     *
     * @param array<mixed> $codes
     *
     * @return string[]
     */
    private static function cleanCodes(array $codes): array
    {
        $installed = Dropdown::getLanguages();
        $clean     = [];
        foreach ($codes as $code) {
            $code = trim((string) $code);
            if ($code !== '' && isset($installed[$code]) && !in_array($code, $clean, true)) {
                $clean[] = $code;
            }
        }
        return $clean;
    }

    /**
     * Carte « Langues » du formulaire de configuration.
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $rand = mt_rand();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-language me-2"></i>'
            . PluginCustombrandingToolbox::e(__('Languages', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        echo '<div class="row g-3 align-items-center py-2">';
        echo '<div class="col-12 col-lg-4">';
        echo '<label class="form-label fw-bold mb-1" for="' . PluginCustombrandingToolbox::e(Html::cleanId('dropdown_languages' . $rand)) . '">'
            . PluginCustombrandingToolbox::e(__('Languages offered', 'custombranding')) . '</label>';
        echo '<div class="small text-muted">' . PluginCustombrandingToolbox::e(
            __('Language lists: user menu, preferences, user form and default values. Empty = all installed languages.', 'custombranding')
        ) . '</div>';
        echo '</div>';
        echo '<div class="col-12 col-lg-8">';
        // Repère : la section a été envoyée (aucune langue choisie = aucune valeur reçue).
        echo '<input type="hidden" name="languages_form" value="1">';
        Dropdown::showFromArray('languages', Dropdown::getLanguages(), [
            'multiple' => true,
            'values'   => self::getOffered(),
            'width'    => '100%',
            'rand'     => $rand,
        ]);
        echo '</div>';
        echo '</div>';
        echo '<p class="small text-muted mt-3 mb-0"><i class="ti ti-info-circle me-1"></i>' . PluginCustombrandingToolbox::e(
            __('A user who already uses another language keeps it until they choose one of these.', 'custombranding')
        ) . '</p>';
        echo '</div></div>';
    }

    /**
     * Envoie le script au navigateur (front/languages.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source  = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        $offered = self::getOffered();
        if (count($offered) === 0 || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : toutes les langues sont proposées. */' . "\n";
        } else {
            $codes = json_encode($offered, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $js    = 'window.customBrandingLanguages = ' . ($codes !== false ? $codes : '[]') . ";\n" . $source;
        }

        $etag = '"' . md5($js) . '"';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique : un changement de la liste est pris en compte immédiatement.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $js;
    }
}
