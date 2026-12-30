<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

use Appliance;
use Computer;
use ComputerType;
use Config;
use Dropdown;
use Glpi\Asset\AssetDefinitionManager;
use NetworkEquipment;
use NetworkEquipmentType;
use Phone;
use Printer;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * Familles d'équipements proposées dans le formulaire de ticket.
 *
 * Une famille = un type GLPI, sauf :
 *  - les ordinateurs, coupés en deux selon leur type d'ordinateur : serveurs (physiques et
 *    virtuels) et postes de travail. Sans ce découpage, retirer les postes d'un client
 *    retirerait aussi ses serveurs ;
 *  - le matériel réseau, une famille par type (« Configuration > Intitulés > Types de matériel
 *    réseau » : Switch, Routeur…), puis une dernière pour les fiches sans type.
 *
 * « Software » : les applicatifs de GLPI, c'est-à-dire les applications du client à protéger.
 *
 * Les types ajoutés à GLPI (« Actifs personnalisés », ou onglet « Types » d'une entité avec le
 * plugin custombranding) sont chacun une famille de plus.
 */
final class Family
{
    public const WORKSTATION = 'workstation';
    public const SERVER      = 'server';
    public const NETWORK     = 'network';
    public const PRINTER     = 'printer';
    public const PHONE       = 'phone';
    public const SOFTWARE    = 'software';

    /** Clé d'un type de matériel réseau : ce préfixe et son numéro (le nom peut changer). */
    private const NETWORK_PREFIX = 'network_';

    /** Clé d'un type ajouté : ce préfixe et le numéro de sa définition, jamais réutilisé par GLPI. */
    private const ADDED_PREFIX = 'asset_';

    private const CONFIG_CONTEXT      = 'plugin:perimetre';
    private const CONFIG_SERVER_TYPES = 'server_computertypes';

    /** Noms de types d'ordinateur reconnus comme serveurs tant que la liste n'a pas été réglée. */
    private const SERVER_TYPE_PATTERN = '/serveur|server|virtu/i';

    /** Icône d'un type de matériel réseau d'après son nom ; les autres gardent celle du réseau. */
    private const NETWORK_ICONS = [
        '/switch|commutateur/iu'                                   => 'ti ti-switch-horizontal',
        '/rout(eu|e)r/iu'                                          => 'ti ti-router',
        '/point d.acc[èe]s|access point|wi-?fi|borne|\bAP\b/iu'    => 'ti ti-wifi',
        '/pare-?feu|firewall/iu'                                   => 'ti ti-shield',
    ];

    /** @var list<int>|null */
    private static ?array $server_type_ids = null;

    /** @var array<string, array<string, array{itemtype: class-string, label: string, one: string, icon: string}>> langue => les familles d'origine */
    private static array $fixed = [];

    /**
     * @return array<string, array{itemtype: class-string, label: string, one: string, icon: string}>
     */
    public static function all(): array
    {
        // Gardées pour la requête : sans fichier de traduction, GLPI le recherche à chaque texte.
        self::$fixed[(string) Session::getLanguage()] ??= [
            self::WORKSTATION => [
                'itemtype' => Computer::class,
                'label'    => __('Postes de travail', 'perimetre'),
                'one'      => __('Poste de travail', 'perimetre'),
                'icon'     => 'ti ti-device-desktop',
            ],
            self::SERVER => [
                'itemtype' => Computer::class,
                'label'    => __('Serveurs', 'perimetre'),
                'one'      => __('Serveur', 'perimetre'),
                'icon'     => 'ti ti-server',
            ],
        ] + self::network() + [
            self::PRINTER => [
                'itemtype' => Printer::class,
                'label'    => __('Imprimantes', 'perimetre'),
                'one'      => __('Imprimante', 'perimetre'),
                'icon'     => 'ti ti-printer',
            ],
            self::PHONE => [
                'itemtype' => Phone::class,
                'label'    => __('Téléphones', 'perimetre'),
                'one'      => __('Téléphone', 'perimetre'),
                'icon'     => 'ti ti-phone',
            ],
        ];

        return self::$fixed[(string) Session::getLanguage()] + self::added() + [
            self::SOFTWARE => [
                'itemtype' => Appliance::class,
                'label'    => __('Software', 'perimetre'),
                'one'      => __('Software', 'perimetre'),
                'icon'     => 'ti ti-apps',
            ],
        ];
    }

    /**
     * Matériel réseau : une famille par type, dans l'ordre alphabétique, puis les fiches sans type.
     * Une seule famille tant qu'aucun type n'existe.
     *
     * Un type est là dès sa création, donc réglable avant d'être utilisé ; le client n'a le bouton
     * qu'avec un équipement de ce type (getChoicesForSession()).
     *
     * @return array<string, array{itemtype: class-string, label: string, one: string, icon: string}>
     */
    private static function network(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => NetworkEquipmentType::getTable(),
        ]) as $row) {
            $id   = (int) $row['id'];
            $name = trim((string) Dropdown::getDropdownName(NetworkEquipmentType::getTable(), $id, false, true, false, ''));
            // Intitulé sans nom : ses fiches restent avec celles sans type.
            if ($name !== '' && $name !== '&nbsp;') {
                $names[$id] = $name;
            }
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        $families = [];
        foreach ($names as $id => $name) {
            $families[self::NETWORK_PREFIX . $id] = [
                'itemtype' => NetworkEquipment::class,
                'label'    => $name,
                'one'      => $name,
                'icon'     => self::getNetworkIcon($name),
            ];
        }
        $label = $names === [] ? __('Matériel réseau', 'perimetre') : __('Autre matériel réseau', 'perimetre');
        $families[self::NETWORK] = [
            'itemtype' => NetworkEquipment::class,
            'label'    => $label,
            'one'      => $label,
            'icon'     => 'ti ti-network',
        ];
        return $families;
    }

    private static function getNetworkIcon(string $name): string
    {
        foreach (self::NETWORK_ICONS as $pattern => $icon) {
            if (preg_match($pattern, $name) === 1) {
                return $icon;
            }
        }
        return 'ti ti-network';
    }

    /**
     * Types ajoutés à GLPI et actifs.
     *
     * @return array<string, array{itemtype: class-string, label: string, one: string, icon: string}>
     */
    private static function added(): array
    {
        $families = [];
        foreach (AssetDefinitionManager::getInstance()->getDefinitions(true) as $definition) {
            $families[self::ADDED_PREFIX . $definition->getID()] = [
                'itemtype' => $definition->getAssetClassName(),
                'label'    => $definition->getTranslatedName(Session::getPluralNumber()),
                'one'      => $definition->getTranslatedName(1),
                'icon'     => $definition->getCustomObjectIcon(),
            ];
        }
        return $families;
    }

    public static function isAdded(string $family): bool
    {
        return str_starts_with($family, self::ADDED_PREFIX);
    }

    public static function isNetworkType(string $family): bool
    {
        return str_starts_with($family, self::NETWORK_PREFIX);
    }

    /**
     * Types de matériel réseau qui ont leur propre famille.
     *
     * @return list<int>
     */
    private static function getNetworkTypeIds(): array
    {
        return array_map(
            static fn(string $key) => (int) substr($key, strlen(self::NETWORK_PREFIX)),
            array_values(array_filter(self::keys(), self::isNetworkType(...)))
        );
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * Familles proposées tant que rien n'est réglé : toutes, sauf les postes de travail.
     *
     * @return list<string>
     */
    public static function defaults(): array
    {
        return array_values(array_diff(self::keys(), [self::WORKSTATION]));
    }

    // ---------------------------------------------------------------------
    // Serveurs : types d'ordinateur
    // ---------------------------------------------------------------------

    /**
     * Types d'ordinateur classés en « Serveurs ».
     *
     * Tant que la liste n'a pas été enregistrée (Configuration > Plugins >
     * Périmètre client), elle est déduite des noms : Serveur, Server, Machine virtuelle…
     * Les types créés plus tard par l'inventaire sont ainsi reconnus.
     *
     * @return list<int>
     */
    public static function getServerTypeIds(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$server_type_ids !== null) {
            return self::$server_type_ids;
        }

        $stored = Config::getConfigurationValue(self::CONFIG_CONTEXT, self::CONFIG_SERVER_TYPES);
        if (is_string($stored) && $stored !== '') {
            $ids = json_decode($stored, true);
            if (is_array($ids)) {
                return self::$server_type_ids = array_values(array_unique(array_map('intval', $ids)));
            }
        }

        $ids = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => ComputerType::getTable()]) as $row) {
            if (preg_match(self::SERVER_TYPE_PATTERN, (string) $row['name']) === 1) {
                $ids[] = (int) $row['id'];
            }
        }
        return self::$server_type_ids = $ids;
    }

    public static function isServerTypeListSaved(): bool
    {
        $stored = Config::getConfigurationValue(self::CONFIG_CONTEXT, self::CONFIG_SERVER_TYPES);
        return is_string($stored) && $stored !== '';
    }

    /**
     * @param array<mixed> $ids
     */
    public static function saveServerTypeIds(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        Config::setConfigurationValues(self::CONFIG_CONTEXT, [self::CONFIG_SERVER_TYPES => json_encode($ids)]);
        self::$server_type_ids = null;
    }

    public static function deleteConfig(): void
    {
        Config::deleteConfigurationValues(self::CONFIG_CONTEXT, [self::CONFIG_SERVER_TYPES]);
    }

    // ---------------------------------------------------------------------
    // Équipements d'une famille
    // ---------------------------------------------------------------------

    /**
     * Critères SQL propres à la famille (en plus de l'entité).
     *
     * @return array<mixed>
     */
    private static function familyCriteria(string $family): array
    {
        $itemtype = self::all()[$family]['itemtype'];
        $table    = $itemtype::getTable();
        // Les types ajoutés partagent une même table : critère propre à chacun.
        $where = $itemtype::getSystemSQLCriteria($table) + ["$table.is_deleted" => 0];
        if ($family === self::SOFTWARE) {
            // Pas de gabarit d'applicatif ; « Associable à un ticket » se règle sur sa fiche.
            $where["$table.is_helpdesk_visible"] = 1;
            return $where;
        }
        $where["$table.is_template"] = 0;

        if (self::isNetworkType($family)) {
            $where["$table.networkequipmenttypes_id"] = (int) substr($family, strlen(self::NETWORK_PREFIX));
            return $where;
        }
        if ($family === self::NETWORK) {
            $types = self::getNetworkTypeIds();
            if ($types !== []) {
                $where[] = ['NOT' => ["$table.networkequipmenttypes_id" => $types]];
            }
            return $where;
        }

        $server_types = self::getServerTypeIds();
        if ($family === self::SERVER) {
            // Aucun type serveur connu : aucun serveur.
            $where["$table.computertypes_id"] = $server_types === [] ? [-1] : $server_types;
        } elseif ($family === self::WORKSTATION && $server_types !== []) {
            $where[] = ['NOT' => ["$table.computertypes_id" => $server_types]];
        }

        return $where;
    }

    /**
     * Nombre d'équipements de la famille dans les entités données.
     *
     * @param list<int> $entities
     */
    public static function countItems(string $family, array $entities): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities === []) {
            return 0;
        }
        $table = self::all()[$family]['itemtype']::getTable();
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => $table,
            'WHERE' => self::familyCriteria($family) + ["$table.entities_id" => $entities],
        ])->current();

        return (int) ($row['cpt'] ?? 0);
    }

    /**
     * Équipements de la famille dans les entités données, pour une liste déroulante.
     *
     * Libellé : le nom seul ; avec le nom de l'entité quand plusieurs entités sont visibles
     * (technicien sur l'entité racine, client avec des sites). Le lieu n'est ajouté qu'aux
     * équipements de même nom, sinon impossibles à distinguer.
     *
     * @param list<int> $entities
     * @return array<string, string> "Itemtype_id" => libellé, trié par nom
     */
    public static function getItems(string $family, array $entities, bool $with_entity = false): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities === []) {
            return [];
        }
        $itemtype = self::all()[$family]['itemtype'];
        $table    = $itemtype::getTable();

        $iterator = $DB->request([
            'SELECT'    => [
                "$table.id",
                "$table.name",
                "$table.serial",
                'glpi_locations.completename AS location',
                'glpi_entities.completename AS entity',
            ],
            'FROM'      => $table,
            'LEFT JOIN' => [
                'glpi_locations' => ['ON' => ['glpi_locations' => 'id', $table => 'locations_id']],
                'glpi_entities'  => ['ON' => ['glpi_entities' => 'id', $table => 'entities_id']],
            ],
            'WHERE'     => self::familyCriteria($family) + ["$table.entities_id" => $entities],
            'ORDER'     => ["$table.name"],
        ]);

        $items     = [];
        $locations = [];
        foreach ($iterator as $row) {
            $label = trim((string) $row['name']);
            if ($label === '') {
                $label = trim((string) $row['serial']) !== ''
                    ? sprintf(__('N° de série %s', 'perimetre'), $row['serial'])
                    : sprintf(__('%1$s n° %2$d', 'perimetre'), self::all()[$family]['one'], $row['id']);
            }
            if ($with_entity && !empty($row['entity'])) {
                $label .= ' — ' . $row['entity'];
            }
            $key             = $itemtype . '_' . $row['id'];
            $items[$key]     = $label;
            $locations[$key] = trim((string) $row['location']);
        }

        $uses = array_count_values($items);
        foreach ($items as $key => $label) {
            if ($uses[$label] > 1 && $locations[$key] !== '') {
                $items[$key] = $label . ' — ' . $locations[$key];
            }
        }

        return $items;
    }

    // ---------------------------------------------------------------------
    // Ce que voit la personne connectée
    // ---------------------------------------------------------------------

    /**
     * Familles proposées à la personne connectée, avec leurs équipements.
     *
     * Une famille est proposée si elle est cochée pour l'entité de l'équipement
     * (onglet « Formulaire de ticket » du client), si son type est associable
     * dans le profil (Profils > Assistance) et si le client en a au moins un.
     *
     * @return array<string, array{itemtype: class-string, label: string, one: string, icon: string, items: array<string, string>}>
     */
    public static function getChoicesForSession(): array
    {
        $entities = array_values(array_map('intval', Session::getActiveEntities()));
        if ($entities === []) {
            return [];
        }

        $profile_types = $_SESSION['glpiactiveprofile']['helpdesk_item_type'] ?? [];
        if (!is_array($profile_types)) {
            $profile_types = [];
        }

        $choices = [];
        foreach (self::all() as $family => $definition) {
            if (!in_array($definition['itemtype'], $profile_types, true)) {
                continue;
            }
            $allowed_entities = array_values(array_filter(
                $entities,
                static fn(int $entities_id) => in_array($family, EntityScope::getFamiliesForEntity($entities_id), true)
            ));
            $items = self::getItems($family, $allowed_entities, count($entities) > 1);
            if ($items === []) {
                continue;
            }
            $choices[$family] = $definition + ['items' => $items];
        }

        // « Autre » n'a de sens qu'à côté d'un type.
        if (isset($choices[self::NETWORK]) && array_filter(array_keys($choices), self::isNetworkType(...)) === []) {
            $choices[self::NETWORK]['one'] = __('Matériel réseau', 'perimetre');
        }

        return $choices;
    }
}
