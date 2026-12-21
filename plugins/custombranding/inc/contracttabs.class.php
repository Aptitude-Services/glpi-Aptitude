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
 * Onglets retirés de la fiche contrat, pour tous les profils (GLPI 11 et 12).
 * Mécanisme commun : PluginCustombrandingFormtabs.
 *
 * Les données ne changent pas : coûts, fournisseurs, liens, notes et articles de la base de
 * connaissances restent liés au contrat (et les fournisseurs visibles depuis leur fiche).
 *
 * Reste toujours affiché : l'onglet principal.
 *
 *  - stockage : clé « contract_tabs_hidden » de la configuration (ex. ["ContractCost$1","Notepad$1"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-21) ;
 *  - script : servi par front/contracttabs.js.php, sur la seule page de la fiche contrat.
 */
class PluginCustombrandingContracttabs extends PluginCustombrandingFormtabs
{
    public const CONFIG_KEY = 'contract_tabs_hidden';

    public const SECTION = 'contract_tabs';

    /** Onglets retirés tant que le réglage n'a pas été enregistré : Coûts, Fournisseurs, Liens, Notes, Base de connaissances. */
    public const DEFAULTS = ['ContractCost$1', 'Contract_Supplier$1', 'ManualLink$1', 'Notepad$1', 'KnowbaseItem_Item$1'];

    protected const ITEMTYPE = 'Contract';

    protected const FORM_FILE = 'contract.form.php';

    protected const PROTECTED_TABS = ['Contract$main'];

    protected static function getCardTitle(): string
    {
        return __('Contract form tabs', 'custombranding');
    }

    /**
     * Premier contrat (hors corbeille et gabarits) : GLPI ne montre certains onglets que sur
     * un contrat enregistré.
     *
     * @return CommonGLPI|null
     */
    protected static function getSampleItem(): ?CommonGLPI
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT' => 'id',
            'FROM'   => Contract::getTable(),
            'WHERE'  => ['is_deleted' => 0, 'is_template' => 0],
            'ORDER'  => 'id',
            'LIMIT'  => 1,
        ]);
        foreach ($rows as $row) {
            $contract = new Contract();
            if ($contract->getFromDB((int) $row['id'])) {
                return $contract;
            }
        }
        return null;
    }

    protected static function getFallbackChoices(): array
    {
        $plural = Session::getPluralNumber();
        return [
            'ContractCost$1'      => ['title' => _n('Cost', 'Costs', $plural), 'icon' => 'ti ti-coin'],
            'Contract_Supplier$1' => ['title' => _n('Supplier', 'Suppliers', $plural), 'icon' => 'ti ti-truck-loading'],
            'ManualLink$1'        => ['title' => _n('Link', 'Links', $plural), 'icon' => 'ti ti-link'],
            'Notepad$1'           => ['title' => _n('Note', 'Notes', $plural), 'icon' => 'ti ti-notes'],
            'KnowbaseItem_Item$1' => ['title' => __('Knowledge base'), 'icon' => 'ti ti-lifebuoy'],
        ];
    }
}
