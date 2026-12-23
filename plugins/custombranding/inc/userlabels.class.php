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
 * « Titre » d'un utilisateur devient « Fonction », et « Numéro » d'un contrat « Référence de
 * contrat » (français, GLPI 12), sans toucher au cœur : traduction locale de GLPI (dossier GLPI_LOCAL_I18N_DIR/core_custombranding), écrite
 * à l'installation et à la mise à jour, retirée à la désinstallation.
 *
 * - « person\004Title » : le libellé « Titre » avec le contexte « personne » de GLPI (fiche
 *   utilisateur, carte d'un acteur du ticket, correspondance LDAP et SSO, balises de
 *   notification, statistiques). Le « Titre » d'un ticket ou d'un article n'a pas ce
 *   contexte et ne change pas.
 * - « User title » : la liste des valeurs (Configuration > Intitulés), avec les trois formes
 *   du pluriel français de GLPI.
 * - « phone\004Number » : le libellé du champ « num » d'un contrat (fiche, liste, recherche,
 *   exports, contrats d'un ticket ou d'un fournisseur, balises de notification). Malgré son
 *   contexte, GLPI ne l'emploie que pour les contrats. La colonne de la base garde son nom.
 * - « Initial contract period » et « Email alarms » : la durée et les alertes d'un contrat,
 *   « Durée du contrat » et « Période d'alerte ». GLPI emploie aussi le second dans la recherche
 *   des informations financières d'un matériel.
 */
class PluginCustombrandingUserlabels
{
    /** Dossier de la traduction locale (GLPI lit les dossiers « core* »). */
    private const FOLDER = 'core_custombranding';

    /**
     * @return void
     */
    public static function install(): void
    {
        if (!defined('GLPI_LOCAL_I18N_DIR')) {
            return;
        }
        $dir = GLPI_LOCAL_I18N_DIR . '/' . self::FOLDER;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            trigger_error(sprintf('Custom Branding: unable to create %s, labels keep their name.', $dir), E_USER_WARNING);
            return;
        }

        // Écrit à la main : la clé avec contexte contient le caractère \004, invisible avec var_export.
        $content = <<<'PHP'
            <?php

            // Créé par le plugin Custom Branding (supprimé à sa désinstallation).
            return [
                "phone\004Number" => 'Référence de contrat',
                "person\004Title" => 'Fonction',
                'User title'      => ["Fonction d'utilisateur", "Fonctions d'utilisateur", "Fonctions d'utilisateur"],
                'Initial contract period' => 'Durée du contrat',
                'Email alarms'            => "Période d'alerte",
            ];

            PHP;
        if (@file_put_contents($dir . '/fr_FR.php', $content) === false) {
            trigger_error(sprintf('Custom Branding: unable to write to %s.', $dir), E_USER_WARNING);
            return;
        }
        self::clearCache();
    }

    /**
     * @return void
     */
    public static function uninstall(): void
    {
        if (!defined('GLPI_LOCAL_I18N_DIR')) {
            return;
        }
        $dir = GLPI_LOCAL_I18N_DIR . '/' . self::FOLDER;
        if (is_file($dir . '/fr_FR.php')) {
            @unlink($dir . '/fr_FR.php');
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
        self::clearCache();
    }

    /**
     * Les traductions sont en cache : le vider pour que le libellé change tout de suite.
     *
     * @return void
     */
    private static function clearCache(): void
    {
        if (class_exists('Glpi\Cache\CacheManager')) {
            (new \Glpi\Cache\CacheManager())->getTranslationsCacheInstance()->clear();
        }
    }
}
