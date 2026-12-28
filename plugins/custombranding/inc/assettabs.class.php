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
 * Onglets retirés des fiches de matériel (ordinateur, matériel réseau, imprimante…), pour tous
 * les profils (GLPI 11 et 12). Un seul réglage pour tous les types de matériel, qui ont presque
 * les mêmes onglets. Mécanisme commun : PluginCustombrandingFormtabs.
 *
 * Les données ne changent pas : problèmes, projets, notes, certificats… restent liés au
 * matériel et visibles depuis l'autre objet.
 *
 * Reste toujours affiché : l'onglet principal.
 *
 *  - stockage : clé « asset_tabs_hidden » de la configuration (ex. ["Item_Line$1","Notepad$1"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-24) ;
 *  - script : servi par front/assettabs.js.php, sur les seules pages de ces fiches.
 */
class PluginCustombrandingAssettabs extends PluginCustombrandingFormtabs
{
    public const CONFIG_KEY = 'asset_tabs_hidden';

    public const SECTION = 'asset_tabs';

    /**
     * Onglets retirés tant que le réglage n'a pas été enregistré : Lignes téléphoniques, Base de
     * connaissances, Problèmes, Changements, Projets, Liens, Notes, Réservations, Certificats,
     * Domaines, Applicatifs.
     */
    public const DEFAULTS = [
        'Item_Line$1', 'KnowbaseItem_Item$1', 'Item_Problem$1', 'Change_Item$1', 'Item_Project$1', 'ManualLink$1',
        'Notepad$1', 'Reservation$1', 'Certificate_Item$1', 'Domain_Item$1', 'Appliance_Item$1',
    ];

    protected const FORMS = [
        'Computer'           => 'computer.form.php',
        'NetworkEquipment'   => 'networkequipment.form.php',
        'Monitor'            => 'monitor.form.php',
        'Printer'            => 'printer.form.php',
        'Phone'              => 'phone.form.php',
        'Peripheral'         => 'peripheral.form.php',
        'Rack'               => 'rack.form.php',
        'Enclosure'          => 'enclosure.form.php',
        'PDU'                => 'pdu.form.php',
        'PassiveDCEquipment' => 'passivedcequipment.form.php',
        'Unmanaged'          => 'unmanaged.form.php',
    ];

    protected static function getCardTitle(): string
    {
        return __('Equipment form tabs', 'custombranding');
    }

    /**
     * Un matériel de chaque type : les onglets proposés sont ceux de tous les types.
     *
     * @return CommonGLPI[]
     */
    protected static function getSampleItems(): array
    {
        return array_filter(array_map([self::class, 'getFirstItem'], array_keys(self::FORMS)));
    }

    protected static function getFallbackChoices(): array
    {
        $plural = Session::getPluralNumber();
        return [
            'Item_Line$1'         => ['title' => Line::getTypeName($plural), 'icon' => 'ti ti-phone-calling'],
            'KnowbaseItem_Item$1' => ['title' => __('Knowledge base'), 'icon' => 'ti ti-lifebuoy'],
            'Item_Problem$1'      => ['title' => _n('Problem', 'Problems', $plural), 'icon' => 'ti ti-alert-triangle'],
            'Change_Item$1'       => ['title' => _n('Change', 'Changes', $plural), 'icon' => 'ti ti-clipboard-check'],
            'Item_Project$1'      => ['title' => _n('Project', 'Projects', $plural), 'icon' => 'ti ti-layout-kanban'],
            'ManualLink$1'        => ['title' => _n('Link', 'Links', $plural), 'icon' => 'ti ti-link'],
            'Notepad$1'           => ['title' => _n('Note', 'Notes', $plural), 'icon' => 'ti ti-notes'],
            'Reservation$1'       => ['title' => _n('Reservation', 'Reservations', $plural), 'icon' => 'ti ti-calendar-event'],
            'Certificate_Item$1'  => ['title' => _n('Certificate', 'Certificates', $plural), 'icon' => 'ti ti-certificate'],
            'Domain_Item$1'       => ['title' => _n('Domain', 'Domains', $plural), 'icon' => 'ti ti-world-www'],
            'Appliance_Item$1'    => ['title' => _n('Appliance', 'Appliances', $plural), 'icon' => 'ti ti-versions'],
        ];
    }
}
