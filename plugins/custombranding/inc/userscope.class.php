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
 * Un admin client gère les utilisateurs de ses entités, et seulement eux (GLPI 12).
 *
 * Les droits viennent du profil (Administration > Profils > Administration >
 * Utilisateurs : lecture, création, modification, suppression, purge). Règles ajoutées,
 * pour les comptes clients seulement (PluginCustombrandingClientaccount::isClient) :
 *
 *  - modifier, supprimer ou purger un utilisateur : toutes ses habilitations sont dans
 *    les entités actives de l'admin, et il n'a pas plus de droits que lui ;
 *  - ajouter, modifier ou supprimer une de ses adresses e-mail : même règle ;
 *  - créer un utilisateur : sa première habilitation va dans une entité de l'admin ;
 *  - habilitations (onglet Habilitations, création d'un utilisateur, API) : jamais dans
 *    une entité hors de portée de l'admin, et seulement avec les profils User et Admin ou
 *    ceux de cette entité (PluginCustombrandingProfilechoice).
 *
 * Les comptes Aptitude (habilités sur la racine), la ligne de commande et les tâches
 * automatiques ne sont pas concernés.
 */
class PluginCustombrandingUserscope
{
    /** Création d'un utilisateur en cours : GLPI enregistre ses adresses avant son habilitation. */
    private static bool $creating = false;

    /**
     * Hook « item_can » sur User, pour un compte client :
     *  - voir un autre utilisateur demande qu'il ait une habilitation dans une de ses
     *    entités (PluginCustombrandingUservisibility) ;
     *  - le modifier, le supprimer ou le purger demande qu'il soit entièrement dans ses
     *    entités.
     *
     * @param User $user
     *
     * @return void
     */
    public static function itemCan($user): void
    {
        if (!$user instanceof User || !in_array($user->right, [READ, UPDATE, DELETE, PURGE], true) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        $users_id = (int) ($user->fields['id'] ?? 0);
        if ($users_id <= 0 || $users_id === (int) Session::getLoginUserID()) {
            return;
        }

        $allowed = $user->right === READ
            ? PluginCustombrandingUservisibility::canSee($users_id)
            : self::isInScope($user);
        if (!$allowed) {
            // Valeur différente du droit demandé : GLPI refuse.
            $user->right = 0;
        }
    }

    /**
     * Hook « item_can » sur UserEmail. Une adresse est un élément à part : GLPI n'appelle pas
     * itemCan() ci-dessus pour son utilisateur.
     *
     * @param UserEmail $email
     *
     * @return void
     */
    public static function itemCanEmail($email): void
    {
        if (
            $email instanceof UserEmail
            && in_array($email->right, [UPDATE, DELETE, PURGE], true)
            && PluginCustombrandingClientaccount::isClient()
            && !self::canEditEmails((int) ($email->fields['users_id'] ?? 0))
        ) {
            $email->right = 0;
        }
    }

    /**
     * Hooks « pre_item_add » et « pre_item_update » sur UserEmail : l'utilisateur à qui l'adresse
     * est donnée. GLPI n'appelle pas « item_can » pour une création.
     *
     * @param UserEmail $email
     *
     * @return void
     */
    public static function checkEmail($email): void
    {
        if (!$email instanceof UserEmail || !is_array($email->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        if (!self::canEditEmails((int) ($email->input['users_id'] ?? $email->fields['users_id'] ?? 0))) {
            self::refuse($email, __('You cannot change the email addresses of this user.', 'custombranding'));
        }
    }

    /**
     * @param int $users_id
     *
     * @return bool ses propres adresses, ou celles d'un utilisateur qu'il peut modifier
     */
    private static function canEditEmails(int $users_id): bool
    {
        if ($users_id === (int) Session::getLoginUserID()) {
            return true;
        }

        $user = new User();
        if ($users_id <= 0 || !$user->getFromDB($users_id)) {
            return false;
        }

        return self::isInScope($user)
            || (self::$creating && Profile_User::getUserEntities($users_id, false) === []);
    }

    /**
     * @param User $user
     *
     * @return bool l'utilisateur n'a d'habilitations que dans les entités actives de
     *              l'admin, et pas plus de droits que lui
     */
    public static function isInScope(User $user): bool
    {
        $users_id = (int) $user->fields['id'];
        $entities = Profile_User::getUserEntities($users_id, true);

        return $entities !== []
            && Session::haveAccessToAllOfEntities($entities)
            && $user->currentUserHaveMoreRightThan($users_id);
    }

    /**
     * Hook « pre_item_add » sur User : entité et profil de la première habilitation.
     *
     * @param User $user
     *
     * @return void
     */
    public static function preAddUser($user): void
    {
        if (!$user instanceof User || !is_array($user->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        // Sans entité choisie, GLPI prend l'entité active (User::post_addItem).
        $entities_id = (int) ($user->input['_entities_id'] ?? $_SESSION['glpiactive_entity'] ?? -1);
        if (isset($user->input['_entities_id']) && !Session::haveAccessToEntity($entities_id)) {
            self::refuse($user);
        } elseif (!PluginCustombrandingProfilechoice::isAllowed(PluginCustombrandingProfilechoice::profileForNewUser($user->input), $entities_id)) {
            // Profil choisi, ou profil par défaut si aucun : User, Admin ou profil de l'entité.
            self::refuseProfile($user);
        }
        PluginCustombrandingUservisibility::checkSupervisor($user);
        PluginCustombrandingEntitytitles::checkAssigned($user);
        self::$creating = is_array($user->input);
    }

    /**
     * Hook « pre_item_update » sur User : supérieur et fonction choisis dans les entités de l'admin.
     *
     * @param User $user
     *
     * @return void
     */
    public static function preUpdateUser($user): void
    {
        PluginCustombrandingUservisibility::checkSupervisor($user);
        PluginCustombrandingEntitytitles::checkAssigned($user);
    }

    /**
     * Hook « pre_item_add » sur Profile_User : une habilitation dans une entité de l'admin.
     *
     * @param Profile_User $authorization
     *
     * @return void
     */
    public static function preAddAuthorization($authorization): void
    {
        if (!$authorization instanceof Profile_User || !is_array($authorization->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        $entities_id = (int) ($authorization->input['entities_id'] ?? -1);
        if (!Session::haveAccessToEntity($entities_id)) {
            self::refuse($authorization);
        } elseif (!PluginCustombrandingProfilechoice::isAllowed((int) ($authorization->input['profiles_id'] ?? 0), $entities_id)) {
            self::refuseProfile($authorization);
        }
    }

    /**
     * Hook « pre_item_update » sur Profile_User : pas de déplacement hors de portée.
     *
     * @param Profile_User $authorization
     *
     * @return void
     */
    public static function preUpdateAuthorization($authorization): void
    {
        if (!$authorization instanceof Profile_User || !is_array($authorization->input) || !PluginCustombrandingClientaccount::isClient()) {
            return;
        }

        if (
            !Session::haveAccessToEntity((int) ($authorization->fields['entities_id'] ?? -1))
            || (
                isset($authorization->input['entities_id'])
                && !Session::haveAccessToEntity((int) $authorization->input['entities_id'])
            )
        ) {
            self::refuse($authorization);
            return;
        }

        $old_profile = (int) ($authorization->fields['profiles_id'] ?? 0);
        $profiles_id = (int) ($authorization->input['profiles_id'] ?? $old_profile);
        $entities_id = (int) ($authorization->input['entities_id'] ?? $authorization->fields['entities_id'] ?? -1);
        // Une habilitation existante d'un autre profil commun reste modifiable, sans changer de profil.
        if (
            ($profiles_id !== $old_profile || PluginCustombrandingEntityprofiles::isEntityProfile($profiles_id))
            && !PluginCustombrandingProfilechoice::isAllowed($profiles_id, $entities_id)
        ) {
            self::refuseProfile($authorization);
        }
    }

    /**
     * @param CommonDBTM $item
     *
     * @return void
     */
    private static function refuseProfile(CommonDBTM $item): void
    {
        $item->input = false;
        $names       = PluginCustombrandingProfilechoice::ALLOWED_NAMES;
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e(sprintf(
                __('You can only assign the %1$s and %2$s profiles, or those of your organization.', 'custombranding'),
                $names[0],
                $names[1]
            )),
            false,
            ERROR
        );
    }

    /**
     * @param CommonDBTM  $item
     * @param string|null $message
     *
     * @return void
     */
    private static function refuse(CommonDBTM $item, ?string $message = null): void
    {
        $item->input = false;
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e($message ?? __('You can only attach a user to your own entities.', 'custombranding')),
            false,
            ERROR
        );
    }
}
