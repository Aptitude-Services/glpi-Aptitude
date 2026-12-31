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
 * Équipements d'un contrat (GLPI 12) : plusieurs à la fois, sans choisir leur type d'abord.
 *
 *  - onglet « Éléments affectés » : la liste de ce que couvre le contrat, sans case à cocher. Pour
 *    notre équipe, un bouton ouvre la fenêtre d'ajout et chaque ligne peut être retirée ; un compte
 *    client ne voit que la liste. Le contenu de GLPI est jeté (« pre_show_tab », « post_show_tab ») ;
 *  - nouveau contrat : même fenêtre en bas du formulaire, les équipements choisis sont rattachés
 *    juste après la création (« item_add ») ;
 *  - « Nombre max d'éléments » d'un nouveau contrat : illimité. GLPI y propose 1, et le contrat
 *    n'accepterait qu'un seul équipement.
 *
 * La fenêtre propose le matériel et les applications du menu « Parc », dans l'entité du contrat (et
 * ses sous-entités s'il y est visible), parmi les entités actives. Tout le reste (licence,
 * utilisateur…) s'ajoute depuis sa fiche ou par les actions groupées, et apparaît dans la liste.
 *
 * Chaque lien passe par les contrôles de GLPI (Contract_Item::can()) : droits, entités, nombre
 * maximum. Affichage : public/js/contractitems.js ; échanges : front/contractitems.php.
 */
class PluginCustombrandingContractitems
{
    /** Champ du formulaire de création : équipements choisis, « <type>:<identifiant> ». */
    public const INPUT = '_custombranding_items';

    /** Champ du formulaire de création : gabarit utilisé. */
    private const TEMPLATE = '_custombranding_template';

    /** @var int onglets en cours de capture */
    private static $capturing = 0;

    /** @var array<string, string> noms des types précis, déjà lus */
    private static $kinds = [];

    // ---------------------------------------------------------------------------------------
    // Onglet « Éléments affectés »
    // ---------------------------------------------------------------------------------------

    /**
     * Un gabarit garde l'onglet de GLPI.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => classe de l'onglet, …]]
     *
     * @return Contract|null
     */
    private static function getTabContract($params): ?Contract
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        return $item instanceof Contract
            && ($params['options']['itemtype'] ?? null) === Contract_Item::class
            && !$item->isNewItem()
            && empty($item->fields['is_template'])
                ? $item
                : null;
    }

    /**
     * Hook « pre_show_tab » : contenu de GLPI mis de côté.
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::getTabContract($params) !== null) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab ».
     *
     * @param mixed $params
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        $contract = self::getTabContract($params);
        if ($contract === null || self::$capturing === 0) {
            return;
        }
        self::$capturing--;
        $native = (string) ob_get_clean();
        try {
            echo self::renderTab($contract);
        } catch (\Throwable $e) {
            // L'onglet doit toujours s'afficher : à défaut, celui de GLPI.
            trigger_error(sprintf('Custom Branding : équipements du contrat non affichés : %s', $e->getMessage()), E_USER_WARNING);
            echo $native;
        }
    }

    /**
     * @param Contract $contract
     *
     * @return bool l'utilisateur connecté peut rattacher et retirer des équipements
     */
    public static function canEdit(Contract $contract): bool
    {
        return Session::getCurrentInterface() === 'central'
            && !PluginCustombrandingClientaccount::isClient()
            && !$contract->isNewItem()
            && empty($contract->fields['is_template'])
            && $contract->can($contract->getID(), UPDATE);
    }

    /**
     * @param Contract $contract
     *
     * @return string
     */
    public static function renderTab(Contract $contract): string
    {
        if (!$contract->can($contract->getID(), READ)) {
            return '';
        }
        $can_edit = self::canEdit($contract);
        $rows     = self::getRows($contract);
        $max      = (int) $contract->fields['max_links_allowed'];
        $left     = $max > 0 ? max(0, $max - self::countLinks($contract)) : null;

        $attributes = ' data-count="' . count($rows) . '"';
        if ($can_edit) {
            $attributes .= self::getScriptAttributes()
                . ' data-contract="' . $contract->getID() . '"'
                . ($left !== null ? ' data-max="' . $max . '" data-left="' . $left . '"' : '');
        }

        $button = $can_edit ? self::renderButton($left === 0) : '';
        $note   = $can_edit && $left === 0
            ? '<p class="cb-ci-note"><i class="ti ti-alert-triangle" aria-hidden="true"></i> '
                . self::e(sprintf(self::getMaxText(), $max)) . '</p>'
            : '';

        $html = '<div class="cb-ci" data-cb-contractitems="tab"' . $attributes . '>';
        if ($rows === []) {
            return $html . '<div class="cb-ci-empty"><p>' . self::e(__('No equipment in this contract yet.', 'custombranding')) . '</p>'
                . $button . '</div>' . $note . '</div>';
        }

        // Une licence ou un utilisateur rattaché n'est pas un équipement.
        $count = count($rows);
        $title = array_filter($rows, static function (array $row): bool {
            return !$row['equipment'];
        }) === []
            ? _n('%d device in this contract', '%d devices in this contract', $count, 'custombranding')
            : _n('%d item in this contract', '%d items in this contract', $count, 'custombranding');

        return $html . '<div class="cb-ci-head"><span>' . self::e(sprintf($title, $count)) . '</span>' . $button . '</div>'
            . $note . self::renderTable($rows, $can_edit) . '</div>';
    }

    /**
     * @param array<int, array> $rows     voir getRows()
     * @param bool              $can_edit
     *
     * @return string
     */
    private static function renderTable(array $rows, bool $can_edit): string
    {
        $columns = [
            'name'   => __('Name'),
            'kind'   => _n('Type', 'Types', 1),
            'serial' => __('Serial number'),
        ];
        // Colonnes utiles seulement : numéro d'inventaire renseigné, équipements de plusieurs entités.
        if (array_filter(array_column($rows, 'otherserial'), 'strlen') !== []) {
            $columns['otherserial'] = __('Inventory number');
        }
        $columns['state'] = __('Status');
        if (count(array_unique(array_column($rows, 'entity'))) > 1 && !PluginCustombrandingClientaccount::hidesEntities()) {
            $columns['entity'] = Entity::getTypeName(1);
        }

        $html = '<div class="cb-ci-table table-responsive"><table class="table card-table"><thead><tr>';
        foreach ($columns as $title) {
            $html .= '<th>' . self::e($title) . '</th>';
        }
        $html .= ($can_edit ? '<th class="cb-ci-action"><span class="visually-hidden">' . self::e(__('Remove from the contract', 'custombranding')) . '</span></th>' : '')
            . '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr data-key="' . self::e($row['key']) . '" data-link="' . self::e($row['link']) . '"'
                . ($row['deleted'] ? ' class="table-danger" title="' . self::e(__('Item is in the trashbin')) . '"' : '') . '>';
            foreach (array_keys($columns) as $column) {
                // Le nom est un lien de GLPI, déjà échappé.
                $html .= '<td>' . ($column === 'name' ? $row['name'] : self::e($row[$column])) . '</td>';
            }
            $html .= ($can_edit
                ? '<td class="cb-ci-action"><button type="button" class="cb-ci-remove" title="' . self::e(__('Remove from the contract', 'custombranding'))
                    . '" aria-label="' . self::e(__('Remove from the contract', 'custombranding')) . '"><i class="ti ti-x" aria-hidden="true"></i></button></td>'
                : '') . '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    /**
     * Ce que couvre le contrat, dans les entités actives : mêmes lignes que l'onglet de GLPI.
     *
     * @param Contract $contract
     *
     * @return array<int, array{link: string, key: string, name: string, kind: string, serial: string,
     *                          otherserial: string, state: string, entity: string, deleted: bool, equipment: bool}>
     */
    private static function getRows(Contract $contract): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $selectable = self::getTypes();
        $rows       = [];
        foreach (Contract_Item::getDistinctTypes($contract->getID()) as $type_row) {
            $itemtype = (string) $type_row['itemtype'];
            if (!is_a($itemtype, CommonDBTM::class, true) || !$itemtype::canView()) {
                continue;
            }
            foreach (Contract_Item::getTypeItems($contract->getID(), $itemtype) as $data) {
                $rows[] = self::getRow(Contract_Item::class, $itemtype, $data, in_array($itemtype, $selectable, true));
            }
        }

        $users = $DB->request([
            'SELECT'     => ['glpi_users.*', 'glpi_contracts_users.id AS linkid'],
            'FROM'       => 'glpi_contracts_users',
            'INNER JOIN' => ['glpi_users' => ['ON' => ['glpi_contracts_users' => 'users_id', 'glpi_users' => 'id']]],
            'WHERE'      => ['glpi_contracts_users.contracts_id' => $contract->getID()],
        ]);
        foreach ($users as $data) {
            $rows[] = self::getRow(Contract_User::class, User::class, $data, false);
        }

        usort($rows, static function (array $a, array $b): int {
            return strnatcasecmp($a['kind'], $b['kind']) ?: strnatcasecmp(strip_tags($a['name']), strip_tags($b['name']));
        });
        return $rows;
    }

    /**
     * @param string $link_class
     * @param string $itemtype
     * @param array  $data       fiche, avec « linkid »
     * @param bool   $equipment
     *
     * @return array voir getRows()
     */
    private static function getRow(string $link_class, string $itemtype, array $data, bool $equipment): array
    {
        $item = new $itemtype();
        $item->getFromResultSet($data);
        return [
            'link'        => $link_class . ':' . (int) $data['linkid'],
            'key'         => $itemtype . ':' . (int) $data['id'],
            'name'        => $item->getLink(),
            'kind'        => self::getKind($itemtype, $data),
            'serial'      => (string) ($data['serial'] ?? ''),
            'otherserial' => (string) ($data['otherserial'] ?? ''),
            'state'       => self::getDropdownName(State::getTable(), (int) ($data['states_id'] ?? 0)),
            'entity'      => isset($data['entity']) ? self::getDropdownName(Entity::getTable(), (int) $data['entity']) : '',
            'deleted'     => !empty($data['is_deleted']),
            'equipment'   => $equipment,
        ];
    }

    /**
     * @param Contract $contract
     *
     * @return int nombre comparé par GLPI à « Nombre max d'éléments »
     */
    private static function countLinks(Contract $contract): int
    {
        return countElementsInTable(Contract_Item::getTable(), ['contracts_id' => $contract->getID()]);
    }

    // ---------------------------------------------------------------------------------------
    // Nouveau contrat
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « item_empty » sur Contract.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function onEmpty($contract): void
    {
        if (!$contract instanceof Contract) {
            return;
        }
        if (($contract->fields['max_links_allowed'] ?? null) === '') {
            $contract->fields['max_links_allowed'] = 0;
        }
        // Après un refus, GLPI ne remet dans le formulaire que les champs présents dans la fiche vide.
        $contract->fields[self::INPUT] = [];
    }

    /**
     * Hook « post_item_form » : bas du formulaire d'un nouveau contrat, créé ou non d'après un gabarit.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => options de la fiche]
     *
     * @return void
     */
    public static function showInForm($params): void
    {
        $contract = is_array($params) ? ($params['item'] ?? null) : null;
        if (!$contract instanceof Contract || PluginCustombrandingClientaccount::isClient() || !Contract::canCreate()) {
            return;
        }
        $template = (int) ($params['options']['withtemplate'] ?? 0);
        if ($template === 1 || ($template !== 2 && !$contract->isNewItem())) {
            return; // gabarit, ou contrat existant : il a son onglet
        }

        $selected = [];
        // Création refusée (formule manquante…) : le choix est gardé, comme les autres champs.
        foreach (self::parseKeys($contract->fields[self::INPUT] ?? null) as [$itemtype, $id]) {
            $item = new $itemtype();
            if ($item->can($id, READ)) {
                $selected[] = self::describe($itemtype, $item->fields);
            }
        }

        echo '<div class="cb-ci cb-ci-new" data-cb-contractitems="new" data-input="' . self::INPUT . '[]"'
            . self::getScriptAttributes()
            . ' data-selected="' . self::e(self::json($selected)) . '">'
            . '<h3>' . self::e(__('Equipment of the contract', 'custombranding')) . '</h3>'
            . '<div class="cb-ci-body"><div class="cb-ci-empty"><p>' . self::e(__('No equipment in this contract yet.', 'custombranding')) . '</p>'
            . self::renderButton(false) . '</div></div>'
            . ($template === 2 ? '<input type="hidden" name="' . self::TEMPLATE . '" value="' . $contract->getID() . '">' : '')
            . '</div>';
    }

    /**
     * Hook « item_add » sur Contract : équipements choisis dans le formulaire.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function onAddContract($contract): void
    {
        if (!$contract instanceof Contract || !is_array($contract->input)) {
            return;
        }
        $keys = $contract->input[self::INPUT] ?? [];
        if (!is_array($keys) || $keys === [] || !self::canEdit($contract)) {
            return;
        }
        // GLPI recopie ensuite les éléments du gabarit : les rattacher ici aussi ferait échouer la création.
        $keys = array_diff(array_filter($keys, 'is_string'), array_keys(self::getLinked((int) ($contract->input[self::TEMPLATE] ?? 0))));
        foreach (self::getMessages(self::attach($contract, $keys)) as [$type, $message]) {
            Session::addMessageAfterRedirect(self::e($message), false, $type);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Équipements à proposer
    // ---------------------------------------------------------------------------------------

    /**
     * Types proposés : le matériel et les applications du menu « Parc », dans son ordre, sans ceux
     * masqués, que GLPI sait rattacher à un contrat.
     *
     * @return string[]
     */
    private static function getTypes(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $types = [];
        foreach (array_unique(PluginCustombrandingMenu::getAssetTypes()) as $type) {
            if ($type !== Software::class && in_array($type, $CFG_GLPI['contract_types'], true)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Équipements des entités couvertes, hors corbeille et gabarits, que l'utilisateur peut voir.
     *
     * @param int  $entities_id  entité du contrat
     * @param bool $recursive    contrat visible dans les sous-entités
     * @param int  $contracts_id contrat à compléter : les siens sont retirés ; 0 : nouveau contrat
     *
     * @return array{items: array<int, array>, total: int} total : les siens compris
     */
    private static function getAvailable(int $entities_id, bool $recursive, int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entities = array_values(array_intersect(
            array_map('intval', $recursive ? getSonsOf('glpi_entities', $entities_id) : [$entities_id]),
            PluginCustombrandingClientaccount::activeEntities()
        ));
        if ($entities === []) {
            return ['items' => [], 'total' => 0];
        }

        $linked = self::getLinked($contracts_id);
        $items  = [];
        $total  = 0;
        foreach (self::getTypes() as $type) {
            if (!$type::canView()) {
                continue;
            }
            $found = [];
            foreach ($DB->request(['FROM' => $type::getTable(), 'WHERE' => PluginCustombrandingAssetmenu::getVisibleCriteria($type, $entities)]) as $data) {
                $total++;
                if (!isset($linked[$type . ':' . $data['id']])) {
                    $found[(int) $data['id']] = self::describe($type, $data);
                }
            }
            foreach (self::getOtherContracts($type, array_keys($found), $contracts_id) as $id => $note) {
                $found[$id]['note'] = $note;
            }
            array_push($items, ...array_values($found));
        }

        // Entité précisée quand la liste en réunit plusieurs.
        if (count(array_unique(array_column($items, 'entity'))) <= 1) {
            foreach ($items as $index => $item) {
                $items[$index]['entity'] = '';
            }
        }
        usort($items, static function (array $a, array $b): int {
            return strnatcasecmp($a['kind'], $b['kind']) ?: strnatcasecmp($a['name'], $b['name']);
        });
        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param int $contracts_id contrat ou gabarit ; 0 : aucun
     *
     * @return array<string, true> éléments déjà rattachés, « <type>:<identifiant> »
     */
    private static function getLinked(int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $linked = [];
        foreach ($contracts_id > 0 ? $DB->request(['FROM' => 'glpi_contracts_items', 'WHERE' => ['contracts_id' => $contracts_id]]) : [] as $row) {
            $linked[$row['itemtype'] . ':' . $row['items_id']] = true;
        }
        return $linked;
    }

    /**
     * @param string $itemtype
     * @param array  $data fiche
     *
     * @return array{key: string, name: string, kind: string, serial: string, entity: string, note: string}
     */
    private static function describe(string $itemtype, array $data): array
    {
        $name = trim((string) ($data[$itemtype::getNameField()] ?? ''));
        return [
            'key'    => $itemtype . ':' . (int) $data['id'],
            'name'   => $name !== '' ? $name : '(' . (int) $data['id'] . ')',
            'kind'   => self::getKind($itemtype, $data),
            'serial' => (string) ($data['serial'] ?? ''),
            'entity' => self::getDropdownName(Entity::getTable(), (int) ($data['entities_id'] ?? 0)),
            'note'   => '',
        ];
    }

    /**
     * Équipements déjà couverts par un autre contrat en cours.
     *
     * @param string $itemtype
     * @param int[]  $ids
     * @param int    $contracts_id contrat à compléter
     *
     * @return array<int, string> équipement => phrase ; le contrat n'est nommé que si l'utilisateur peut le lire
     */
    private static function getOtherContracts(string $itemtype, array $ids, int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($ids === []) {
            return [];
        }
        $request = [
            'SELECT'     => ['glpi_contracts_items.items_id', 'glpi_contracts.id'],
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => ['glpi_contracts' => ['ON' => ['glpi_contracts_items' => 'contracts_id', 'glpi_contracts' => 'id']]],
            'WHERE'      => array_merge([
                'glpi_contracts_items.itemtype' => $itemtype,
                'glpi_contracts_items.items_id' => $ids,
                ['NOT' => ['glpi_contracts.id' => $contracts_id]],
            ], PluginCustombrandingAssetimport::getRunningCriteria()),
            'ORDER'      => 'glpi_contracts.begin_date',
        ];
        $names = [];
        $notes = [];
        foreach ($DB->request($request) as $row) {
            $id = (int) $row['id'];
            if (!isset($names[$id])) {
                $contract   = new Contract();
                $names[$id] = $contract->can($id, READ)
                    ? sprintf(__('already in “%s”', 'custombranding'), trim((string) $contract->fields['name']) ?: ($contract->fields['num'] ?: $id))
                    : __('already in another contract', 'custombranding');
            }
            $notes[(int) $row['items_id']] = $names[$id];
        }
        return $notes;
    }

    /**
     * Type affiché : celui de la fiche pour le matériel réseau (Switch, Pare-feu…) et les serveurs,
     * comme les filtres de « Hardware » ; sinon celui de GLPI.
     *
     * @param string $itemtype
     * @param array  $data fiche
     *
     * @return string
     */
    private static function getKind(string $itemtype, array $data): string
    {
        $table = '';
        $id    = 0;
        if ($itemtype === NetworkEquipment::class) {
            $table = NetworkEquipmentType::getTable();
            $id    = (int) ($data['networkequipmenttypes_id'] ?? 0);
        } elseif ($itemtype === Computer::class) {
            $table = ComputerType::getTable();
            $id    = (int) ($data['computertypes_id'] ?? 0);
            $id    = in_array($id, PluginCustombrandingAssetmenu::getServerTypes(), true) ? $id : 0;
        } elseif ($itemtype === PluginCustombrandingAssetmenu::SOFTWARE) {
            return PluginCustombrandingAssetmenu::getTypeLabel($itemtype);
        }
        return self::getDropdownName($table, $id) ?: (string) $itemtype::getTypeName(1);
    }

    /**
     * @param string $table
     * @param int    $id
     *
     * @return string nom en texte simple, vide s'il n'y en a pas
     */
    private static function getDropdownName(string $table, int $id): string
    {
        if ($table === '' || ($id <= 0 && $table !== Entity::getTable())) {
            return '';
        }
        $key = $table . ':' . $id;
        if (!isset(self::$kinds[$key])) {
            $name              = trim((string) Dropdown::getDropdownName($table, $id, false, true, false, ''));
            self::$kinds[$key] = $name === '&nbsp;' ? '' : $name;
        }
        return self::$kinds[$key];
    }

    // ---------------------------------------------------------------------------------------
    // Rattacher, retirer
    // ---------------------------------------------------------------------------------------

    /**
     * @param mixed $keys « <type>:<identifiant> »
     *
     * @return array<string, array{0: string, 1: int}> clé => [type, identifiant], types proposés seulement
     */
    private static function parseKeys($keys): array
    {
        $parsed = [];
        $types  = is_array($keys) && $keys !== [] ? self::getTypes() : [];
        foreach ($types === [] ? [] : $keys as $key) {
            if (is_string($key) && preg_match('/^([A-Za-z0-9_\\\\]+):([1-9][0-9]*)$/', $key, $match) === 1 && in_array($match[1], $types, true)) {
                $parsed[$key] = [$match[1], (int) $match[2]];
            }
        }
        return $parsed;
    }

    /**
     * Rattache des équipements. Ne sont acceptés que ceux que la fenêtre propose pour ce contrat.
     *
     * @param Contract $contract
     * @param mixed    $keys
     *
     * @return array{added: string[], refused: int}
     */
    public static function attach(Contract $contract, $keys): array
    {
        $asked     = is_array($keys) ? count(array_unique(array_filter($keys, 'is_string'))) : 0;
        $available = $asked === 0 ? [] : array_column(
            self::getAvailable((int) $contract->fields['entities_id'], (bool) $contract->fields['is_recursive'], $contract->getID())['items'],
            'key',
            'key'
        );

        $added = [];
        foreach (array_intersect_key(self::parseKeys($keys), $available) as $key => [$itemtype, $id]) {
            $link   = new Contract_Item();
            $input  = ['contracts_id' => $contract->getID(), 'itemtype' => $itemtype, 'items_id' => $id];
            $rights = $input;
            if ($link->can(-1, CREATE, $rights) && (int) $link->add($input + ['_no_message' => true]) > 0) {
                $added[] = $key;
            }
        }
        return ['added' => $added, 'refused' => $asked - count($added)];
    }

    /**
     * @param Contract $contract
     * @param mixed    $key      « Contract_Item:<identifiant> » ou « Contract_User:<identifiant> »
     *
     * @return bool
     */
    private static function detach(Contract $contract, $key): bool
    {
        if (!is_string($key) || preg_match('/^(Contract_Item|Contract_User):([1-9][0-9]*)$/', $key, $match) !== 1) {
            return false;
        }
        $link = new $match[1]();
        $id   = (int) $match[2];
        return $link->getFromDB($id)
            && (int) $link->fields['contracts_id'] === $contract->getID()
            && $link->can($id, PURGE)
            && $link->delete(['id' => $id, '_no_message' => true], true);
    }

    /**
     * @param array{added: string[], refused: int} $result
     *
     * @return array<int, array{0: int, 1: string}> [INFO | WARNING, texte simple]
     */
    private static function getMessages(array $result): array
    {
        $messages = [];
        $added    = count($result['added']);
        if ($added > 0) {
            $messages[] = [INFO, sprintf(_n('%d device attached to the contract.', '%d devices attached to the contract.', $added, 'custombranding'), $added)];
        }
        if ($result['refused'] > 0) {
            $messages[] = [WARNING, sprintf(
                _n('%d device could not be attached to the contract.', '%d devices could not be attached to the contract.', $result['refused'], 'custombranding'),
                $result['refused']
            )];
        }
        return $messages;
    }

    // ---------------------------------------------------------------------------------------
    // Échanges avec la page (front/contractitems.php)
    // ---------------------------------------------------------------------------------------

    /**
     * Contrat à compléter, si l'utilisateur en a le droit.
     *
     * @param mixed $id
     *
     * @return Contract|null
     */
    private static function findContract($id): ?Contract
    {
        $contract = new Contract();
        return is_scalar($id) && ctype_digit((string) $id) && $contract->getFromDB((int) $id) && self::canEdit($contract)
            ? $contract
            : null;
    }

    /**
     * Liste de la fenêtre d'ajout.
     *
     * @param array $get contracts_id, ou entities_id et is_recursive pour un nouveau contrat
     *
     * @return array|null null : refusé
     */
    public static function handleList(array $get): ?array
    {
        if (!empty($get['contracts_id'])) {
            $contract = self::findContract($get['contracts_id']);
            if ($contract === null) {
                return null;
            }
            $entities_id = (int) $contract->fields['entities_id'];
            $recursive   = (bool) $contract->fields['is_recursive'];
        } else {
            $contract    = null;
            $entities_id = $get['entities_id'] ?? null;
            $entities_id = is_scalar($entities_id) && ctype_digit((string) $entities_id) ? (int) $entities_id : -1;
            $recursive   = !empty($get['is_recursive']);
            if (
                PluginCustombrandingClientaccount::isClient()
                || !Contract::canCreate()
                || !in_array($entities_id, PluginCustombrandingClientaccount::activeEntities(), true)
            ) {
                return null;
            }
        }

        $list  = self::getAvailable($entities_id, $recursive, $contract !== null ? $contract->getID() : 0);
        $empty = '';
        if ($list['items'] === []) {
            $empty = $list['total'] > 0
                ? __('All the equipment is already in this contract.', 'custombranding')
                : sprintf(
                    __('No equipment registered in “%s”. If it is not the right client, choose the entity at the top of the page first.', 'custombranding'),
                    self::getDropdownName(Entity::getTable(), $entities_id)
                );
        }
        return ['items' => $list['items'], 'empty' => $empty];
    }

    /**
     * Ajout ou retrait depuis l'onglet.
     *
     * @param array $post contracts_id, et add[] ou remove
     *
     * @return array|null onglet à jour et messages ; null : refusé
     */
    public static function handlePost(array $post): ?array
    {
        $contract = self::findContract($post['contracts_id'] ?? null);
        if ($contract === null) {
            return null;
        }

        // La page n'est pas rechargée : les messages de GLPI et des plugins ressortiraient à la suivante.
        $queued = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        $added  = [];
        if (isset($post['remove'])) {
            $messages = self::detach($contract, $post['remove'])
                ? []
                : [[WARNING, __('This item could not be removed from the contract.', 'custombranding')]];
        } else {
            $result   = self::attach($contract, $post['add'] ?? null);
            $added    = $result['added'];
            $messages = self::getMessages($result);
        }

        $_SESSION['MESSAGE_AFTER_REDIRECT'] = $queued;
        return [
            'html'     => self::renderTab($contract),
            'added'    => $added,
            'messages' => array_map(static function (array $message): array {
                return ['warning' => $message[0] !== INFO, 'text' => $message[1]];
            }, $messages),
        ];
    }

    // ---------------------------------------------------------------------------------------
    // Affichage
    // ---------------------------------------------------------------------------------------

    /**
     * @return string
     */
    private static function getMaxText(): string
    {
        return __('This contract accepts at most %d items: change “Max number of items” in the contract to add more.', 'custombranding');
    }

    /**
     * @param bool $disabled
     *
     * @return string
     */
    private static function renderButton(bool $disabled): string
    {
        return '<button type="button" class="btn btn-primary cb-ci-add"' . ($disabled ? ' disabled' : '') . '>'
            . '<i class="ti ti-plus" aria-hidden="true"></i><span>' . self::e(__('Add equipment', 'custombranding')) . '</span></button>';
    }

    /**
     * @return string attributs lus par public/js/contractitems.js : adresse et textes
     */
    private static function getScriptAttributes(): string
    {
        $texts = [
            'title'       => __('Add equipment to the contract', 'custombranding'),
            'add'         => __('Add equipment', 'custombranding'),
            'search'      => __('Search a name, a serial number…', 'custombranding'),
            'all'         => __('All'),
            'select_all'  => __('Select all', 'custombranding'),
            'select_none' => __('Deselect all', 'custombranding'),
            'selected'    => [_n('%d selected', '%d selected', 1, 'custombranding'), _n('%d selected', '%d selected', 2, 'custombranding')],
            'confirm'     => [_n('Add %d device', 'Add %d devices', 1, 'custombranding'), _n('Add %d device', 'Add %d devices', 2, 'custombranding')],
            'count'       => [_n('%d device in this contract', '%d devices in this contract', 1, 'custombranding'), _n('%d device in this contract', '%d devices in this contract', 2, 'custombranding')],
            'more'        => __('%d more: refine the search to see them.', 'custombranding'),
            'no_match'    => __('No equipment matches.', 'custombranding'),
            'none'        => __('No equipment in this contract yet.', 'custombranding'),
            // HTML : icône et texte au survol.
            'later'       => PluginCustombrandingToolbox::hint(__('They will be attached when you save the contract.', 'custombranding')),
            'max'         => self::getMaxText(),
            'error'       => __('The request failed. Reload the page, then try again.', 'custombranding'),
            'remove'      => __('Remove from the contract', 'custombranding'),
            'remove_ask'  => __('Remove from the contract?', 'custombranding'),
            // Règle du plugin formule : un ticket n'est rattaché qu'à un seul contrat.
            'other'       => Plugin::isPluginActive('formule')
                ? __('Equipment already in another contract: its tickets count for a single contract, the most recent one.', 'custombranding')
                : '',
            'yes'         => __('Yes'),
            'no'          => __('No'),
            'cancel'      => _x('button', 'Cancel'),
            'close'       => __('Close'),
            'loading'     => __('Loading...'),
            'name'        => __('Name'),
            'type'        => _n('Type', 'Types', 1),
            'serial'      => __('Serial number'),
        ];
        return ' data-url="' . self::e(PluginCustombrandingToolbox::getFrontUrl('contractitems.php')) . '"'
            . ' data-texts="' . self::e(self::json($texts)) . '"';
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function json($value): string
    {
        return (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function e(string $text): string
    {
        return PluginCustombrandingToolbox::e($text);
    }
}
