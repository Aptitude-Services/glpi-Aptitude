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
 * Onglets retirés de la fiche utilisateur, pour tous les profils (GLPI 11 et 12).
 * Mécanisme commun : PluginCustombrandingFormtabs.
 *
 * Les données ne changent pas : réservations, liens, certificats… restent liés à
 * l'utilisateur et visibles depuis l'autre objet.
 *
 * Restent toujours affichés : l'onglet principal et « Habilitations ».
 *
 *  - stockage : clé « user_tabs_hidden » de la configuration (ex. ["Reservation$1","ManualLink$1"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-21) ;
 *  - script : servi par front/usertabs.js.php, sur la seule page de la fiche utilisateur.
 */
class PluginCustombrandingUsertabs extends PluginCustombrandingFormtabs
{
    public const CONFIG_KEY = 'user_tabs_hidden';

    public const SECTION = 'user_tabs';

    /** Onglets retirés tant que le réglage n'a pas été enregistré : Réservations, Liens, Certificats. */
    public const DEFAULTS = ['Reservation$1', 'ManualLink$1', 'Certificate_Item$1'];

    protected const ITEMTYPE = 'User';

    protected const FORM_FILE = 'user.form.php';

    protected const PROTECTED_TABS = ['User$main', 'Profile_User$1'];

    protected static function getCardTitle(): string
    {
        return __('User form tabs', 'custombranding');
    }

    /**
     * Fiche de l'administrateur lui-même.
     *
     * @return CommonGLPI|null
     */
    protected static function getSampleItem(): ?CommonGLPI
    {
        $user    = new User();
        $user_id = Session::getLoginUserID();
        return $user_id !== false && $user->getFromDB((int) $user_id) ? $user : null;
    }

    protected static function getFallbackChoices(): array
    {
        return [
            'Reservation$1'      => ['title' => _n('Reservation', 'Reservations', Session::getPluralNumber()), 'icon' => 'ti ti-calendar-event'],
            'ManualLink$1'       => ['title' => _n('Link', 'Links', Session::getPluralNumber()), 'icon' => 'ti ti-link'],
            'Certificate_Item$1' => ['title' => _n('Certificate', 'Certificates', Session::getPluralNumber()), 'icon' => 'ti ti-certificate'],
        ];
    }
}
