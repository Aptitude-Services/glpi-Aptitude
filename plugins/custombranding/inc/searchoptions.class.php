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
 * Options de recherche de GLPI modifiées le temps d'une page (GLPI 12).
 *
 * GLPI n'a pas de point d'accroche pour retirer ou changer une option existante : son cache
 * d'options est modifié. S'il change de forme, un avertissement est écrit et les options
 * restent celles de GLPI.
 */
class PluginCustombrandingSearchoptions
{
    /**
     * @param string   $itemtype
     * @param callable $editor   reçoit et renvoie les options du type : identifiant => définition
     *
     * @return void
     */
    public static function edit(string $itemtype, callable $editor): void
    {
        if ($itemtype !== 'AllAssets' && !is_a($itemtype, CommonDBTM::class, true)) {
            return;
        }

        try {
            $class = '\\Glpi\\Search\\SearchOption';
            $cache = new ReflectionProperty($class, 'search_options_cache');
            foreach ([true, false] as $with_plugins) {
                $class::getOptionsForItemtype($itemtype, $with_plugins);
            }
            $value = $cache->getValue();
            foreach (['_1', '_0'] as $suffix) {
                if (isset($value[$itemtype . $suffix])) {
                    $value[$itemtype . $suffix] = $editor($value[$itemtype . $suffix]);
                }
            }
            $cache->setValue(null, $value);
        } catch (\Throwable $e) {
            trigger_error(
                sprintf('Custom Branding : critères de recherche non adaptés (%s) : %s', $itemtype, $e->getMessage()),
                E_USER_WARNING
            );
        }
    }

    /**
     * Options retirées des listes de critères et de colonnes, par le mécanisme des critères
     * exclus d'un profil.
     *
     * @param string $itemtype
     * @param int[]  $ids
     *
     * @return void
     */
    public static function exclude(string $itemtype, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $excluded = $_SESSION['glpiactiveprofile']['excluded_searchoptions'] ?? [];
        if (!is_array($excluded)) {
            $excluded = json_decode((string) $excluded, true) ?: [];
        }
        $excluded[$itemtype] = array_values(array_unique(array_merge($excluded[$itemtype] ?? [], $ids)));
        $_SESSION['glpiactiveprofile']['excluded_searchoptions'] = $excluded;
    }

    /**
     * Types dont la page en cours affiche une liste, quand elle ne passe pas par le hook
     * « pre_item_list » : rechargement d'une liste, exports, recherche globale.
     *
     * @return string[]|null null si la page n'affiche pas de liste
     */
    public static function getListedTypes(): ?array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#/(ajax/(search|treebrowse)|front/report\.dynamic)\.php$#', $path) === 1) {
            $itemtype = $_REQUEST['itemtype'] ?? $_REQUEST['item_type'] ?? null;
            return is_string($itemtype) ? [$itemtype] : [];
        }
        if (preg_match('#/front/search\.php$#', $path) === 1) {
            return array_values($CFG_GLPI['globalsearch_types'] ?? []);
        }
        return null;
    }
}
