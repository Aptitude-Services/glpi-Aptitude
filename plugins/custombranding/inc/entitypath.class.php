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
 * Nom de l'entité active affiché dans l'en-tête et le menu utilisateur.
 *
 * GLPI y affiche le chemin complet de l'entité (« Aptitude > HUDSON »), même quand
 * l'utilisateur n'est habilité que sur « HUDSON ». Le nom affiché commence ici à
 * la première entité sur laquelle l'utilisateur a une habilitation.
 *
 * Seul le libellé change : les droits et les données visibles restent ceux de GLPI.
 *
 * Code volontairement compatible PHP 7.4 (minimum de GLPI 10).
 */
class PluginCustombrandingEntitypath
{
    /** Garde-fou contre une arborescence corrompue (boucle entre entités). */
    private const MAX_DEPTH = 50;

    /**
     * Réécrit $_SESSION['glpiactive_entity_name'] à partir de la première entité habilitée.
     *
     * Exemple : habilité sur « HUDSON » seulement, l'utilisateur voit
     * « HUDSON (arborescence) » au lieu de « Aptitude > HUDSON (arborescence) ».
     * Un utilisateur habilité sur l'entité racine garde le libellé de GLPI, inchangé.
     *
     * @return void
     */
    public static function applyToSession(): void
    {
        if (
            !isset($_SESSION['glpiactive_entity'], $_SESSION['glpiactiveprofile']['entities'])
            || !is_array($_SESSION['glpiactiveprofile']['entities'])
        ) {
            return;
        }

        $habilitations = [];
        foreach ($_SESSION['glpiactiveprofile']['entities'] as $habilitation) {
            if (isset($habilitation['id'])) {
                $habilitations[(int) $habilitation['id']] = true;
            }
        }

        // Chemin de la racine vers l'entité active.
        $chain = self::getChain((int) $_SESSION['glpiactive_entity']);

        // Première entité du chemin sur laquelle l'utilisateur est habilité.
        $first_visible = null;
        foreach ($chain as $index => $entities_id) {
            if (isset($habilitations[$entities_id])) {
                $first_visible = $index;
                break;
            }
        }
        if ($first_visible === null || $first_visible === 0) {
            // Habilité dès la racine (chemin complet légitime), ou cas imprévu : libellé de GLPI conservé.
            return;
        }

        $names = [];
        foreach (array_slice($chain, $first_visible) as $entities_id) {
            $names[] = (string) getTreeLeafValueName('glpi_entities', $entities_id);
        }
        $name = implode(' > ', $names);

        // Même suffixe que GLPI (Session::changeActiveEntities()).
        if (!empty($_SESSION['glpientity_fullstructure'])) {
            $name = sprintf(__('%1$s (%2$s)'), $name, __('full structure'));
        } elseif (!empty($_SESSION['glpiactive_entity_recursive'])) {
            $name = sprintf(__('%1$s (%2$s)'), $name, __('tree structure'));
        }

        $_SESSION['glpiactive_entity_name'] = $name;
    }

    /**
     * Identifiants des entités, de la racine jusqu'à l'entité donnée (incluse).
     *
     * @param int $entities_id
     *
     * @return int[]
     */
    private static function getChain(int $entities_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $chain   = [];
        $current = $entities_id;
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            array_unshift($chain, $current);
            if ($current === 0) {
                break;
            }

            $parent = null;
            $rows   = $DB->request([
                'SELECT' => ['entities_id'],
                'FROM'   => 'glpi_entities',
                'WHERE'  => ['id' => $current],
            ]);
            foreach ($rows as $row) {
                $parent = $row['entities_id'];
            }
            if ($parent === null || (int) $parent < 0 || (int) $parent === $current) {
                break;
            }
            $current = (int) $parent;
        }

        return $chain;
    }
}
