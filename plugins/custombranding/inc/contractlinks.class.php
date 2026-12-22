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
 * Rattachements d'un contrat, pour un compte client (GLPI 12) : il ne rattache ni ne détache
 * un matériel (Contract_Item) ou un document (Document_Item) d'un contrat. Le contrat est fixé
 * par l'ESN, et ses matériels décident du contrat d'un ticket (plugin formule), donc des SLA.
 *
 * GLPI accepte ces liens avec le droit d'écriture d'un seul côté (le matériel, le document) :
 *  - refus côté serveur : création du lien (hook « pre_item_add »), suppression (« item_can ») ;
 *  - onglets « Contrats » d'un matériel et « Documents » d'un contrat en lecture seule : le
 *    contenu de GLPI est jeté (« pre_show_tab », « post_show_tab ») et réaffiché comme pour un
 *    gabarit, sans formulaire d'ajout ni actions groupées.
 *
 * Restent proposés, sans aboutir (GLPI affiche le refus) : « Ajouter / Retirer un document »
 * dans les actions groupées de la liste des contrats, et un contrat choisi dans l'onglet
 * « Éléments » d'un document : aucun point d'accroche ne permet de les retirer.
 */
class PluginCustombrandingContractlinks
{
    /** Onglets dont le contenu est en cours de capture. */
    private static $capturing = 0;

    /**
     * @param CommonDBTM $link lien en cours de création (input) ou existant (fields)
     *
     * @return bool lien entre un contrat et un matériel ou un document
     */
    private static function isContractLink($link): bool
    {
        if ($link instanceof Contract_Item) {
            return true;
        }
        if ($link instanceof Document_Item) {
            $itemtype = is_array($link->input) && isset($link->input['itemtype'])
                ? $link->input['itemtype']
                : ($link->fields['itemtype'] ?? null);
            return $itemtype === Contract::class;
        }
        return false;
    }

    /**
     * Hook « pre_item_add » sur Contract_Item et Document_Item.
     *
     * @param CommonDBTM $link
     *
     * @return void
     */
    public static function preAddLink($link): void
    {
        if (self::isContractLink($link) && PluginCustombrandingClientaccount::isClient()) {
            Session::addMessageAfterRedirect(__('Contracts are managed by your service provider.', 'custombranding'), false, ERROR);
            $link->input = false;
        }
    }

    /**
     * Hook « item_can » sur Contract_Item et Document_Item : modifier ou supprimer le lien.
     *
     * @param CommonDBTM $link
     *
     * @return void
     */
    public static function itemCan($link): void
    {
        if (
            in_array($link->right, [UPDATE, DELETE, PURGE], true)
            && !$link->isNewItem()
            && self::isContractLink($link)
            && PluginCustombrandingClientaccount::isClient()
        ) {
            // Valeur différente du droit demandé : GLPI refuse.
            $link->right = 0;
        }
    }

    /**
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => classe de l'onglet, …]]
     *
     * @return string|null classe de l'onglet à afficher en lecture seule
     */
    private static function readOnlyTab($params): ?string
    {
        if (!is_array($params) || !PluginCustombrandingClientaccount::isClient()) {
            return null;
        }
        $item = $params['item'] ?? null;
        $tab  = $params['options']['itemtype'] ?? null;
        if (!$item instanceof CommonDBTM || $item->isNewItem()) {
            return null;
        }
        if ($tab === Contract_Item::class && !$item instanceof Contract) {
            return $tab; // onglet « Contrats » d'un matériel
        }
        if ($tab === Document_Item::class && $item instanceof Contract) {
            return $tab; // onglet « Documents » d'un contrat
        }
        return null;
    }

    /**
     * Hook « pre_show_tab » : contenu de GLPI mis de côté.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::readOnlyTab($params) !== null) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab » : contenu de GLPI jeté, onglet réaffiché comme pour un gabarit
     * (withtemplate = 2 : la liste seule).
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        $tab = self::readOnlyTab($params);
        if ($tab === null || self::$capturing === 0) {
            return;
        }
        self::$capturing--;
        ob_end_clean();

        if ($tab === Contract_Item::class) {
            ob_start();
            Contract_Item::showForItem($params['item'], 2);
            echo PluginCustombrandingContractprivacy::removeColumns(
                (string) ob_get_clean(),
                [Supplier::getTypeName(1), Entity::getTypeName(1)]
            );
        } else {
            Document_Item::showForItem($params['item'], 2);
        }
    }
}
