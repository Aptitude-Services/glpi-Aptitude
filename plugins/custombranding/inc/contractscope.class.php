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
 *  - refus côté serveur, partout (hooks « item_can » et « pre_item_add ») ;
 *  - sur les pages de contrat, droits de la session ramenés à la lecture : GLPI affiche la
 *    fiche en lecture seule et retire les boutons et actions de modification.
 *
 * Les listes déroulantes de contrats (ajouter un contrat à un matériel…) n'ont pas de
 * point d'accroche dans GLPI 12 : elles ne sont pas filtrées.
 */
class PluginCustombrandingContractscope
{
    /** Droits d'un compte client sur les contrats : lire le contrat et ses notes. */
    public const CLIENT_RIGHTS = READ | READNOTE;

    /** Droit d'origine du profil, gardé en session le temps d'une page de contrat. */
    private const SESSION_KEY = 'custombranding_contract_right';

    /**
     * Compte client, sur une page de contrat : droits de la session ramenés à la lecture.
     * Sur toute autre page, le droit du profil est rétabli : GLPI compare les droits de la
     * session à ceux d'un profil pour savoir si on peut l'attribuer, et un admin client au
     * droit abaissé ne pourrait plus créer un utilisateur Admin.
     *
     * Appelé à chaque page (initialisation du plugin) et au changement de profil.
     *
     * @param bool $reloaded GLPI vient de recharger les droits du profil
     *
     * @return void
     */
    public static function restrictSessionRights(bool $reloaded = false): void
    {
        $saved = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);

        if (!isset($_SESSION['glpiactiveprofile']['contract'])) {
            return;
        }

        $profiles_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if (!$reloaded && is_array($saved) && ($saved['profile'] ?? null) === $profiles_id) {
            $_SESSION['glpiactiveprofile']['contract'] = $saved['right'];
        }

        if (self::isContractRequest() && PluginCustombrandingClientaccount::isClient()) {
            $right = (int) $_SESSION['glpiactiveprofile']['contract'];
            $_SESSION[self::SESSION_KEY] = ['profile' => $profiles_id, 'right' => $right];
            $_SESSION['glpiactiveprofile']['contract'] = $right & self::CLIENT_RIGHTS;
        }
    }

    /**
     * @return bool liste ou fiche des contrats, ou requête Ajax qui porte sur les contrats
     */
    private static function isContractRequest(): bool
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        return preg_match('#/front/contract(\.form)?\.php$#', $path) === 1
            || ($_REQUEST['itemtype'] ?? null) === 'Contract'
            || ($_REQUEST['_itemtype'] ?? null) === 'Contract';
    }

    /**
     * Le menu est gardé en session par GLPI, bouton « Ajouter » compris : retiré pour un
     * compte client (hook « redefine_menus »).
     *
     * @param mixed $menu
     *
     * @return mixed
     */
    public static function adaptMenu($menu)
    {
        // Un profil limité à ses contrats n'en crée pas non plus (PluginCustombrandingTeamcontracts).
        if (is_array($menu) && (PluginCustombrandingClientaccount::isClient() || PluginCustombrandingTeamcontracts::isLimited())) {
            unset(
                $menu['management']['content']['contract']['links']['add'],
                $menu['management']['content']['contract']['links']['template']
            );
        }

        return $menu;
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
