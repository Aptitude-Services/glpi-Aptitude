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
 * Marque blanche (espace client, GLPI 12) : un compte client d'une seule entité ne voit
 * nulle part qu'il existe des entités (PluginCustombrandingClientaccount::hidesEntities).
 *
 *  - session : GLPI se croit en « entité unique » et retire de lui-même colonnes, badges et
 *    champs « Entité » et « Sous-entités » ; noms de l'entité active vidés ;
 *  - recherche, listes, exports, API : critères et colonnes d'entité retirés ;
 *  - listes déroulantes : choix proposés directement, sans le titre de leur entité ;
 *  - « Récursif » : toujours « non » à la création, valeur existante gardée à la modification ;
 *    « Entité par défaut » d'un utilisateur : valeur existante gardée ;
 *  - onglet Habilitations d'un utilisateur : sans l'entité ;
 *  - courriels : balises d'entité vides pour un destinataire client.
 *
 * Seul l'affichage change : les droits et les données visibles restent ceux de GLPI.
 */
class PluginCustombrandingEntityprivacy
{
    private const SESSION_KEY = 'custombranding_hides_entities';

    /** @var bool|null */
    private static $active = null;

    /** @var int */
    private static $capturing = 0;

    public static function isActive(): bool
    {
        if (self::$active === null) {
            self::$active = PluginCustombrandingClientaccount::hidesEntities();
        }
        return self::$active;
    }

    /**
     * À chaque page (initialisation du plugin), au changement de profil et d'entité.
     *
     * @return void
     */
    public static function applyToSession(): void
    {
        self::$active = null;

        if (self::isActive()) {
            $_SESSION[self::SESSION_KEY]            = true;
            $_SESSION['glpi_multientitiesmode']     = 0;
            $_SESSION['glpiactive_entity_name']     = '';
            $_SESSION['glpiactive_entity_shortname'] = '';
        } elseif (isset($_SESSION[self::SESSION_KEY])) {
            // Passage à un profil Aptitude : GLPI recalcule le mode (les noms le sont déjà).
            unset($_SESSION[self::SESSION_KEY], $_SESSION['glpi_multientitiesmode']);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Recherche
    // ---------------------------------------------------------------------------------------

    /** Option « Profils (Entité) » des utilisateurs : sa colonne écrit « profil - entité ». */
    private const USER_PROFILE_OPTION = 20;

    /** Option « Profils » qui la remplace, sans l'entité. */
    private const USER_PROFILE_ONLY_OPTION = 7320;

    /**
     * @param string $itemtype
     * @param array  $options options de recherche : identifiant => définition
     *
     * @return int[] options qui montrent une entité ou la récursivité
     */
    private static function entityOptions(string $itemtype, array $options): array
    {
        $ids = [];
        if ($itemtype === User::class && isset($options[self::USER_PROFILE_OPTION])) {
            $ids[] = self::USER_PROFILE_OPTION;
        }
        foreach ($options as $id => $option) {
            if (
                is_numeric($id)
                && is_array($option)
                && (($option['table'] ?? '') === 'glpi_entities' || ($option['field'] ?? '') === 'is_recursive')
            ) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }

    /**
     * GLPI construit les options d'un type (fonction « getAddSearchOptionsNew ») : celles
     * d'entité sont exclues, par le mécanisme des critères exclus d'un profil (listes de
     * critères et de colonnes, API).
     *
     * @param mixed $itemtype
     *
     * @return void
     */
    public static function excludeOptions($itemtype): void
    {
        if (!is_string($itemtype) || !is_a($itemtype, CommonDBTM::class, true) || !self::isActive()) {
            return;
        }

        PluginCustombrandingSearchoptions::exclude($itemtype, self::entityOptions($itemtype, (new $itemtype())->searchOptions()));
    }

    /**
     * Options ajoutées : le profil d'un utilisateur, sans son entité.
     *
     * @param mixed $itemtype
     *
     * @return array
     */
    public static function addedOptions($itemtype): array
    {
        if ($itemtype !== User::class || !self::isActive()) {
            return [];
        }
        return [
            [
                'id'            => self::USER_PROFILE_ONLY_OPTION,
                'table'         => 'glpi_profiles',
                'field'         => 'name',
                'name'          => Profile::getTypeName(Session::getPluralNumber()),
                'forcegroupby'  => true,
                'massiveaction' => false,
                'datatype'      => 'dropdown',
                'joinparams'    => [
                    'beforejoin' => [
                        'table'      => 'glpi_profiles_users',
                        'joinparams' => ['jointype' => 'child'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Retire pour de bon ces options du type affiché : une colonne enregistrée dans les
     * préférences ou un critère écrit dans l'adresse n'a plus d'effet.
     *
     * @param mixed $itemtype
     *
     * @return void
     */
    public static function removeOptions($itemtype): void
    {
        if (!is_string($itemtype) || !self::isActive()) {
            return;
        }
        PluginCustombrandingSearchoptions::edit($itemtype, static function (array $options) use ($itemtype): array {
            return array_diff_key($options, array_flip(self::entityOptions($itemtype, $options)));
        });
    }

    /**
     * Hook « pre_item_list » : page de liste.
     *
     * @param mixed $params ['itemtype' => type listé]
     *
     * @return void
     */
    public static function preItemList($params): void
    {
        self::removeOptions(is_array($params) ? ($params['itemtype'] ?? null) : null);
    }

    /**
     * Hook « post_init » : rechargement d'une liste, exports et recherche globale, qui ne
     * passent pas par « pre_item_list » ; choix d'une liste déroulante.
     *
     * @return void
     */
    public static function postInit(): void
    {
        foreach (PluginCustombrandingSearchoptions::getListedTypes() ?? [] as $itemtype) {
            self::removeOptions($itemtype);
        }

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match(self::GROUPED_LISTS, $path) === 1 && self::isActive()) {
            ob_start([self::class, 'removeEntityGroups']);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Listes déroulantes
    // ---------------------------------------------------------------------------------------

    /** Listes dont GLPI groupe les choix par entité : objets, connexions, acteurs d'un ticket. */
    private const GROUPED_LISTS = '#/ajax/(?:getDropdownValue|getDropdownConnect|actors)\.php$#';

    /**
     * Les choix groupés sous « Entité racine > Client » sont proposés directement, dans le même
     * ordre. Les autres groupes gardent leur titre.
     *
     * @param string $json réponse d'une de ces listes
     *
     * @return string la même, sans groupe d'entité
     */
    public static function removeEntityGroups(string $json): string
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['results'] ?? null)) {
            return $json;
        }

        $results = [];
        foreach ($data['results'] as $result) {
            // Seul le titre d'une entité est un groupe sans identifiant, de type « Entity » ou
            // sans type (liste des connexions).
            if (
                is_array($result)
                && is_array($result['children'] ?? null)
                && !isset($result['id'])
                && ($result['itemtype'] ?? Entity::class) === Entity::class
            ) {
                array_push($results, ...array_values($result['children']));
            } else {
                $results[] = $result;
            }
        }
        $data['results'] = $results;

        $encoded = json_encode($data);
        return $encoded === false ? $json : $encoded;
    }

    // ---------------------------------------------------------------------------------------
    // Enregistrement
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « pre_item_add », tous types : jamais récursif, et dans l'entité du compte si le
     * formulaire n'en a pas envoyé (sinon GLPI prendrait l'entité racine). Les objets enfants
     * reprennent l'entité et la récursivité de leur parent : GLPI s'en charge.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function preAdd($item): void
    {
        if (!$item instanceof CommonDBTM || !is_array($item->input) || !self::isActive()) {
            return;
        }
        if ($item instanceof User) {
            $item->input['_is_recursive'] = 0;
        }
        if (!$item instanceof CommonDBConnexity) {
            if (isset($item->input['is_recursive'])) {
                $item->input['is_recursive'] = 0;
            }
            if (!isset($item->input['entities_id']) && $item->isEntityAssign()) {
                $item->input['entities_id'] = (int) $_SESSION['glpiactive_entity'];
            }
        }
        if ($item instanceof Profile_User) {
            $item->input['is_recursive'] = 0;
        }
    }

    /**
     * Hook « pre_item_update », tous types : valeur existante gardée.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function preUpdate($item): void
    {
        if (!$item instanceof CommonDBTM || !is_array($item->input) || !self::isActive()) {
            return;
        }
        if (!$item instanceof CommonDBConnexity || $item instanceof Profile_User) {
            unset($item->input['is_recursive']);
        }
        if ($item instanceof User) {
            unset($item->input['entities_id']); // « Entité par défaut »
        }
    }

    // ---------------------------------------------------------------------------------------
    // Onglets
    // ---------------------------------------------------------------------------------------

    /**
     * Hooks « pre_show_item » (onglet principal) et « pre_show_tab » (autres onglets) :
     * contenu mis de côté le temps de le nettoyer.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::isActive()) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hooks « post_show_item » et « post_show_tab » : champs d'entité vidés (cachés par la
     * feuille de style, leur valeur est toujours envoyée), chemin de l'entité retiré, onglet
     * Habilitations sans colonne d'entité.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …]]
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        if (self::$capturing === 0) {
            return;
        }
        self::$capturing--;
        $html = (string) ob_get_clean();

        if (
            is_array($params)
            && ($params['item'] ?? null) instanceof User
            && ($params['options']['itemtype'] ?? null) === 'Profile_User'
        ) {
            $html = self::cleanAuthorizations($html);
        }
        echo self::removeEntityPaths(self::emptyEntityFields($html));
    }

    /**
     * Champs « Entité », « Entité par défaut » et « Récursif » : sans libellé, sans nom dans la
     * liste, sans infobulle. La liste garde ses valeurs : l'enregistrement en a besoin.
     *
     * @param string $html
     *
     * @return string
     */
    private static function emptyEntityFields(string $html): string
    {
        $html = preg_replace(
            '#<label\b[^>]*\bfor="dropdown_(?:_?entities_id|_?is_recursive)\d*"[^>]*>.*?</label>#s',
            '',
            $html
        ) ?? $html;

        // Nouveau ticket : bandeau « … sera ajouté dans l'entité … ». Ailleurs : étiquette d'entité.
        $badge = '<span class="glpi-badge" title="[^"]*">(?:<span class="text-nowrap">[^<]*</span>|<i\b[^>]*></i>)+</span>';
        $html  = preg_replace(
            [
                '#<div class="alert alert-info" role="alert">[^<]*<span class="ms-1">\s*' . $badge . '\s*</span>[^<]*</div>#s',
                '#' . $badge . '#s',
            ],
            '',
            $html
        ) ?? $html;
        $html = str_replace(
            htmlescape(__('Notifications are disabled in this entity.')),
            htmlescape(__('Notifications are disabled.')),
            $html
        );

        // Infobulle de l'entité choisie : lien, puis texte (« Nom complet : … »).
        $html = preg_replace(
            [
                '#<a id=\'comment_link__?entities_id\d+\'.*?</a>#s',
                '#(<div id=\'comment__?entities_id\d+\'[^>]*>).*?</div>#s',
            ],
            ['', '$1</div>'],
            $html
        ) ?? $html;

        // Noms dans la liste des entités.
        return preg_replace_callback(
            '#(<select\b[^>]*\bname=[\'"]_?entities_id[\'"][^>]*>)(.*?)</select>#s',
            static function (array $match): string {
                $options = preg_replace('#(<option\b[^>]*?)(?:\s+title="[^"]*")?>[^<]*</option>#', '$1></option>', $match[2]);
                return $match[1] . $options . '</select>';
            },
            $html
        ) ?? $html;
    }

    /**
     * @param string $html
     *
     * @return string
     */
    private static function removeEntityPaths(string $html): string
    {
        foreach (PluginCustombrandingClientaccount::activeEntities() as $entities_id) {
            $path = (string) Dropdown::getDropdownName('glpi_entities', $entities_id);
            // Chemin complet seulement : le nom seul de l'entité peut aussi être celui d'un
            // matériel, d'un lieu ou d'un utilisateur.
            if (strpos($path, ' > ') !== false) {
                $html = str_replace([htmlescape($path), $path], '', $html);
            }
        }
        return $html;
    }

    /**
     * Ligne d'historique qui cite une entité (élément déplacé d'une entité à une autre,
     * habilitation…) : elle peut nommer un autre client.
     *
     * @param string $field  champ modifié
     * @param string $change texte de la modification, sans balises HTML
     *
     * @return bool
     */
    public static function isEntityHistory(string $field, string $change): bool
    {
        $root = (string) Dropdown::getDropdownName('glpi_entities', 0);
        return trim($field) === Entity::getTypeName(1)
            || strpos($change, $root . ' > ') !== false
            || strpos($change, $root . ' (0)') !== false;
    }

    /**
     * Tableau des habilitations sans colonne « Entités » ni mention de la récursivité.
     *
     * @param string $html
     *
     * @return string
     */
    public static function cleanAuthorizations(string $html): string
    {
        $steps = [
            // Titre de la colonne (lien de tri « sort=entity »).
            '#<th scope="col">\s*<a href="[^"]*sort=entity&[^"]*">.*?</th>#s' => '',
            // Première cellule de données de chaque ligne.
            '#(<tr[^>]*data-itemtype="Profile_User"[^>]*>(?:\s*<td style="width: 10px">.*?</td>)?)\s*<td colspan="1"[^>]*>.*?</td>#s' => '$1',
        ];
        foreach ($steps as $pattern => $replacement) {
            $html = preg_replace($pattern, $replacement, $html) ?? $html;
        }

        return str_replace(' (' . htmlescape(__('D=Dynamic, R=Recursive')) . ')', '', $html);
    }

    // ---------------------------------------------------------------------------------------
    // Courriels
    // ---------------------------------------------------------------------------------------

    /**
     * @return array<string, callable> hook « item_get_datas » de chaque type de notification
     */
    public static function notificationHooks(): array
    {
        global $CFG_GLPI;

        $hooks = [];
        foreach ($CFG_GLPI['notificationtemplates_types'] ?? [] as $itemtype) {
            $hooks['NotificationTarget' . $itemtype] = 'plugin_custombranding_item_get_datas';
        }
        return $hooks;
    }

    /**
     * Hook « item_get_datas » : balises d'entité (« ##ticket.entity## », « ##lang.….entity## »…)
     * vides quand le destinataire est un client.
     *
     * @param mixed $target
     *
     * @return void
     */
    public static function cleanNotification($target): void
    {
        if ($target instanceof NotificationTarget && PluginCustombrandingClientaccount::isClientRecipient($target)) {
            self::blankEntityTags($target->data);
        }
    }

    private static function blankEntityTags(array &$data): void
    {
        foreach ($data as $tag => &$value) {
            if (is_array($value)) {
                self::blankEntityTags($value);
            } elseif (preg_match('/^##(lang\.)?[a-z_]+\.(short)?entity(\.[a-z_.]+)?##$/i', (string) $tag) === 1) {
                $value = '';
            }
        }
    }
}
