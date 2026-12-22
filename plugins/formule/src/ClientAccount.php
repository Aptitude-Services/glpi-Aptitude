<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use PluginCustombrandingClientaccount;

/**
 * Compte client ou compte Aptitude ? La règle est dans le plugin custombranding
 * (PluginCustombrandingClientaccount) : un compte client n'a aucune habilitation sur l'entité
 * racine. Sans ce plugin, la même règle est appliquée ici.
 */
final class ClientAccount
{
    /** Le compte connecté est un compte client. */
    public static function isClient(): bool
    {
        if (class_exists(PluginCustombrandingClientaccount::class)) {
            return PluginCustombrandingClientaccount::isClient();
        }

        $entities = $_SESSION['glpiactiveprofile']['entities'] ?? null;
        if (!is_array($entities) || $entities === []) {
            // Pas de session (tâche automatique, ligne de commande).
            return false;
        }
        foreach ($entities as $key => $entity) {
            if ((int) (is_array($entity) && isset($entity['id']) ? $entity['id'] : $key) === 0) {
                return false;
            }
        }
        return true;
    }

    /** Cet utilisateur n'a aucune habilitation sur l'entité racine. */
    public static function isClientUser(int $users_id): bool
    {
        return countElementsInTable('glpi_profiles_users', ['users_id' => $users_id, 'entities_id' => 0]) === 0;
    }
}
