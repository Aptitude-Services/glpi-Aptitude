<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\Asset\Capacity;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Types de matériel ajoutés par notre équipe (GLPI 12) : bas de l'onglet « Types » d'une entité.
 *
 * Un type ajouté est une « définition d'actif » de GLPI : il a son entrée dans le menu « Parc », sa
 * liste et ses fiches. L'onglet demande un nom et une icône, le reste suit le matériel réseau
 * (BASE_TYPE) : droits de chaque profil, tickets, statuts proposés. Champs et capacités se règlent
 * ensuite sur la page de GLPI (crayon).
 *
 * Une définition est commune à toutes les entités. Ajoutée depuis la fiche d'un client, elle n'est
 * visible que de lui (PluginCustombrandingClienttypes::showOnlyFor()) ; depuis l'entité racine, de
 * tous.
 *
 * GLPI supprime les matériels avec leur type : ici, un type qui en a encore n'est pas supprimé. Les
 * types d'origine de GLPI ne se suppriment pas, ils se masquent.
 *
 * Il faut le droit « Configuration » de GLPI, comme sur sa page native.
 */
class PluginCustombrandingAssettypes
{
    /** Type de GLPI dont un type ajouté reprend les droits, les tickets et les statuts. */
    private const BASE_TYPE = 'NetworkEquipment';

    /** Ce qu'une fiche d'un type ajouté propose : « Global », contrats, documents, garantie, réseau. */
    private const CAPACITIES = [
        Capacity\AllowedInGlobalSearchCapacity::class,
        Capacity\HasContractsCapacity::class,
        Capacity\HasDocumentsCapacity::class,
        Capacity\HasHistoryCapacity::class,
        Capacity\HasInfocomCapacity::class,
        Capacity\HasNetworkPortCapacity::class,
    ];

    private const DEFAULT_ICON = 'ti-box';

    private const NAME_LENGTH = 100;

    /**
     * @return bool notre équipe, avec le droit de configurer GLPI
     */
    public static function canManage(): bool
    {
        return PluginCustombrandingToolbox::isGlpi12OrLater()
            && !PluginCustombrandingClientaccount::isClient()
            && AssetDefinition::canCreate();
    }

    // ---------------------------------------------------------------------------------------
    // Création
    // ---------------------------------------------------------------------------------------

    /**
     * @param array $post        « name », « plural » et « icon »
     * @param int   $entities_id entité depuis laquelle le type est ajouté
     *
     * @return bool
     */
    public static function create(array $post, int $entities_id): bool
    {
        $name   = self::cleanName($post['name'] ?? '');
        $plural = self::cleanName($post['plural'] ?? '');
        $icon   = is_string($post['icon'] ?? null) ? $post['icon'] : '';
        if ($name === '') {
            return self::refuse(__('Enter the name of the type.', 'custombranding'));
        }
        foreach (array_filter([$name, $plural]) as $value) {
            if (self::nameExists($value)) {
                return self::refuse(sprintf(__('There is already a type named "%s".', 'custombranding'), $value));
            }
        }

        $definition = new AssetDefinition();
        $input      = [
            'system_name'     => self::getSystemName($name),
            'label'           => $name,
            'icon'            => preg_match('/^ti-[a-z0-9-]+$/', $icon) === 1 ? $icon : self::DEFAULT_ICON,
            'is_active'       => 1,
            'capacities'      => array_map(static function (string $capacity): array {
                return ['name' => $capacity];
            }, self::CAPACITIES),
            'profiles'        => self::getProfilesRights(),
            'translations'    => $plural === '' ? [] : self::getTranslations($name, $plural),
            '_profiles_extra' => ['helpdesk_item_type' => self::getTicketProfiles()],
        ];
        $definition->check(-1, CREATE, $input);
        $id = $definition->add($input);
        if (!$id) {
            return false; // GLPI a déjà dit pourquoi
        }

        $type = $definition->getAssetClassName();
        self::copyStates($type);
        PluginCustombrandingClienttypes::showOnlyFor($type, $entities_id);
        unset($_SESSION['glpimenu']);

        self::log((int) $id, sprintf(__('%1$s adds the item %2$s'), $_SESSION['glpiname'] ?? '', $name));
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e(sprintf(__('Type "%s" added.', 'custombranding'), $name)),
            false,
            INFO
        );
        return true;
    }

    /**
     * @param mixed $name
     *
     * @return string
     */
    private static function cleanName($name): string
    {
        $name = is_string($name) ? (string) preg_replace('/[\s\p{C}]+/u', ' ', $name) : '';
        return trim(mb_substr(trim($name), 0, self::NAME_LENGTH));
    }

    /**
     * @param string $name
     *
     * @return bool un type du menu « Parc » ou une définition désactivée porte déjà ce nom
     */
    private static function nameExists(string $name): bool
    {
        $types = array_filter(Html::getMenuInfos()['assets']['types'] ?? [], static function ($type): bool {
            return is_string($type) && is_subclass_of($type, CommonDBTM::class);
        });
        foreach (AssetDefinitionManager::getInstance()->getDefinitions() as $definition) {
            $types[] = $definition->getAssetClassName();
        }

        $name = mb_strtolower($name);
        foreach (array_unique($types) as $type) {
            foreach ([1, Session::getPluralNumber()] as $nb) {
                if (mb_strtolower((string) $type::getTypeName($nb)) === $name) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Nom technique, unique et accepté par GLPI : « Borne Wi-Fi » donne « BorneWiFi ».
     *
     * @param string $name
     *
     * @return string
     */
    private static function getSystemName(string $name): string
    {
        $ascii = (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $name);
        $words = ucwords(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $ascii)));
        $base  = substr(str_replace(' ', '', $words), 0, 40);
        if (preg_match('/^[A-Za-z][A-Za-z0-9]+$/', $base) !== 1) {
            $base = 'Type' . $base;
        }

        $manager = AssetDefinitionManager::getInstance();
        $taken   = array_map(static function (AssetDefinition $definition): string {
            return strtolower((string) $definition->fields['system_name']);
        }, $manager->getDefinitions());

        $system_name = $base;
        for ($i = 2; in_array(strtolower($system_name), $taken, true) || preg_match($manager->getReservedSystemNamesPattern(), $system_name) === 1; $i++) {
            $system_name = $base . $i;
        }
        return $system_name;
    }

    /**
     * Sans traduction, GLPI affiche le même nom au singulier (fiche) et au pluriel (menu).
     *
     * @param string $name
     * @param string $plural
     *
     * @return array<string, array<string, string>> langue => [forme => nom]
     */
    private static function getTranslations(string $name, string $plural): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $translations = [];
        foreach (array_unique(['fr_FR', (string) ($CFG_GLPI['language'] ?? ''), (string) Session::getLanguage()]) as $language) {
            foreach (AssetDefinition::getPluralFormsForLanguage($language) as $form) {
                $translations[$language][$form->id] = $form->id === 'one' ? $name : $plural;
            }
        }
        return $translations;
    }

    /**
     * @return array<int, int> profil => droits, ceux qu'il a sur BASE_TYPE
     */
    private static function getProfilesRights(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Ni les notes ni le déverrouillage : un type ajouté ne les propose pas d'origine.
        $mask   = READ | UPDATE | CREATE | DELETE | PURGE | READ_ASSIGNED | UPDATE_ASSIGNED | READ_OWNED | UPDATE_OWNED;
        $rights = [];
        foreach ($DB->request([
            'SELECT' => ['profiles_id', 'rights'],
            'FROM'   => ProfileRight::getTable(),
            'WHERE'  => ['name' => (self::BASE_TYPE)::$rightname],
        ]) as $row) {
            $rights[(int) $row['profiles_id']] = (int) $row['rights'] & $mask;
        }
        return $rights;
    }

    /**
     * @return int[] profils qui peuvent lier du matériel de BASE_TYPE à un ticket
     */
    private static function getTicketProfiles(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $profiles = [];
        foreach ($DB->request(['SELECT' => ['id', 'helpdesk_item_type'], 'FROM' => Profile::getTable()]) as $row) {
            $types = importArrayFromDB($row['helpdesk_item_type']);
            if (is_array($types) && in_array(self::BASE_TYPE, $types, true)) {
                $profiles[] = (int) $row['id'];
            }
        }
        return $profiles;
    }

    /**
     * GLPI ne propose d'origine aucun statut à un type ajouté : ceux de BASE_TYPE le sont.
     *
     * @param string $type
     *
     * @return void
     */
    private static function copyStates(string $type): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $states = array_column(iterator_to_array($DB->request([
            'SELECT' => 'items_id',
            'FROM'   => DropdownVisibility::getTable(),
            'WHERE'  => ['itemtype' => State::class, 'visible_itemtype' => self::BASE_TYPE, 'is_visible' => 1],
        ]), false), 'items_id');
        if ($states !== []) {
            $DB->update(DropdownVisibility::getTable(), ['is_visible' => 1], [
                'itemtype'         => State::class,
                'visible_itemtype' => $type,
                'items_id'         => $states,
            ]);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Suppression
    // ---------------------------------------------------------------------------------------

    /**
     * @param int $id définition d'actif
     *
     * @return bool
     */
    public static function delete(int $id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $definition = new AssetDefinition();
        $definition->check($id, PURGE);

        $name  = $definition->getTranslatedName();
        $count = self::countItems($id);
        if ($count > 0) {
            return self::refuse(sprintf(
                _n(
                    'The type "%1$s" still has %2$d item (trash bin and templates included): delete it permanently first.',
                    'The type "%1$s" still has %2$d items (trash bin and templates included): delete them permanently first.',
                    $count,
                    'custombranding'
                ),
                $name,
                $count
            ));
        }

        $type  = $definition->getAssetClassName();
        $right = $definition->getCustomObjectRightname();

        // GLPI laisserait le type dans les profils (tickets, droits) et dans les statuts.
        $definition->update(['id' => $id, '_profiles_extra' => ['helpdesk_item_type' => []]]);
        if (!$definition->delete(['id' => $id], true)) {
            return self::refuse(sprintf(__('The type "%s" could not be deleted.', 'custombranding'), $name));
        }
        ProfileRight::deleteProfileRights([$right]);
        $DB->delete(DropdownVisibility::getTable(), ['visible_itemtype' => $type]);
        PluginCustombrandingClienttypes::forgetType($type);
        unset($_SESSION['glpimenu']);

        self::log($id, sprintf(__('%s purges an item'), $_SESSION['glpiname'] ?? ''));
        Session::addMessageAfterRedirect(
            PluginCustombrandingToolbox::e(sprintf(__('Type "%s" deleted.', 'custombranding'), $name)),
            false,
            INFO
        );
        return true;
    }

    /**
     * @param int $id définition d'actif
     *
     * @return int matériels de ce type, toutes entités, corbeille et gabarits compris
     */
    private static function countItems(int $id): int
    {
        return countElementsInTable('glpi_assets_assets', [AssetDefinition::getForeignKeyField() => $id]);
    }

    /**
     * @param string $message
     *
     * @return false
     */
    private static function refuse(string $message): bool
    {
        Session::addMessageAfterRedirect(PluginCustombrandingToolbox::e($message), false, ERROR);
        return false;
    }

    /**
     * @param int    $id
     * @param string $message
     *
     * @return void
     */
    private static function log(int $id, string $message): void
    {
        \Glpi\Event::log($id, AssetDefinition::class, 4, 'setup', $message);
    }

    // ---------------------------------------------------------------------------------------
    // Bas de l'onglet « Types »
    // ---------------------------------------------------------------------------------------

    /**
     * Types ajoutés, puis formulaire d'ajout. Deux formulaires : la touche Entrée dans le nom ne
     * doit pas activer un bouton « Supprimer ».
     *
     * @param int $entities_id
     *
     * @return void
     */
    public static function showSection(int $entities_id): void
    {
        $e = static function ($value): string {
            return PluginCustombrandingToolbox::e($value);
        };
        $form = '<form method="post" action="' . $e(PluginCustombrandingToolbox::getFrontUrl('clienttypes.form.php')) . '">'
            . '<input type="hidden" name="entities_id" value="' . $entities_id . '">';

        $definitions = AssetDefinitionManager::getInstance()->getDefinitions();
        if ($definitions !== []) {
            echo $form;
            echo '<div class="row g-3 py-3 mt-3 border-top">';
            echo '<div class="col-12 col-lg-3">';
            echo '<div class="form-label fw-bold mb-1">' . $e(__('Added types', 'custombranding')) . '</div>';
            echo '<div class="small text-muted">' . $e(__('Shared by all the clients. The types provided by GLPI cannot be deleted: uncheck them to hide them.', 'custombranding')) . '</div>';
            echo '</div>';
            echo '<div class="col-12 col-lg-9"><ul class="list-unstyled mb-0">';
            foreach ($definitions as $definition) {
                $id    = (int) $definition->getID();
                $name  = $definition->getTranslatedName(Session::getPluralNumber());
                $count = self::countItems($id);
                echo '<li class="d-flex flex-wrap align-items-center gap-2 py-1">';
                echo '<span class="me-2"><i class="' . $e($definition->getCustomObjectIcon()) . ' me-1" aria-hidden="true"></i>' . $e($name)
                    . ($definition->isActive() ? '' : ' <span class="text-muted">(' . $e(__('Inactive')) . ')</span>') . '</span>';
                echo '<a class="btn btn-sm btn-ghost-secondary" href="' . $e(AssetDefinition::getFormURLWithID($id)) . '">'
                    . '<i class="ti ti-pencil me-1" aria-hidden="true"></i>' . $e(__('Edit')) . '</a>';
                if ($count > 0) {
                    echo '<span class="small text-muted">' . $e(sprintf(
                        _n('%d item: cannot be deleted', '%d items: cannot be deleted', $count, 'custombranding'),
                        $count
                    )) . '</span>';
                } else {
                    echo '<button type="submit" name="delete_type" value="' . $id . '" class="btn btn-sm btn-ghost-danger custombranding-type-delete"'
                        . ' data-confirm="' . $e(sprintf(__('Delete the type "%s"?', 'custombranding'), $name)) . '">'
                        . '<i class="ti ti-trash me-1" aria-hidden="true"></i>' . $e(__('Delete')) . '</button>';
                }
                echo '</li>';
            }
            echo '</ul></div>';
            echo '</div>';
            Html::closeForm();
            echo Html::scriptBlock(<<<'JS'
                document.querySelectorAll('.custombranding-type-delete').forEach(function (button) {
                    button.addEventListener('click', function (event) {
                        if (!window.confirm(button.dataset.confirm)) {
                            event.preventDefault();
                        }
                    });
                });
                JS);
        }

        $rand = mt_rand();
        echo $form;
        echo '<div class="row g-3 py-3 border-top' . ($definitions === [] ? ' mt-3' : '') . '">';
        echo '<div class="col-12 col-lg-3">';
        echo '<div class="form-label fw-bold mb-1">' . $e(__('New type', 'custombranding')) . '</div>';
        echo '<div class="small text-muted">' . $e(
            $entities_id === 0
                ? __('For equipment that fits no type of the list. Visible to all the clients.', 'custombranding')
                : __('For equipment that fits no type of the list. Visible to this client only: check it on the form of another client to show it there too.', 'custombranding')
        ) . '</div>';
        echo '</div>';
        echo '<div class="col-12 col-lg-9"><div class="row g-2 align-items-end">';
        foreach (['name' => [__('Name'), true], 'plural' => [__('Plural name (menu)', 'custombranding'), false]] as $field => [$label, $required]) {
            echo '<div class="col-12 col-sm-6 col-xl-3"><label class="form-label" for="custombranding_type_' . $field . $rand . '">' . $e($label)
                . ($required ? ' <span class="required">*</span>' : '') . '</label>'
                . '<input type="text" class="form-control" id="custombranding_type_' . $field . $rand . '" name="' . $field . '"'
                . ' maxlength="' . self::NAME_LENGTH . '" autocomplete="off"' . ($required ? ' required' : '') . '></div>';
        }
        echo '<div class="col-12 col-sm-6 col-xl-3"><label class="form-label" for="dropdown_icon' . $rand . '">' . $e(__('Icon')) . '</label>'
            . \Glpi\Application\View\TemplateRenderer::getInstance()->renderFromStringTemplate(
                "{% import 'components/form/fields_macros.html.twig' as fields %}"
                . "{{ fields.dropdownWebIcons('icon', icon, '', {include_field: false, rand: rand}) }}",
                ['icon' => self::DEFAULT_ICON, 'rand' => $rand]
            ) . '</div>';
        echo '<div class="col-12 col-sm-6 col-xl-3"><button type="submit" name="add_type" value="1" class="btn btn-primary">'
            . '<i class="ti ti-plus me-1" aria-hidden="true"></i>' . $e(_x('button', 'Add')) . '</button></div>';
        echo '</div></div>';
        echo '</div>';
        Html::closeForm();
    }
}
