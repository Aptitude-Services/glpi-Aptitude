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

    /**
     * Compte client d'une seule entité : rien ne doit lui montrer qu'il existe des entités.
     * Un compte client habilité sur plusieurs entités garde leur affichage : sans lui, il ne
     * pourrait plus passer de l'une à l'autre.
     *
     * @return bool
     */
    public static function hidesEntities(): bool
    {
        if (!self::isClient()) {
            return false;
        }

        $ids = [];
        foreach ($_SESSION['glpiactiveprofile']['entities'] as $key => $entity) {
            $id  = (int) (is_array($entity) && isset($entity['id']) ? $entity['id'] : $key);
            $ids += is_array($entity) && !empty($entity['is_recursive'])
                ? array_flip(array_map('intval', getSonsOf('glpi_entities', $id)))
                : [$id => true];
        }

        return count($ids) === 1;
    }

    /**
     * @param int $users_id
     *
     * @return bool cet utilisateur n'a aucune habilitation sur l'entité racine
     */
    public static function isClientUser(int $users_id): bool
    {
        return countElementsInTable('glpi_profiles_users', ['users_id' => $users_id, 'entities_id' => 0]) === 0;
    }

    /**
     * Destinataire d'une notification en cours de calcul (hook « item_get_datas »). Une adresse
     * sans compte est traitée comme un client pour un ticket ; les alertes de gestion (contrats,
     * licences…) sont pour notre équipe.
     *
     * @param NotificationTarget $target
     *
     * @return bool
     */
    public static function isClientRecipient($target): bool
    {
        $recipient = $target->recipient_data ?? [];
        $users_id  = ($recipient['itemtype'] ?? null) === User::class ? (int) ($recipient['items_id'] ?? 0) : 0;
        return $users_id > 0
            ? self::isClientUser($users_id)
            : $target->obj instanceof CommonITILObject && !$target->obj->isNewItem();
    }

    /**
     * @param string $email destinataire d'un courriel de ticket
     *
     * @return bool ni un utilisateur habilité sur l'entité racine, ni l'adresse d'administration
     */
    public static function isClientAddress(string $email): bool
    {
        /**
         * @var array $CFG_GLPI
         * @var \DBmysql $DB
         */
        global $CFG_GLPI, $DB;

        if ($email !== '' && strcasecmp($email, (string) ($CFG_GLPI['admin_email'] ?? '')) === 0) {
            return false;
        }
        $ours = $DB->request([
            'COUNT'      => 'total',
            'FROM'       => 'glpi_useremails',
            'INNER JOIN' => [
                'glpi_profiles_users' => [
                    'ON' => ['glpi_profiles_users' => 'users_id', 'glpi_useremails' => 'users_id'],
                ],
            ],
            'WHERE'      => ['glpi_useremails.email' => $email, 'glpi_profiles_users.entities_id' => 0],
        ])->current();
        return (int) $ours['total'] === 0;
    }
}
