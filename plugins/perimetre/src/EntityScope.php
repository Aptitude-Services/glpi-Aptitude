<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

use CommonDBTM;
use CommonGLPI;
use DbUtils;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Réglage d'un client : familles d'équipements proposées dans son formulaire de ticket.
 *
 * Une ligne par entité qui a son propre réglage ; sans ligne, l'entité suit
 * son entité parente, et l'entité racine sans ligne propose les familles d'origine
 * (Family::defaults()).
 *
 * Une famille décochée est enregistrée précédée de REFUSED (["server","-asset_8"]) : une famille
 * absente du réglage est donc plus récente que lui, voir isChecked().
 */
class EntityScope extends CommonDBTM
{
    // Pas de redéclaration de $rightname (typée en GLPI 12, non typée en 11) :
    // les droits sont ceux de l'entité (Entity::canUpdate()).

    /** Devant la clé d'une famille : décochée. */
    private const REFUSED = '-';

    /** @var array<int, list<string>> */
    private static array $families_cache = [];

    public static function getTypeName($nb = 0)
    {
        return __('Formulaire de ticket', 'perimetre');
    }

    public static function getIcon()
    {
        return 'ti ti-forms';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Entity || $item->isNewItem() || !Entity::canView()) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(1), 0, $item::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Entity) {
            self::showForEntity($item);
        }
        return true;
    }

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * Réglage propre à l'entité, ou null si elle suit son entité parente.
     *
     * @return list<string>|null
     */
    public static function getOwnFamilies(int $entities_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['families'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['entities_id' => $entities_id],
            'LIMIT'  => 1,
        ])->current();
        if ($row === null) {
            return null;
        }

        $families = json_decode((string) $row['families'], true);
        if (!is_array($families)) {
            return [];
        }
        return array_values(array_filter(
            Family::keys(),
            static fn(string $key) => self::isChecked($key, $families)
        ));
    }

    /**
     * Famille cochée dans un réglage enregistré.
     *
     * Absente du réglage, elle est plus récente que lui : elle est proposée. Seule exception, un
     * type de matériel réseau quand le réglage n'en propose aucun.
     *
     * @param array<mixed> $stored
     */
    private static function isChecked(string $key, array $stored): bool
    {
        if (in_array($key, $stored, true)) {
            return true;
        }
        if (in_array(self::REFUSED . $key, $stored, true)) {
            return false;
        }
        if (Family::isNetworkType($key)) {
            return array_filter(
                $stored,
                static fn(mixed $family) => $family === Family::NETWORK || Family::isNetworkType((string) $family)
            ) !== [];
        }
        return Family::isAdded($key) || $key === Family::SOFTWARE;
    }

    /**
     * Familles proposées pour une entité : son réglage, sinon celui du plus proche
     * parent réglé, sinon celles d'origine.
     *
     * @return list<string>
     */
    public static function getFamiliesForEntity(int $entities_id): array
    {
        if (isset(self::$families_cache[$entities_id])) {
            return self::$families_cache[$entities_id];
        }

        $families = null;
        foreach (array_merge([$entities_id], self::getAncestors($entities_id)) as $id) {
            $families = self::getOwnFamilies($id);
            if ($families !== null) {
                break;
            }
        }

        return self::$families_cache[$entities_id] = $families ?? Family::defaults();
    }

    /**
     * Entité dont le réglage s'applique (elle-même, ou le plus proche parent réglé),
     * null si aucune n'est réglée.
     */
    private static function getSettingSource(int $entities_id): ?int
    {
        foreach (array_merge([$entities_id], self::getAncestors($entities_id)) as $id) {
            if (self::getOwnFamilies($id) !== null) {
                return $id;
            }
        }
        return null;
    }

    /**
     * Ancêtres d'une entité, du plus proche à la racine.
     *
     * @return list<int>
     */
    private static function getAncestors(int $entities_id): array
    {
        $ancestors = array_map('intval', array_values((new DbUtils())->getAncestorsOf('glpi_entities', $entities_id)));
        // getAncestorsOf() les rend de la racine vers l'entité.
        return array_reverse($ancestors);
    }

    // ---------------------------------------------------------------------
    // Onglet « Formulaire de ticket » de l'entité
    // ---------------------------------------------------------------------

    public static function showForEntity(Entity $entity): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $entities_id = $entity->getID();
        $is_root     = $entities_id === 0;
        $own         = self::getOwnFamilies($entities_id);
        $inherits    = $own === null && !$is_root;
        $effective   = self::getFamiliesForEntity($entities_id);
        $source      = self::getSettingSource($entities_id);
        $canedit     = Entity::canUpdate() && $entity->canUpdateItem();

        // L'équipement d'un sous-site compte pour le client.
        $scope = array_merge(
            [$entities_id],
            array_map('intval', array_values((new DbUtils())->getSonsOf('glpi_entities', $entities_id)))
        );
        $scope = array_values(array_unique($scope));

        $families  = [];
        $has_types = array_filter(Family::keys(), Family::isNetworkType(...)) !== [];
        foreach (Family::all() as $key => $definition) {
            $families[] = [
                'key'     => $key,
                'label'   => $definition['label'],
                'icon'    => $definition['icon'],
                'count'   => Family::countItems($key, $scope),
                'checked' => in_array($key, $effective, true),
                'hint'    => $key === Family::NETWORK && $has_types
                    ? __('Sans type sur la fiche', 'perimetre')
                    : '',
            ];
        }

        $parent_name = '';
        if (!$is_root) {
            $parent = new Entity();
            if ($parent->getFromDB((int) $entity->fields['entities_id'])) {
                $parent_name = $parent->fields['completename'];
            }
        }
        $source_name = '';
        if ($inherits && $source !== null) {
            $source_entity = new Entity();
            if ($source_entity->getFromDB($source)) {
                $source_name = $source_entity->fields['completename'];
            }
        }

        $template = <<<'TWIG'
<form method="post" action="{{ action }}" data-perimetre-scope>
    <input type="hidden" name="entities_id" value="{{ entities_id }}">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">
                <i class="ti ti-forms me-2" aria-hidden="true"></i>{{ title }}{{ call('GlpiPlugin\\Perimetre\\Hint::icon', [help])|raw }}
            </h3>
        </div>
        <div class="card-body">
            {% if not is_root %}
                <label class="form-check form-switch mb-3">
                    <input type="hidden" name="inherit" value="0">
                    <input class="form-check-input" type="checkbox" name="inherit" value="1"
                        {{ inherits ? 'checked' : '' }} {{ canedit ? '' : 'disabled' }} data-perimetre-inherit>
                    <span class="form-check-label">{{ inherit_label }}</span>
                    {% if source_name is not empty %}
                        <span class="form-hint">{{ source_label }}</span>
                    {% endif %}
                </label>
            {% endif %}

            <div class="list-group list-group-flush border rounded">
                {% for family in families %}
                    <label class="list-group-item d-flex align-items-center gap-3">
                        <i class="{{ family.icon }} fs-2 text-secondary" aria-hidden="true"></i>
                        <span class="flex-fill">
                            {{ family.label }}
                            <span class="badge bg-secondary-lt ms-2" title="{{ count_title }}">{{ family.count }}</span>
                            {% if family.hint is not empty %}
                                {{ call('GlpiPlugin\\Perimetre\\Hint::icon', [family.hint])|raw }}
                            {% endif %}
                        </span>
                        <span class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" name="families[]" value="{{ family.key }}"
                                aria-label="{{ family.label }}"
                                {{ family.checked ? 'checked' : '' }}
                                {{ (not canedit or inherits) ? 'disabled' : '' }} data-perimetre-family>
                        </span>
                    </label>
                {% endfor %}
            </div>
        </div>
        {% if canedit %}
            <div class="card-footer text-end">
                <button type="submit" name="save" value="1" class="btn btn-primary">
                    <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>{{ save_label }}
                </button>
            </div>
        {% endif %}
    </div>
</form>
<script>
    (() => {
        const form = document.querySelector('[data-perimetre-scope]');
        const inherit = form?.querySelector('[data-perimetre-inherit]');
        if (!inherit) {
            return;
        }
        inherit.addEventListener('change', () => {
            form.querySelectorAll('[data-perimetre-family]').forEach((box) => {
                box.disabled = inherit.checked;
            });
        });
    })();
</script>
TWIG;

        echo TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'action'        => $CFG_GLPI['root_doc'] . '/plugins/perimetre/front/entityscope.form.php',
            'entities_id'   => $entities_id,
            'title'         => __('Équipements proposés dans le formulaire de ticket', 'perimetre'),
            'is_root'       => $is_root,
            'inherits'      => $inherits,
            'canedit'       => $canedit,
            'inherit_label' => sprintf(__('Même réglage que l\'entité parente (%s)', 'perimetre'), $parent_name),
            'source_name'   => $source_name,
            'source_label'  => sprintf(__('Réglage repris de : %s', 'perimetre'), $source_name),
            'families'      => $families,
            'count_title'   => __('Équipements de cette entité et de ses sous-entités', 'perimetre'),
            'help'          => __('Seules les familles cochées, et dont le client a au moins un équipement, apparaissent dans la question « Équipement du client ». Leur type doit aussi être associable à un ticket dans le profil (« Applicatif » pour Software). Un ticket concerne toujours un équipement : un client sans équipement proposé ne peut pas envoyer ce formulaire.', 'perimetre'),
            'save_label'    => _x('button', 'Save'),
        ]);
    }

    /**
     * Enregistrement de l'onglet.
     *
     * @param array<mixed> $post
     */
    public static function handlePost(array $post): bool
    {
        $entities_id = (int) ($post['entities_id'] ?? -1);
        $entity      = new Entity();
        if (!$entity->getFromDB($entities_id) || !Entity::canUpdate() || !$entity->canUpdateItem()) {
            Session::addMessageAfterRedirect(__('Entité introuvable ou non modifiable.', 'perimetre'), false, ERROR);
            return false;
        }

        $scope    = new self();
        $existing = $scope->getFromDBByCrit(['entities_id' => $entities_id]);

        if ($entities_id !== 0 && !empty($post['inherit'])) {
            if ($existing) {
                $scope->delete(['id' => $scope->getID()], true);
            }
            self::$families_cache = [];
            Session::addMessageAfterRedirect(__('Le client suit maintenant le réglage de son entité parente.', 'perimetre'));
            return true;
        }

        $checked  = array_map('strval', (array) ($post['families'] ?? []));
        $families = array_map(
            static fn(string $key) => in_array($key, $checked, true) ? $key : self::REFUSED . $key,
            Family::keys()
        );
        $input = ['families' => json_encode($families)];

        if ($existing) {
            $ok = $scope->update(['id' => $scope->getID()] + $input);
        } else {
            $ok = (bool) $scope->add(['entities_id' => $entities_id] + $input);
        }
        self::$families_cache = [];

        if ($ok) {
            Session::addMessageAfterRedirect(__('Équipements du formulaire de ticket enregistrés.', 'perimetre'));
        }
        return (bool) $ok;
    }
}
