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
 * Un compte client ne voit que les contrats de ses entités, et ne les modifie pas (GLPI 12).
 *
 * GLPI montre aussi les contrats d'une entité parente marqués « sous-entités »
 * (récursifs), par exemple un contrat de la racine. Ils sont retirés, pour les comptes
 * clients seulement :
 *  - liste des contrats et recherches (hook « add_default_where ») ;
 *  - fiche d'un contrat (hook « item_can » : GLPI refuse l'accès, la modification, la
 *    suppression).
 *
 * Le contrat est fixé par l'ESN : un compte client (même l'admin d'une entité, dont le
 * profil a tous les droits sur les contrats) le consulte sans pouvoir le créer, le modifier
 * ni le supprimer :
 *  - droits de la session ramenés à la lecture (hook « change_profile » et chaque page) :
 *    GLPI affiche la fiche en lecture seule et retire les boutons et actions de modification ;
 *  - refus côté serveur même si les droits de la session ont été rechargés entre-temps
 *    (hooks « item_can » et « pre_item_add »).
 *
 * Les listes déroulantes de contrats (ajouter un contrat à un matériel…) n'ont pas de
 * point d'accroche dans GLPI 12 : elles ne sont pas filtrées.
 */
class PluginCustombrandingContractscope
{
    /** Droits d'un compte client sur les contrats : lire le contrat et ses notes. */
    public const CLIENT_RIGHTS = READ | READNOTE;

    /**
     * Ramène les droits de la session sur les contrats à la lecture, pour un compte client.
     * Appelé à chaque page (initialisation du plugin) et au changement de profil.
     *
     * @return void
     */
    public static function restrictSessionRights(): void
    {
        if (
            isset($_SESSION['glpiactiveprofile']['contract'])
            && PluginCustombrandingClientaccount::isClient()
        ) {
            $_SESSION['glpiactiveprofile']['contract'] = (int) $_SESSION['glpiactiveprofile']['contract'] & self::CLIENT_RIGHTS;
        }
    }

    /**
     * Hook « pre_item_add » sur Contract : un compte client ne crée pas de contrat.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function preAddContract($contract): void
    {
        if ($contract instanceof Contract && PluginCustombrandingClientaccount::isClient()) {
            Session::addMessageAfterRedirect(__('Contracts are managed by your service provider.', 'custombranding'), false, ERROR);
            $contract->input = false;
        }
    }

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
     * Hook « item_can » sur Contract, pour un compte client : lire un contrat demande qu'il
     * soit dans une entité active du compte ; le modifier, le supprimer ou le purger est
     * toujours refusé.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function itemCan($contract): void
    {
        if (
            !$contract instanceof Contract
            || !in_array($contract->right, [READ, UPDATE, CREATE, DELETE, PURGE], true)
            || !PluginCustombrandingClientaccount::isClient()
            || $contract->isNewItem()
        ) {
            return;
        }

        if (
            $contract->right !== READ
            || !in_array((int) ($contract->fields['entities_id'] ?? -1), PluginCustombrandingClientaccount::activeEntities(), true)
        ) {
            // Valeur différente du droit demandé : GLPI refuse.
            $contract->right = 0;
        }
    }
}
