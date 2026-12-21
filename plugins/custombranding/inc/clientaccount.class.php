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
 * Compte client : son profil actif n'a aucune habilitation sur l'entité racine (un
 * utilisateur ou l'admin d'HUDSON, d'une ESN…).
 *
 * C'est le profil (toutes ses entités) qui compte, pas l'entité choisie dans le
 * sélecteur : un technicien Aptitude qui se place sur un client reste un compte Aptitude.
 *
 * Base des fonctions « espace client » (GLPI 12) : frise des tickets, utilisateurs et
 * contrats de ses entités, profils User et Admin, formule dans l'en-tête.
 */
class PluginCustombrandingClientaccount
{
    /**
     * @return bool le compte connecté est un compte client
     */
    public static function isClient(): bool
    {
        $entities = $_SESSION['glpiactiveprofile']['entities'] ?? null;
        if (!is_array($entities) || $entities === []) {
            // Pas de session (tâche automatique, ligne de commande).
            return false;
        }

        foreach ($entities as $key => $entity) {
            $id = is_array($entity) && isset($entity['id']) ? $entity['id'] : $key;
            if ((int) $id === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return bool interface simplifiée (self-service) ou compte client : ce que voit un client
     */
    public static function seesClientView(): bool
    {
        return Session::getCurrentInterface() === 'helpdesk' || self::isClient();
    }

    /**
     * @return int[] entités actives de la session
     */
    public static function activeEntities(): array
    {
        return array_map('intval', array_values($_SESSION['glpiactiveentities'] ?? []));
    }
}
