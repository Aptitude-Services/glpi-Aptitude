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
 * Import d'un parc (GLPI 12) : contrôle des lignes du fichier, puis création des équipements dans
 * une entité.
 *
 *  - check() ne modifie rien : il dit ce que deviendra chaque ligne ;
 *  - create() crée les lignes retenues par check(), avec les droits du profil : GLPI refuse ce que
 *    l'utilisateur ne pourrait pas créer à la main.
 *
 * Une ligne est ignorée si l'équipement est déjà là : même numéro de série, ou même nom quand elle
 * n'a pas de numéro de série. Le même fichier peut donc être corrigé et importé de nouveau.
 *
 * Fabricants, types, modèles et lieux absents sont créés si le profil en a le droit, après les
 * dictionnaires de GLPI. Un statut inconnu n'est jamais créé.
 */
class PluginCustombrandingAssetloader
{
    public const NEW_ROW = 'new';
    public const KNOWN   = 'known';
    public const ERROR   = 'error';

    /** Textes saisis à la place d'un numéro de série absent (forme de PluginCustombrandingAssetsheet::normalize()). */
    private const NO_SERIAL = ['', 'na', 'n a', 'nc', 'n c', 'neant', 'aucun', 'inconnu', 'sans', 'none', 'unknown', 'to be filled by o e m', 'default string', 'system serial number'];

    private const MAX_LENGTH  = 255;
    private const MAX_COMMENT = 10000;

    /** @var int */
    private $entities_id;

    /** @var array<string, array{itemtype: string, label: string}> */
    private $families;

    /** @var array<string, int> valeurs déjà cherchées */
    private $found = [];

    /** @var array<string, array<int, true>>|null utilisateurs de l'entité, par identifiant, e-mail et nom */
    private $users;

    public function __construct(int $entities_id)
    {
        $this->entities_id = $entities_id;
        $this->families    = PluginCustombrandingAssetsheet::getFamilies();
    }

    // ---------------------------------------------------------------------------------------
    // Contrôle
    // ---------------------------------------------------------------------------------------

    /**
     * @param array $rows lignes de PluginCustombrandingAssetsheet::read()
     *
     * @return array{rows: array<int, array>, created: array<string, string[]>} lignes complétées de « status » et
     *               « notes » ; valeurs qui seront ajoutées aux listes de GLPI, par titre de colonne
     */
    public function check(array $rows): array
    {
        $serials = $this->loadKnown($rows, 'serial');
        $names   = $this->loadKnown($rows, 'name');
        $labels  = PluginCustombrandingAssetsheet::getColumns();
        $seen    = [];
        $created = [];

        foreach ($rows as $index => $row) {
            $itemtype = $this->families[$row['family']]['itemtype'];
            $values   = $row['values'];
            $notes    = [];
            $status   = self::NEW_ROW;

            if ($values['serial'] !== '' && in_array(PluginCustombrandingAssetsheet::normalize($values['serial']), self::NO_SERIAL, true)) {
                $values['serial'] = '';
            }
            $serial = $itemtype . '|serial|' . mb_strtolower($values['serial']);
            $name   = $itemtype . '|name|' . mb_strtolower($values['name']);

            $too_long = $this->findTooLong($values);
            if (!$itemtype::canCreate()) {
                $status  = self::ERROR;
                $notes[] = __('Your profile cannot create this kind of equipment.', 'custombranding');
            } elseif ($values['name'] === '') {
                $status  = self::ERROR;
                $notes[] = __('The name is missing.', 'custombranding');
            } elseif ($too_long !== null) {
                $status  = self::ERROR;
                $notes[] = sprintf(__('Text too long: %s.', 'custombranding'), $labels[$too_long]);
            } elseif ($values['serial'] !== '' && isset($seen[$serial])) {
                $status  = self::ERROR;
                $notes[] = sprintf(__('Same serial number as: %s.', 'custombranding'), $seen[$serial]);
            } elseif ($values['serial'] !== '' && isset($serials[$serial]['here'])) {
                $status  = self::KNOWN;
                $notes[] = $serials[$serial]['here'] === 'trash'
                    ? __('This serial number is in the trash bin: restore the equipment instead.', 'custombranding')
                    : __('Serial number already in the client\'s equipment.', 'custombranding');
            } elseif ($values['serial'] === '' && isset($names[$name]['here'])) {
                $status  = self::KNOWN;
                $notes[] = $names[$name]['here'] === 'trash'
                    ? __('This name is in the trash bin, and the line has no serial number.', 'custombranding')
                    : __('Name already in the client\'s equipment, and the line has no serial number.', 'custombranding');
            }

            if ($status === self::NEW_ROW) {
                if ($values['serial'] !== '' && isset($serials[$serial])) {
                    $notes[] = __('This serial number also exists in another entity.', 'custombranding');
                }
                if ($values['serial'] === '' && isset($seen[$name])) {
                    $notes[] = sprintf(__('Same name as: %s.', 'custombranding'), $seen[$name]);
                }
                foreach ($this->getLists($itemtype) as $column => $class) {
                    if ($values[$column] === '' || $this->findValue($class, $values[$column], $values['manufacturer']) > 0) {
                        continue;
                    }
                    if ($column !== 'state' && $class::canCreate()) {
                        $created[$labels[$column]] = ($created[$labels[$column]] ?? []) + [mb_strtolower($values[$column]) => $values[$column]];
                    } else {
                        $notes[] = sprintf(__('%1$s "%2$s" unknown: left empty.', 'custombranding'), $labels[$column], $values[$column]);
                    }
                }
                if ($values['user'] !== '' && $this->findUser($values['user']) === 0) {
                    $notes[] = sprintf(__('User "%s" not found: written in "%s".', 'custombranding'), $values['user'], __('Alternate username'));
                }
            }

            // Une ligne refusée ne bloque pas la suivante, qui a peut-être le bon numéro.
            if ($status !== self::ERROR) {
                $place       = $this->families[$row['family']]['label'] . ', ' . $row['line'];
                $seen[$name] = $seen[$name] ?? $place;
                if ($values['serial'] !== '') {
                    $seen[$serial] = $place;
                }
            }
            $rows[$index] = ['values' => $values, 'status' => $status, 'notes' => $notes] + $row;
        }

        foreach ($created as $label => $values) {
            sort($values, SORT_NATURAL | SORT_FLAG_CASE);
            $created[$label] = $values;
        }
        return ['rows' => $rows, 'created' => $created];
    }

    /**
     * Équipements de GLPI qui ont le numéro de série ou le nom d'une ligne.
     *
     * @param array  $rows
     * @param string $field « serial » ou « name »
     *
     * @return array<string, array{here?: string}> « here » : dans l'entité ou une de ses sous-entités
     *                                             (« trash » : à la corbeille) ; sans « here » : ailleurs
     */
    private function loadKnown(array $rows, string $field): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $wanted = [];
        foreach ($rows as $row) {
            if ($row['values'][$field] !== '') {
                $wanted[$this->families[$row['family']]['itemtype']][] = $row['values'][$field];
            }
        }

        $known = [];
        $here  = array_flip(array_map('intval', getSonsOf('glpi_entities', $this->entities_id)));
        foreach ($wanted as $itemtype => $values) {
            $table = getTableForItemType($itemtype);
            // Une application n'a pas de gabarit.
            $where = (new $itemtype())->maybeTemplate() ? ['is_template' => 0] : [];
            foreach (array_chunk(array_values(array_unique($values)), 200) as $chunk) {
                $request = [
                    'SELECT' => [$field, 'entities_id', 'is_deleted'],
                    'FROM'   => $table,
                    'WHERE'  => [$field => $chunk] + $where,
                ];
                foreach ($DB->request($request) as $found) {
                    $key         = $itemtype . '|' . $field . '|' . mb_strtolower(trim((string) $found[$field]));
                    $known[$key] = $known[$key] ?? [];
                    if (isset($here[(int) $found['entities_id']]) && ($known[$key]['here'] ?? '') !== 'active') {
                        $known[$key]['here'] = $found['is_deleted'] ? 'trash' : 'active';
                    }
                }
            }
        }
        return $known;
    }

    /**
     * @param array<string, string> $values
     *
     * @return string|null première colonne trop longue
     */
    private function findTooLong(array $values): ?string
    {
        foreach ($values as $column => $value) {
            if (mb_strlen($value) > ($column === 'comment' ? self::MAX_COMMENT : self::MAX_LENGTH)) {
                return $column;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------------------------------
    // Listes de GLPI et utilisateurs
    // ---------------------------------------------------------------------------------------

    /**
     * @param string $itemtype
     *
     * @return array<string, string> colonne => intitulé de GLPI
     */
    private function getLists(string $itemtype): array
    {
        $lists = [
            'manufacturer' => 'Manufacturer',
            'type'         => $itemtype . 'Type',
            'model'        => $itemtype . 'Model',
            'location'     => 'Location',
            'state'        => 'State',
        ];
        // Une application n'a pas de modèle.
        if ($itemtype === PluginCustombrandingAssetmenu::SOFTWARE) {
            unset($lists['model']);
        }
        return $lists;
    }

    /**
     * @param string $class
     * @param string $value
     * @param string $manufacturer fabricant de la ligne, lu par le dictionnaire des modèles
     *
     * @return int 0 si la valeur n'existe pas
     */
    private function findValue(string $class, string $value, string $manufacturer): int
    {
        $key = $class . '|' . mb_strtolower($value) . '|' . (substr($class, -5) === 'Model' ? mb_strtolower($manufacturer) : '');
        if (!isset($this->found[$key])) {
            $id = is_a($class, CommonTreeDropdown::class, true)
                ? $this->findTreeValue($class, $value)
                : (int) Dropdown::importExternal($class, $value, $this->entities_id, ['manufacturer' => $manufacturer], '', false);
            $this->found[$key] = max(0, $id);
        }
        return $this->found[$key];
    }

    /**
     * Lieu ou statut, visible de l'entité : « Site > Salle » (le chemin complet), ou le seul nom
     * s'il n'y en a qu'un.
     *
     * @param string $class
     * @param string $value
     *
     * @return int
     */
    private function findTreeValue(string $class, string $value): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = getTableForItemType($class);
        $path  = implode(' > ', array_filter(array_map('trim', explode('>', $value)), 'strlen'));
        $scope = getEntitiesRestrictCriteria($table, 'entities_id', $this->entities_id, true);

        foreach (['completename', 'name'] as $field) {
            $ids = [];
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => [$table . '.' . $field => $path] + $scope, 'LIMIT' => 2]) as $row) {
                $ids[] = (int) $row['id'];
            }
            if ($ids !== [] && ($field === 'completename' || count($ids) === 1)) {
                return $ids[0];
            }
        }
        return 0;
    }

    /**
     * Valeur d'une liste de GLPI, créée au besoin.
     *
     * @param string $class
     * @param string $value
     * @param string $manufacturer
     *
     * @return int 0 : laissée vide
     */
    private function getValue(string $class, string $value, string $manufacturer): int
    {
        if ($value === '') {
            return 0;
        }
        $id = $this->findValue($class, $value, $manufacturer);
        if ($id === 0 && $class !== 'State' && $class::canCreate()) {
            $id          = max(0, (int) Dropdown::importExternal($class, $value, $this->entities_id, ['manufacturer' => $manufacturer]));
            $this->found = []; // « Site > Salle » crée aussi « Site »
        }
        return $id;
    }

    /**
     * Utilisateur habilité sur l'entité : identifiant, e-mail, « Prénom Nom » ou « Nom Prénom ».
     *
     * @param string $text
     *
     * @return int 0 s'il n'existe pas, ou s'il y en a plusieurs
     */
    private function findUser(string $text): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($this->users === null) {
            $this->users = [];
            $request     = [
                'SELECT'     => ['glpi_users.id', 'glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname', 'glpi_useremails.email'],
                'DISTINCT'   => true,
                'FROM'       => 'glpi_users',
                'INNER JOIN' => ['glpi_profiles_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']]],
                'LEFT JOIN'  => ['glpi_useremails' => ['ON' => ['glpi_useremails' => 'users_id', 'glpi_users' => 'id']]],
                'WHERE'      => ['glpi_users.is_deleted' => 0] + getEntitiesRestrictCriteria('glpi_profiles_users', 'entities_id', $this->entities_id, true),
            ];
            foreach ($DB->request($request) as $row) {
                $keys = [
                    mb_strtolower((string) $row['name']),
                    mb_strtolower((string) $row['email']),
                    PluginCustombrandingAssetsheet::normalize($row['firstname'] . ' ' . $row['realname']),
                    PluginCustombrandingAssetsheet::normalize($row['realname'] . ' ' . $row['firstname']),
                ];
                foreach (array_filter($keys, 'strlen') as $key) {
                    $this->users[$key][(int) $row['id']] = true;
                }
            }
        }

        $ids = $this->users[mb_strtolower($text)] ?? $this->users[PluginCustombrandingAssetsheet::normalize($text)] ?? [];
        return count($ids) === 1 ? (int) key($ids) : 0;
    }

    // ---------------------------------------------------------------------------------------
    // Création
    // ---------------------------------------------------------------------------------------

    /**
     * Crée les équipements des lignes « new ».
     *
     * @param array $rows         lignes de check()
     * @param int   $contracts_id contrat auquel les rattacher, 0 : aucun
     *
     * @return array{rows: array<int, array>, linked: int} lignes complétées de « id » (créée) ou passées en erreur
     */
    public function create(array $rows, int $contracts_id): array
    {
        // GLPI prépare un message par équipement refusé : ils sont lus ici, puis retirés.
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        $linked   = 0;

        foreach ($rows as $index => $row) {
            if ($row['status'] !== self::NEW_ROW) {
                continue;
            }
            $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

            $itemtype = $this->families[$row['family']]['itemtype'];
            $item     = new $itemtype();
            $input    = $this->buildInput($itemtype, $row);
            $rights   = $input;
            $id       = $item->can(-1, CREATE, $rights) ? (int) $item->add($input) : 0;
            if ($id <= 0) {
                $rows[$index]['status'] = self::ERROR;
                $rows[$index]['notes']  = [$this->readRefusal()];
                continue;
            }

            $rows[$index]['id'] = $id;
            if ($contracts_id > 0) {
                if ($this->link($contracts_id, $itemtype, $id)) {
                    $linked++;
                } else {
                    $rows[$index]['notes'][] = __('Created, but not attached to the contract.', 'custombranding');
                }
            }
        }

        $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
        return ['rows' => $rows, 'linked' => $linked];
    }

    private function buildInput(string $itemtype, array $row): array
    {
        $values = $row['values'];
        $input  = [
            'entities_id' => $this->entities_id,
            'name'        => $values['name'],
            'serial'      => $values['serial'],
            'otherserial' => $values['otherserial'],
            'comment'     => $values['comment'],
            '_no_message' => true,
        ];

        foreach ($this->getLists($itemtype) as $column => $class) {
            $id = $this->getValue($class, $values[$column], $values['manufacturer']);
            if ($id === 0 && $column === 'type' && $row['family'] === 'server') {
                $id = $this->getServerType();
            }
            if ($id > 0) {
                $input[getForeignKeyFieldForItemType($class)] = $id;
            }
        }

        if ($values['user'] !== '') {
            $users_id = $this->findUser($values['user']);
            $input   += $users_id > 0 ? ['users_id' => $users_id] : ['contact' => $values['user']];
        }
        return $input;
    }

    /**
     * Type d'une ligne de l'onglet « Serveurs » qui n'en a pas : sans lui, GLPI et le plugin
     * perimetre verraient un poste de travail.
     *
     * @return int
     */
    private function getServerType(): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_computertypes', 'ORDER' => 'id']) as $row) {
            if (preg_match('/^(serveur|server)s?$/i', trim((string) $row['name'])) === 1) {
                return (int) $row['id'];
            }
        }
        return $this->getValue('ComputerType', __('Server', 'custombranding'), '');
    }

    private function link(int $contracts_id, string $itemtype, int $items_id): bool
    {
        $link   = new Contract_Item();
        $input  = ['contracts_id' => $contracts_id, 'itemtype' => $itemtype, 'items_id' => $items_id];
        $rights = $input;
        return $link->can(-1, CREATE, $rights) && (int) $link->add($input + ['_no_message' => true]) > 0;
    }

    /**
     * @return string raison donnée par GLPI ou par un plugin, en texte simple
     */
    private function readRefusal(): string
    {
        $texts = [];
        foreach ($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [] as $messages) {
            foreach ((array) $messages as $message) {
                $texts[] = trim(html_entity_decode(strip_tags((string) $message), ENT_QUOTES, 'UTF-8'));
            }
        }
        $texts = array_filter($texts, 'strlen');
        return $texts === [] ? __('Refused by the application.', 'custombranding') : implode(' ', $texts);
    }
}
