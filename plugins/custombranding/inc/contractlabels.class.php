<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/**
 * Colonnes et critères des contrats dans les listes, pour tous les comptes (GLPI 12).
 *
 *  - « Numéro » d'un contrat s'appelle « Référence de contrat » aussi dans la liste d'un matériel
 *    (ordinateurs, licences…). Dans la liste des contrats, la traduction locale suffit
 *    (PluginCustombrandingUserlabels) ;
 *  - quand le plugin formule calcule le statut du contrat, le statut saisi à la main n'est plus
 *    proposé : deux colonnes « Statut » se contrediraient. La valeur reste en base. Le statut
 *    calculé, l'activité et le responsable prennent sa place, parmi les caractéristiques du
 *    contrat : ailleurs, GLPI ajouterait le nom du groupe au titre de la colonne (« Suivi du
 *    contrat - Statut »). Le plugin formule ne donne pas le responsable à un compte client.
 */
class PluginCustombrandingContractlabels
{
    /** Statut choisi à la main (Contract::rawSearchOptions()). */
    private const MANUAL_STATUS = 31;

    /** Statut calculé et activité (GlpiPlugin\Formule\ContractInfo::SEARCH_STATUS et SEARCH_ACTIVITY). */
    private const COMPUTED_STATUS = 31511;
    private const ACTIVITY        = 31512;

    /** Responsable (GlpiPlugin\Formule\ContractEngineer::SEARCH_ENGINEERS). */
    private const ENGINEERS = 31521;

    /**
     * @param mixed $itemtype
     *
     * @return void
     */
    public static function adaptOptions($itemtype): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if ($itemtype !== 'Contract' && !in_array($itemtype, $CFG_GLPI['contract_types'] ?? [], true)) {
            return;
        }

        PluginCustombrandingSearchoptions::edit($itemtype, static function (array $options): array {
            foreach ($options as $id => $option) {
                if (is_array($option) && ($option['table'] ?? '') === 'glpi_contracts' && ($option['field'] ?? '') === 'num') {
                    $options[$id]['name'] = _x('phone', 'Number');
                }
            }
            if (
                isset($options[self::COMPUTED_STATUS], $options[self::MANUAL_STATUS])
                && ($options[self::MANUAL_STATUS]['table'] ?? '') === 'glpi_states'
            ) {
                $moved   = array_intersect_key($options, [self::COMPUTED_STATUS => true, self::ACTIVITY => true, self::ENGINEERS => true]);
                $ordered = [];
                foreach ($options as $id => $option) {
                    if ($id === self::MANUAL_STATUS) {
                        $ordered += $moved;
                    } elseif (!isset($moved[$id])) {
                        $ordered[$id] = $option;
                    }
                }
                return $ordered;
            }
            return $options;
        });
    }

    /**
     * Hook « pre_item_list » : page de liste.
     *
     * @param mixed $params ['itemtype' => type listé]
     *
     * @return void
     */
    public static function preItemList($params): void
    {
        self::adaptOptions(is_array($params) ? ($params['itemtype'] ?? null) : null);
    }

    /**
     * Hook « post_init » : rechargement d'une liste, exports, recherche globale, et champs
     * proposés par l'action « Modifier » de plusieurs contrats.
     *
     * @return void
     */
    public static function postInit(): void
    {
        foreach (PluginCustombrandingSearchoptions::getListedTypes() ?? [] as $itemtype) {
            self::adaptOptions($itemtype);
        }

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/ajax/(?:massiveaction|dropdownMassiveAction\w*)\.php$#', $path) === 1) {
            self::adaptOptions('Contract');
        }
    }
}
