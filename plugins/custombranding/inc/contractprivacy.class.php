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
 * Coûts et fournisseurs d'un contrat, réservés à notre équipe (GLPI 12). Pour un compte client,
 * admin ou utilisateur, quels que soient les droits de son profil :
 *  - liste des contrats, recherche et exports : ni coût, ni budget, ni fournisseur, ni entité ;
 *    liste d'un matériel : pas de coût du contrat ;
 *  - fiche : onglets « Coûts » et « Fournisseurs » vides, lignes correspondantes de l'historique
 *    retirées, comme celles qui nomment les responsables du contrat (plugin formule) ; onglet
 *    « Contrats » d'un matériel sans fournisseur ni entité ;
 *  - fiche d'un budget qui paie un contrat : onglets de dépenses vides ;
 *  - lecture d'un coût ou d'un fournisseur de contrat refusée partout (hook « item_can »), y
 *    compris dans l'API ; liste des coûts vide (hook « add_default_where ») ;
 *  - pages des coûts : voir PluginCustombrandingClientpages.
 */
class PluginCustombrandingContractprivacy
{
    /** Objets liés à un contrat, fermés à un compte client. */
    public const CLOSED_TYPES = ['ContractCost', 'Contract_Supplier'];

    /** Tables dont aucune colonne n'est montrée dans la liste des contrats. */
    private const CONTRACT_TABLES = ['glpi_contractcosts', 'glpi_budgets', 'glpi_suppliers', 'glpi_entities'];

    /**
     * Ligne d'historique qui nomme les responsables d'un contrat, écrite par le plugin formule
     * (ContractEngineer::save()). Le premier libellé est celui des lignes déjà enregistrées.
     */
    private const ENGINEERS_HISTORY = '#^\s*(?:Ingénieurs responsables|Responsable) :#u';

    /** @var int onglets en cours de capture */
    private static $capturing = 0;

    // ---------------------------------------------------------------------------------------
    // Listes, recherche, exports
    // ---------------------------------------------------------------------------------------

    /**
     * @param string $itemtype
     * @param array  $options identifiant => définition
     *
     * @return int[]
     */
    private static function hiddenOptions(string $itemtype, array $options): array
    {
        $ids = [];
        foreach ($options as $id => $option) {
            if (!is_numeric($id) || !is_array($option)) {
                continue;
            }
            $table = $option['table'] ?? '';
            if (
                $table === 'glpi_contractcosts'
                || ($itemtype === 'Contract' && (in_array($table, self::CONTRACT_TABLES, true) || ($option['field'] ?? '') === 'is_recursive'))
            ) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }

    /**
     * GLPI construit les options d'un type (fonction « getAddSearchOptionsNew ») : celles des
     * coûts sont exclues, par le mécanisme des critères exclus d'un profil.
     *
     * @param mixed $itemtype
     *
     * @return void
     */
    public static function excludeOptions($itemtype): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (
            is_string($itemtype)
            && ($itemtype === 'Contract' || in_array($itemtype, $CFG_GLPI['contract_types'] ?? [], true))
            && is_a($itemtype, CommonDBTM::class, true)
            && PluginCustombrandingClientaccount::isClient()
        ) {
            // Les options d'un matériel qui viennent de ses contrats n'en font pas partie (Contract::rawSearchOptionsToAdd()).
            $options = (new $itemtype())->searchOptions();
            foreach ($itemtype === 'Contract' ? [] : Contract::rawSearchOptionsToAdd() as $option) {
                $options[$option['id']] = $option;
            }
            PluginCustombrandingSearchoptions::exclude($itemtype, self::hiddenOptions($itemtype, $options));
        }
    }

    /**
     * Retire ces options pour de bon : une colonne enregistrée dans les préférences ou un critère
     * écrit dans l'adresse n'a plus d'effet. « Contract » est toujours traité : on peut chercher
     * un matériel par son contrat.
     *
     * @param mixed[] $itemtypes
     *
     * @return void
     */
    private static function removeOptions(array $itemtypes): void
    {
        if (!PluginCustombrandingClientaccount::isClient()) {
            return;
        }
        foreach (array_unique(array_merge(['Contract'], array_filter($itemtypes, 'is_string'))) as $itemtype) {
            PluginCustombrandingSearchoptions::edit($itemtype, static function (array $options) use ($itemtype): array {
                return array_diff_key($options, array_flip(self::hiddenOptions($itemtype, $options)));
            });
        }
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
        self::removeOptions([is_array($params) ? ($params['itemtype'] ?? null) : null]);
    }

    /**
     * Hook « post_init » : rechargement d'une liste, exports, recherche globale.
     *
     * @return void
     */
    public static function postInit(): void
    {
        $types = PluginCustombrandingSearchoptions::getListedTypes();
        if ($types !== null) {
            self::removeOptions($types);
        }
    }

    /**
     * Hook « add_default_where » : aucune ligne de coût ou de fournisseur de contrat (API).
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;

        if (
            (in_array($itemtype, self::CLOSED_TYPES, true) && PluginCustombrandingClientaccount::isClient())
            || ($itemtype === 'Log' && self::isClientApi())
        ) {
            $criteria[] = [getTableForItemType($itemtype) . '.id' => 0];
        }
        return [$itemtype, $criteria];
    }

    // ---------------------------------------------------------------------------------------
    // Historique par l'API
    // ---------------------------------------------------------------------------------------

    /**
     * @return bool appel de l'API par un compte client
     */
    private static function isClientApi(): bool
    {
        return PluginCustombrandingClientaccount::isClient() && !isCommandLine() && isAPI();
    }

    /**
     * @return bool appel de l'API qui lit ; « getMultipleItems » lit quelle que soit la méthode
     */
    private static function isReadCall(): bool
    {
        return !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || stripos(rawurldecode($_SERVER['REQUEST_URI'] ?? ''), 'getMultipleItems') !== false;
    }

    /**
     * Hook « item_can », pour tous les types : par l'API, un compte client n'a pas l'historique.
     * À l'écran, ses lignes sont filtrées une à une (PluginCustombrandingIdprivacy) ; l'API les
     * donne brutes, avec les noms des entités et des fournisseurs. GLPI vérifie le droit sur
     * l'objet avant celui sur l'historique : le droit est retiré ici, le temps de l'appel.
     *
     * Jamais dans un appel qui écrit : GLPI compare les droits de la session à ceux d'un profil
     * avant de l'attribuer, un admin client ne pourrait plus créer d'autre admin.
     *
     * @param CommonDBTM $item
     *
     * @return void
     */
    public static function closeApiHistory($item): void
    {
        if (!empty($_SESSION['glpiactiveprofile']['logs']) && self::isClientApi() && self::isReadCall()) {
            $_SESSION['glpiactiveprofile']['logs'] = 0;
        }
    }

    // ---------------------------------------------------------------------------------------
    // Droits
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « item_can » sur ContractCost et Contract_Supplier.
     *
     * @param CommonDBTM $item
     *
     * @return void
     */
    public static function itemCan($item): void
    {
        if (PluginCustombrandingClientaccount::isClient()) {
            // Valeur différente du droit demandé : GLPI refuse.
            $item->right = 0;
        }
    }

    /**
     * Hook « pre_item_add » sur ContractCost et Contract_Supplier : GLPI n'appelle pas « item_can »
     * pour une création.
     *
     * @param CommonDBTM $item
     *
     * @return void
     */
    public static function preAdd($item): void
    {
        if (PluginCustombrandingClientaccount::isClient()) {
            Session::addMessageAfterRedirect(__('Contracts are managed by your service provider.', 'custombranding'), false, ERROR);
            $item->input = false;
        }
    }

    /**
     * Hook « redefine_api_schemas » (API v2) : ni les coûts d'un contrat, ni l'objet « coût ».
     *
     * @param array $data ['controller' => …, 'schemas' => …]
     *
     * @return array
     */
    public static function redefineApiSchemas(array $data): array
    {
        $rule = static function (): bool {
            return !PluginCustombrandingClientaccount::isClient();
        };
        if (isset($data['schemas']['Contract']['properties']['costs'])) {
            $data['schemas']['Contract']['properties']['costs']['x-rights-conditions'] = ['read' => $rule];
        }
        if (isset($data['schemas']['ContractCost'])) {
            $data['schemas']['ContractCost']['x-rights-conditions'] = ['read' => $rule];
        }
        return $data;
    }

    // ---------------------------------------------------------------------------------------
    // Fiches
    // ---------------------------------------------------------------------------------------

    /**
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => classe de l'onglet, …]]
     *
     * @return bool onglet vide pour un compte client
     */
    private static function isClosedTab($params): bool
    {
        if (!is_array($params) || !PluginCustombrandingClientaccount::isClient()) {
            return false;
        }
        $item = $params['item'] ?? null;
        $tab  = $params['options']['itemtype'] ?? null;
        if ($item instanceof Contract) {
            return in_array($tab, self::CLOSED_TYPES, true);
        }
        // « Principal » (dépenses par entité) et « Éléments » d'un budget.
        return $item instanceof Budget
            && $tab === Budget::class
            && countElementsInTable('glpi_contractcosts', ['budgets_id' => $item->getID()]) > 0;
    }

    /**
     * Hook « pre_show_tab ».
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::isClosedTab($params)) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab » : contenu jeté.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        if (self::$capturing > 0 && self::isClosedTab($params)) {
            self::$capturing--;
            ob_end_clean();
        }
    }

    /**
     * Ligne d'historique d'un contrat qui parle de ses coûts, de ses fournisseurs ou de ses
     * responsables.
     *
     * @param string $field  champ modifié
     * @param string $change texte de la modification, sans balises HTML
     *
     * @return bool
     */
    public static function isClosedHistory(string $field, string $change): bool
    {
        $itemtype = $_REQUEST['_itemtype'] ?? $_REQUEST['itemtype'] ?? null;
        return $itemtype === 'Contract'
            && (
                in_array(trim($field), [ContractCost::getTypeName(1), Supplier::getTypeName(1), Contract_Supplier::getTypeName(1)], true)
                || preg_match(self::ENGINEERS_HISTORY, $change) === 1
            );
    }

    /**
     * Retire des colonnes d'un tableau de GLPI, d'après leur titre.
     *
     * @param string   $html
     * @param string[] $titles
     *
     * @return string
     */
    public static function removeColumns(string $html, array $titles): string
    {
        $removed = [];
        $columns = 0;
        return preg_replace_callback('#<tr\b[^>]*>.*?</tr>#s', static function (array $row) use ($titles, &$removed, &$columns): string {
            if (preg_match_all('#<t([hd])\b[^>]*>.*?</t\1>#s', $row[0], $cells) === false) {
                return $row[0];
            }
            if ($columns === 0) {
                foreach ($cells[0] as $index => $cell) {
                    if (in_array(trim(html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $titles, true)) {
                        $removed[] = $index;
                    }
                }
                $columns = count($cells[0]);
            }
            if ($removed === [] || count($cells[0]) !== $columns) {
                return $row[0];
            }
            $index = -1;
            return preg_replace_callback('#<t([hd])\b[^>]*>.*?</t\1>#s', static function (array $cell) use ($removed, &$index): string {
                $index++;
                return in_array($index, $removed, true) ? '' : $cell[0];
            }, $row[0]) ?? $row[0];
        }, $html) ?? $html;
    }
}
