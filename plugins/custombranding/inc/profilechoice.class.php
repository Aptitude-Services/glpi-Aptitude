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
 * Un admin client n'attribue que les profils User et Admin, et ceux qu'il a créés pour son
 * entité (GLPI 12, PluginCustombrandingEntityprofiles).
 *
 * GLPI lui propose tous les profils qui n'ont pas plus de droits que le sien (avec le
 * profil Admin : Observer, Read-Only, Self-Service…). Pour les comptes clients :
 *  - refus à l'enregistrement, quel que soit le chemin (habilitation ajoutée ou
 *    modifiée, création d'un utilisateur, action de masse, API) :
 *    PluginCustombrandingUserscope ;
 *  - listes de profils réduites aux profils autorisés : création d'un
 *    utilisateur, ajout d'une habilitation (fiche utilisateur ou entité).
 *
 * User et Admin se reconnaissent à leur nom, sans tenir compte des majuscules ; un profil
 * d'entité ne peut pas prendre ces noms, et n'est jamais reconnu comme l'un d'eux.
 */
class PluginCustombrandingProfilechoice
{
    /** Profils attribuables, dans l'ordre de préférence (le premier est préréglé à la création). */
    public const ALLOWED_NAMES = ['User', 'Admin'];

    /** @var array<int, string>|null User et Admin */
    private static $allowed = null;

    /**
     * @return array<int, string> profils autorisés : identifiant => nom ; ceux des entités
     *                            actives du compte viennent après User et Admin
     */
    public static function allowed(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$allowed === null) {
            self::$allowed = [];
            $wanted = array_map('mb_strtolower', self::ALLOWED_NAMES);
            $found  = [];
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Profile::getTable(), 'ORDER' => 'id']) as $row) {
                $rank = array_search(mb_strtolower(trim((string) $row['name'])), $wanted, true);
                if ($rank !== false && !PluginCustombrandingEntityprofiles::isEntityProfile((int) $row['id'])) {
                    $found[] = [$rank, (int) $row['id'], (string) $row['name']];
                }
            }
            // Ordre de ALLOWED_NAMES : User d'abord, c'est le profil préréglé à la création.
            usort($found, static function (array $a, array $b): int {
                return $a[0] <=> $b[0];
            });
            foreach ($found as [, $id, $name]) {
                self::$allowed[$id] = $name;
            }
        }

        return self::$allowed + PluginCustombrandingEntityprofiles::own();
    }

    /**
     * @param int      $profiles_id
     * @param int|null $entities_id entité de l'habilitation : un profil d'entité ne s'attribue que
     *                              dans la sienne et ses sous-entités (null : pas de contrôle)
     *
     * @return bool
     */
    public static function isAllowed(int $profiles_id, ?int $entities_id = null): bool
    {
        return isset(self::allowed()[$profiles_id])
            && (
                $entities_id === null
                || !PluginCustombrandingEntityprofiles::isEntityProfile($profiles_id)
                || PluginCustombrandingEntityprofiles::isUsableIn($profiles_id, $entities_id)
            );
    }

    /**
     * Profil d'un utilisateur client : « User », sinon le profil par défaut de GLPI.
     *
     * @return int
     */
    public static function getUserProfileId(): int
    {
        foreach (self::allowed() as $id => $name) {
            if (mb_strtolower(trim($name)) === mb_strtolower(self::ALLOWED_NAMES[0])) {
                return $id;
            }
        }
        return (int) Profile::getDefault();
    }

    /**
     * Profil que recevra un utilisateur créé : celui choisi dans le formulaire, sinon le
     * profil par défaut (même règle que GLPI dans User::post_addItem).
     *
     * @param array $input
     *
     * @return int
     */
    public static function profileForNewUser(array $input): int
    {
        $chosen = (int) ($input['_profiles_id'] ?? 0);

        return $chosen > 0 && Profile::currentUserHaveMoreRightThan([$chosen])
            ? $chosen
            : (int) Profile::getDefault();
    }

    /**
     * Hook « pre_item_form » : formulaire de création d'un utilisateur, contrat d'un ticket.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => options du formulaire]
     *
     * @return void
     */
    public static function preItemForm($params): void
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        if ($item instanceof User && $item->isNewItem() && PluginCustombrandingClientaccount::isClient()) {
            echo self::getScript('_profiles_id', true);
        }
        // Un seul hook par plugin.
        PluginCustombrandingClientspace::preItemForm($params);
    }

    /**
     * Hook « pre_show_tab » : onglet Habilitations d'un utilisateur ou Utilisateurs d'une entité.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …]]
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        if (
            ($params['options']['itemtype'] ?? null) === 'Profile_User'
            && ($item instanceof User || $item instanceof Entity)
            && PluginCustombrandingClientaccount::isClient()
        ) {
            echo self::getScript('profiles_id', false);
        }
    }

    /**
     * Script qui réduit les listes de profils :
     *  - les réponses de la recherche de profils (ajax/getDropdownValue.php) ne gardent que
     *    les profils autorisés ;
     *  - avec $replace (création d'un utilisateur), un profil interdit déjà choisi (le
     *    profil par défaut de GLPI) est remplacé par le premier profil autorisé. Jamais dans
     *    l'onglet Habilitations : la liste « Profil par défaut » de la fiche porte le même
     *    nom et ne doit pas changer.
     *
     * @param string $field
     * @param bool   $replace
     *
     * @return string
     */
    public static function getScript(string $field, bool $replace): string
    {
        $allowed = [];
        foreach (self::allowed() as $id => $name) {
            $allowed[] = ['id' => $id, 'text' => $name];
        }
        $data = json_encode(['allowed' => $allowed, 'field' => $field, 'replace' => $replace], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return <<<HTML
            <script>
            (function () {
                const conf = {$data};
                const ids = conf.allowed.map((p) => String(p.id));
                if (!window.customBrandingProfileFilter) {
                    window.customBrandingProfileFilter = true;
                    $.ajaxPrefilter(function (options) {
                        if (!String(options.url || '').includes('/ajax/getDropdownValue.php')) {
                            return;
                        }
                        const params = new URLSearchParams(typeof options.data === 'string' ? options.data : $.param(options.data || {}));
                        if (params.get('itemtype') !== 'Profile') {
                            return;
                        }
                        const parse = options.converters && options.converters['text json'];
                        options.converters = Object.assign({}, options.converters, {
                            'text json': function (text) {
                                const json = parse ? parse(text) : JSON.parse(text);
                                if (json && Array.isArray(json.results)) {
                                    json.results = json.results.filter((r) => !r.id || ids.includes(String(r.id)));
                                    json.count = json.results.filter((r) => r.id).length;
                                }
                                return json;
                            },
                        });
                    });
                }
                setTimeout(function () {
                    if (!conf.replace) {
                        return;
                    }
                    document.querySelectorAll('select[name="' + conf.field + '"]').forEach(function (select) {
                        if (select.value === '' || select.value === '0' || ids.includes(select.value) || conf.allowed.length === 0) {
                            return;
                        }
                        const first = conf.allowed[0];
                        $(select).empty().append(new Option(first.text, first.id, true, true)).trigger('change');
                    });
                }, 0);
            })();
            </script>
            HTML;
    }
}
