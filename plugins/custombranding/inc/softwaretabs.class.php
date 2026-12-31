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
 * Onglets retirés de la fiche d'une application (menu « Software », les applicatifs de GLPI), pour
 * tous les profils (GLPI 11 et 12). Réglage à part de celui du matériel : « Éléments » (serveurs de
 * l'application) y porte la même clé que l'onglet « Applicatifs » d'un matériel, retiré d'origine.
 * Mécanisme commun : PluginCustombrandingFormtabs.
 *
 * Reste toujours affiché : l'onglet principal.
 *
 *  - stockage : clé « software_tabs_hidden » de la configuration (ex. ["ManualLink$1"]), chaîne
 *    vide = réglage d'origine (DEFAULTS : ceux des onglets retirés du matériel qui existent ici) ;
 *  - script : servi par front/softwaretabs.js.php, sur la seule page de cette fiche.
 */
class PluginCustombrandingSoftwaretabs extends PluginCustombrandingFormtabs
{
    public const CONFIG_KEY = 'software_tabs_hidden';

    public const SECTION = 'software_tabs';

    /**
     * Onglets retirés tant que le réglage n'a pas été enregistré : Certificats, Domaines, Base de
     * connaissances, Problèmes, Changements, Projets, Liens, Notes.
     */
    public const DEFAULTS = [
        'Certificate_Item$1', 'Domain_Item$1', 'KnowbaseItem_Item$1', 'Item_Problem$1', 'Change_Item$1',
        'Item_Project$1', 'ManualLink$1', 'Notepad$1',
    ];

    protected const FORMS = ['Appliance' => 'appliance.form.php'];

    protected static function getCardTitle(): string
    {
        return __('Software form tabs', 'custombranding');
    }

    /**
     * @return CommonGLPI[]
     */
    protected static function getSampleItems(): array
    {
        return array_filter([self::getFirstItem('Appliance')]);
    }

    protected static function getFallbackChoices(): array
    {
        $plural = Session::getPluralNumber();
        return [
            'Certificate_Item$1'  => ['title' => _n('Certificate', 'Certificates', $plural), 'icon' => 'ti ti-certificate'],
            'Domain_Item$1'       => ['title' => _n('Domain', 'Domains', $plural), 'icon' => 'ti ti-world-www'],
            'KnowbaseItem_Item$1' => ['title' => __('Knowledge base'), 'icon' => 'ti ti-lifebuoy'],
            'Item_Problem$1'      => ['title' => _n('Problem', 'Problems', $plural), 'icon' => 'ti ti-alert-triangle'],
            'Change_Item$1'       => ['title' => _n('Change', 'Changes', $plural), 'icon' => 'ti ti-clipboard-check'],
            'Item_Project$1'      => ['title' => _n('Project', 'Projects', $plural), 'icon' => 'ti ti-layout-kanban'],
            'ManualLink$1'        => ['title' => _n('Link', 'Links', $plural), 'icon' => 'ti ti-link'],
            'Notepad$1'           => ['title' => _n('Note', 'Notes', $plural), 'icon' => 'ti ti-notes'],
        ];
    }
}
