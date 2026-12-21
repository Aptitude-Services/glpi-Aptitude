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
 * Un compte client ne voit que les contrats de ses entités (GLPI 12).
 *
 * GLPI montre aussi les contrats d'une entité parente marqués « sous-entités »
 * (récursifs), par exemple un contrat de la racine. Ils sont retirés, pour les comptes
 * clients seulement :
 *  - liste des contrats et recherches (hook « add_default_where ») ;
 *  - fiche d'un contrat (hook « item_can » : GLPI refuse l'accès, la modification, la
 *    suppression).
 *
 * Les listes déroulantes de contrats (ajouter un contrat à un matériel…) n'ont pas de
 * point d'accroche dans GLPI 12 : elles ne sont pas filtrées.
 */
class PluginCustombrandingContractscope
{
    /**
     * Hook « add_default_where » : critère ajouté à la recherche des contrats.
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;

        if ($itemtype === 'Contract' && PluginCustombrandingClientaccount::isClient()) {
            $entities   = PluginCustombrandingClientaccount::activeEntities();
            $criteria[] = $entities === []
                ? ['glpi_contracts.id' => 0]
                : ['glpi_contracts.entities_id' => $entities];
        }

        return [$itemtype, $criteria];
    }

    /**
     * Hook « item_can » sur Contract : lire, modifier, supprimer ou purger un contrat
     * demande qu'il soit dans une entité active du compte client.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function itemCan($contract): void
    {
        if (
            !$contract instanceof Contract
            || !in_array($contract->right, [READ, UPDATE, DELETE, PURGE], true)
            || !PluginCustombrandingClientaccount::isClient()
            || $contract->isNewItem()
        ) {
            return;
        }

        if (!in_array((int) ($contract->fields['entities_id'] ?? -1), PluginCustombrandingClientaccount::activeEntities(), true)) {
            // Valeur différente du droit demandé : GLPI refuse.
            $contract->right = 0;
        }
    }
}
