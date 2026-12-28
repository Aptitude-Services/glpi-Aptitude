<?php

/**
 * Modèle de configuration GLPI : les réglages d'une installation, sans aucune donnée de client.
 *
 * Lancé par install-glpi.sh, dans le conteneur GLPI, avec l'utilisateur du serveur web :
 *   php modele.php export <dossier vide> <plugin,plugin,…> [--force]   lit la base, n'y écrit rien
 *   php modele.php import <dossier du modèle>                          GLPI neuf seulement
 *
 * Seules les tables de modelTables() entrent dans le modèle, et seulement leurs lignes de
 * l'entité racine. Une table absente de cette liste (tickets, utilisateurs, contrats,
 * matériels, annuaires, mots de passe…) n'est jamais lue pour le modèle.
 *
 * Contenu du dossier : MANIFESTE (versions), donnees.json, fichiers/ (images), plugins/ (code).
 */

use Glpi\DBAL\QueryExpression;
use Glpi\Kernel\Kernel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const MODEL_FORMAT = 1;

/** Réglages généraux propres à une installation : adresse, e-mails, proxy, identifiants, annuaires. */
const CONFIG_EXCLUDED = '/^(
    version|dbversion|url_base|url_base_api|.*_uuid|glpinetwork_.*|registration_.*
    |admin_(email|reply).*|from_email.*|noreply_email.*|replyto_email.*|smtp_.*|mailing_signature
    |use_notifications|notifications_mailing|proxy_.*
    |cas_.*|x509_.*|.*_ssofield|ssologout_url|ssovariables_id|existing_auth_server_field_clean_domain
    |enable_api.*|enable_hlapi|2fa_grace_date_start|system_user|lock_lockprofile_id
    |maintenance_.*|found_new_version|is_demo_dashboards|initialized_rules_collections
    |are_.*_encrypted|support_legacy_data|glpi_.*_migration|must_unsanitize_db_data|utf8_conv
    |root_knowbaseitems_id|softwarecategories_id_ondelete
    |basic_auth_.*|auth_required|entities_id_default|group|location
)$/x';

/** Noms qui ressemblent à un secret, quel que soit le plugin. */
const CONFIG_SECRET = '/passwd|passphrase|secret|credential|_token$|_key$/i';

/** Réglages de comportement de l'entité racine (ni nom, ni adresse, ni e-mail, ni annuaire). */
const ROOT_ENTITY_COLUMNS = '/^(
    autoclose_delay|autopurge_delay|notclosed_delay|calendars_strategy|calendars_id|auto_assign_mode|tickettype
    |inquest_(?!URL).*|use_.*_alert|send_.*_delay|.*_alert_repeat.*|autofill_.*
    |(ticket|change|problem)templates_(strategy|id)|default_.*|delay_send_emails|is_notif_enable_default
    |suppliers_as_private|anonymize_support_agents|display_users_initials|contracts_strategy_default
    |enable_custom_css|custom_css_code|approval_reminder_repeat_interval|2fa_enforcement_strategy
    |is_.*_auto(update|clean)|state_auto.*|show_tickets_properties_on_helpdesk|custom_helpdesk_home_.*
    |enable_helpdesk_.*|expand_service_catalog|service_catalog_default_sort_strategy
)$/x';

const CRONTASK_COLUMNS = ['state', 'mode', 'frequency', 'param', 'logs_lifetime', 'hourmin', 'hourmax'];

/** Champs prédéfinis d'un gabarit qui visent une personne, un groupe, un lieu, une entité ou un document. */
const TEMPLATE_FIELDS_OUTSIDE = [4, 5, 6, 8, 13, 22, 65, 66, 71, 80, 83, 142];

/** Dossiers d'images repris, relatifs à GLPI_VAR_DIR. */
const FILE_DIRS = ['_themes', '_pictures/illustrations'];

/**
 * Tables du modèle, les parents avant les enfants.
 *  - parents : colonnes dont la cible doit être dans le modèle, sinon la ligne est laissée ;
 *  - item    : couples [colonne de type, colonne d'identifiant] vers un objet du modèle ;
 *  - where   : condition supplémentaire ;
 *  - except  : [table, colonne] des lignes réservées à un client ;
 *  - field   : [colonne du champ, colonne de la valeur, table parente] d'une règle ou d'un niveau.
 *
 * @return array<string, array<string, mixed>>
 */
function modelTables(): array
{
    $tables = [
        // Horaires et engagements
        'glpi_calendars'          => [],
        'glpi_calendarsegments'   => ['parents' => ['calendars_id']],
        'glpi_holidays'           => [],
        'glpi_calendars_holidays' => ['parents' => ['calendars_id', 'holidays_id']],
        'glpi_slms'               => [],
        'glpi_slas'               => ['parents' => ['slms_id']],
        'glpi_olas'               => ['parents' => ['slms_id']],
        'glpi_slalevels'          => ['parents' => ['slas_id']],
        'glpi_olalevels'          => ['parents' => ['olas_id']],
        'glpi_slalevelcriterias'  => ['parents' => ['slalevels_id'], 'field' => ['criteria', 'pattern', 'glpi_slalevels']],
        'glpi_slalevelactions'    => ['parents' => ['slalevels_id'], 'field' => ['field', 'value', 'glpi_slalevels']],
        'glpi_olalevelcriterias'  => ['parents' => ['olalevels_id'], 'field' => ['criteria', 'pattern', 'glpi_olalevels']],
        'glpi_olalevelactions'    => ['parents' => ['olalevels_id'], 'field' => ['field', 'value', 'glpi_olalevels']],
    ];

    // Listes de choix
    foreach (
        [
            'requesttypes', 'solutiontypes', 'taskcategories', 'itilcategories', 'pendingreasons', 'validationsteps',
            'solutiontemplates', 'itilfollowuptemplates', 'tasktemplates', 'itilvalidationtemplates',
            'states', 'usercategories', 'documentcategories', 'documenttypes', 'contracttypes', 'computertypes',
            'networkequipmenttypes', 'printertypes', 'phonetypes', 'monitortypes', 'peripheraltypes',
            'softwarelicensetypes', 'certificatetypes', 'appliancetypes', 'domaintypes', 'racktypes', 'pdutypes',
            'suppliertypes', 'contacttypes', 'budgettypes', 'projectstates', 'projecttypes', 'projecttasktypes',
            'planningeventcategories', 'blacklists', 'blacklistedmailcontents', 'fieldunicities',
        ] as $name
    ) {
        $tables['glpi_' . $name] = [];
    }
    $tables['glpi_usertitles'] = ['except' => ['glpi_plugin_custombranding_titleentities', 'usertitles_id']];

    // Gabarits de ticket, de changement et de problème
    foreach (['ticket', 'change', 'problem'] as $type) {
        $tables["glpi_{$type}templates"] = [];
        foreach (['hidden', 'mandatory', 'readonly', 'predefined'] as $kind) {
            $tables["glpi_{$type}template{$kind}fields"] = ['parents' => ["{$type}templates_id"]];
        }
    }

    return $tables + [
        // Profils et droits
        'glpi_profiles'      => ['except' => ['glpi_plugin_custombranding_profileentities', 'profiles_id']],
        'glpi_profilerights' => ['parents' => ['profiles_id']],

        // Types de matériel personnalisés
        'glpi_assets_assetdefinitions'       => [],
        'glpi_assets_customfielddefinitions' => ['parents' => ['assets_assetdefinitions_id']],

        // Formulaires et tuiles du portail
        'glpi_forms_categories'                        => [],
        'glpi_forms_forms'                             => ['where' => ['is_deleted' => 0]],
        'glpi_forms_sections'                          => ['parents' => ['forms_forms_id']],
        'glpi_forms_questions'                         => ['parents' => ['forms_sections_id']],
        'glpi_forms_comments'                          => ['parents' => ['forms_sections_id']],
        'glpi_forms_accesscontrols_formaccesscontrols' => ['parents' => ['forms_forms_id']],
        'glpi_forms_destinations_formdestinations'     => ['parents' => ['forms_forms_id']],
        'glpi_helpdesks_tiles_externalpagetiles'       => [],
        'glpi_helpdesks_tiles_glpipagetiles'           => [],
        'glpi_helpdesks_tiles_formtiles'               => ['parents' => ['forms_forms_id']],
        'glpi_helpdesks_tiles_items_tiles'             => [
            'item' => [['itemtype_item', 'items_id_item'], ['itemtype_tile', 'items_id_tile']],
        ],

        // Tableaux de bord et colonnes des listes
        'glpi_dashboards_dashboards' => ['where' => ['users_id' => 0]],
        'glpi_dashboards_items'      => ['parents' => ['dashboards_dashboards_id']],
        'glpi_dashboards_rights'     => ['parents' => ['dashboards_dashboards_id'], 'item' => [['itemtype', 'items_id']]],
        'glpi_displaypreferences'    => ['where' => ['users_id' => 0]],

        // Notifications
        'glpi_notificationtemplates'               => [],
        'glpi_notificationtemplatetranslations'    => ['parents' => ['notificationtemplates_id']],
        'glpi_notifications'                       => [],
        'glpi_notifications_notificationtemplates' => ['parents' => ['notifications_id', 'notificationtemplates_id']],
        'glpi_notificationtargets'                 => ['parents' => ['notifications_id']],

        // Règles
        'glpi_rules'         => [],
        'glpi_rulecriterias' => ['parents' => ['rules_id'], 'field' => ['criteria', 'pattern', 'glpi_rules']],
        'glpi_ruleactions'   => ['parents' => ['rules_id'], 'field' => ['field', 'value', 'glpi_rules']],

        // Plugins
        'glpi_plugin_formule_criterioncategories'   => [],
        'glpi_plugin_formule_criterions'            => [],
        'glpi_plugin_formule_formulas'              => ['parents' => ['contracttypes_id']],
        'glpi_plugin_formule_formulas_criterions'   => ['parents' => ['plugin_formule_formulas_id', 'plugin_formule_criterions_id']],
        'glpi_plugin_formule_slmcoverages'          => ['parents' => ['slms_id']],
        'glpi_plugin_formule_slatargets'            => ['parents' => ['slms_id']],
        'glpi_plugin_formule_slarules'              => ['parents' => ['contracttypes_id', 'rules_id']],
        'glpi_plugin_formule_contractalertsettings' => [],
        'glpi_plugin_rapport_causecategories'       => [],
        'glpi_plugin_rapport_controltemplates'      => [],
        'glpi_plugin_perimetre_entityscopes'        => [],

        // Traductions des objets ci-dessus
        'glpi_dropdowntranslations'              => ['item' => [['itemtype', 'items_id']]],
        'glpi_itemtranslations_itemtranslations' => ['item' => [['itemtype', 'items_id']]],
    ];
}

/** Ce que le modèle ne reprend jamais et qu'il faut refaire chez le client, si la source s'en sert. */
const REPORTED_TABLES = [
    'glpi_groups'         => 'groupes',
    'glpi_authldaps'      => 'annuaires LDAP',
    'glpi_mailcollectors' => 'collecteurs de courriels',
    'glpi_webhooks'       => 'webhooks',
    'glpi_oauthclients'   => 'clients OAuth',
    'glpi_apiclients'     => 'clients de l\'API',
    'glpi_knowbaseitems'  => 'articles de la base de connaissances',
    'glpi_links'          => 'liens externes',
    'glpi_savedsearches'  => 'recherches enregistrées',
    'glpi_locations'      => 'lieux',
];

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

/** Plugin auquel appartient une classe (« formule »), ou null pour une classe de GLPI. */
function pluginOfClass(string $class): ?string
{
    if (preg_match('/^GlpiPlugin\\\\([A-Za-z0-9]+)\\\\/', $class, $m) || preg_match('/^Plugin([A-Z][a-z0-9]+)/', $class, $m)) {
        return strtolower($m[1]);
    }
    return null;
}

function copyTree(string $from, string $to): int
{
    $count = 0;
    if (!is_dir($to) && !mkdir($to, 0o750, true)) {
        throw new RuntimeException("Impossible de créer $to");
    }
    foreach (scandir($from) ?: [] as $name) {
        $source = "$from/$name";
        if (in_array($name, ['.', '..', '.git', 'node_modules'], true) || is_link($source)) {
            continue;
        }
        if (is_dir($source)) {
            $count += copyTree($source, "$to/$name");
        } elseif (copy($source, "$to/$name")) {
            $count++;
        } else {
            throw new RuntimeException("Copie impossible : $source");
        }
    }
    return $count;
}

final class ModelExporter
{
    /** @var array<string, array<int, array<string, mixed>>> table => id => ligne */
    private array $rows = [];

    /** @var array<string, int> message => nombre */
    private array $notes = [];

    /** @param string[] $plugins */
    public function __construct(private DBmysql $db, private array $plugins) {}

    public function run(string $dir, bool $force): void
    {
        if (!is_dir($dir) || count(scandir($dir) ?: []) > 2) {
            fail("Le dossier $dir doit exister et être vide.");
        }
        $this->plugins = $this->activePlugins();

        foreach (modelTables() as $table => $options) {
            $this->collect($table, $options);
        }
        $this->dropRulesOutsideModel();
        $this->cleanNotificationTargets();
        $this->cleanTemplates();
        $this->cleanForms();
        $this->cleanReferences();
        $this->removeSecretColumns();

        $data = [
            'config'    => $this->configs(),
            'entity'    => $this->rootEntity(),
            'crontasks' => $this->crontasks(),
            'tables'    => array_map('array_values', $this->rows),
        ];

        $leaks = $this->clientNamesIn($data);
        if ($leaks !== [] && !$force) {
            fail(
                "Des noms de clients apparaissent dans les réglages :\n  - " . implode("\n  - ", $leaks)
                . "\nLe modèle n'est pas créé. Corriger ces réglages dans GLPI, ou relancer avec --force si ces noms peuvent partir chez un autre client.",
                3
            );
        }

        $files    = $this->copyFiles($dir);
        $manifest = 'format=' . MODEL_FORMAT . "\nglpi=" . GLPI_VERSION . "\n";
        foreach ($this->plugins as $plugin) {
            copyTree(Plugin::getPhpDir($plugin), "$dir/plugins/$plugin");
            $manifest .= "plugin=$plugin " . Plugin::getPluginFilesVersion($plugin) . "\n";
        }
        file_put_contents(
            "$dir/donnees.json",
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        file_put_contents("$dir/MANIFESTE", $manifest);

        $this->report($data, $files, $leaks);
    }

    /** @return string[] */
    private function activePlugins(): array
    {
        $active = array_values(array_filter($this->plugins, static fn(string $key): bool => Plugin::isPluginActive($key)));
        foreach (array_diff($this->plugins, $active) as $missing) {
            $this->note("plugin « $missing » inactif sur cette installation : absent du modèle");
        }
        foreach ($this->db->request(['SELECT' => 'directory', 'FROM' => 'glpi_plugins', 'WHERE' => ['state' => Plugin::ACTIVATED]]) as $row) {
            if (!in_array($row['directory'], $this->plugins, true)) {
                $this->note("plugin « {$row['directory']} » : à installer à part chez le client");
            }
        }
        return $active;
    }

    private function note(string $message, int $count = 1): void
    {
        $this->notes[$message] = ($this->notes[$message] ?? 0) + $count;
    }

    /** @param array<string, mixed> $options */
    private function collect(string $table, array $options): void
    {
        if (!$this->db->tableExists($table)) {
            return;
        }
        if (preg_match('/^glpi_plugin_([a-z0-9]+)_/', $table, $m) && !in_array($m[1], $this->plugins, true)) {
            return;
        }

        $excluded = [];
        if (isset($options['except']) && $this->db->tableExists($options['except'][0])) {
            foreach ($this->db->request(['SELECT' => $options['except'][1], 'FROM' => $options['except'][0]]) as $row) {
                $excluded[(int) $row[$options['except'][1]]] = true;
            }
        }

        $this->rows[$table] = [];
        $where = $options['where'] ?? [];
        foreach ($this->db->request(['FROM' => $table, 'ORDER' => 'id'] + ($where === [] ? [] : ['WHERE' => $where])) as $row) {
            $id = (int) $row['id'];
            if (isset($excluded[$id])) {
                $this->note("$table : lignes réservées à un client, laissées");
                continue;
            }
            if (array_key_exists('entities_id', $row) && (int) $row['entities_id'] !== 0) {
                $this->note("$table : lignes d'une entité cliente, laissées");
                continue;
            }
            if (!$this->hasParents($row, $options['parents'] ?? []) || !$this->hasItems($row, $options['item'] ?? [])) {
                continue;
            }
            if ($this->isFromOtherPlugin($row)) {
                continue;
            }
            $this->rows[$table][$id] = $row;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $columns
     */
    private function hasParents(array $row, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!isset($this->rows[getTableNameForForeignKeyField($column)][(int) $row[$column]])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{string, string}> $pairs
     */
    private function hasItems(array $row, array $pairs): bool
    {
        foreach ($pairs as [$type_column, $id_column]) {
            $type = (string) $row[$type_column];
            $id   = (int) $row[$id_column];
            if ($type === Entity::class) {
                if ($id !== 0) {
                    return false;
                }
                continue;
            }
            if (!isset($this->rows[getTableForItemType($type)][$id])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Droit, colonne, règle, tableau de bord ou carte d'un plugin que le modèle ne contient pas.
     *
     * @param array<string, mixed> $row
     */
    private function isFromOtherPlugin(array $row): bool
    {
        foreach (['itemtype', 'sub_type', 'type'] as $column) {
            $plugin = is_string($row[$column] ?? null) ? pluginOfClass($row[$column]) : null;
            if ($plugin !== null && !in_array($plugin, $this->plugins, true)) {
                return true;
            }
        }
        $names = [$row['key'] ?? '', $row['card_id'] ?? '', isset($row['profiles_id']) ? ($row['name'] ?? '') : ''];
        foreach ($names as $name) {
            if (preg_match('/^plugin_([a-z0-9]+)/', (string) $name, $m) && !in_array($m[1], $this->plugins, true)) {
                return true;
            }
        }
        return false;
    }

    /** Une valeur de règle ou de niveau d'escalade vise-t-elle un objet absent du modèle ? */
    private function pointsOutside(string $field, mixed $value): bool
    {
        if (!is_numeric($value) || (int) $value <= 0 || !isForeignKeyField($field)) {
            return false;
        }
        $table = getTableNameForForeignKeyField($field);
        return $this->db->tableExists($table) && !isset($this->rows[$table][(int) $value]);
    }

    /** Une règle qui affecte un client, un groupe ou une personne n'a pas de sens ailleurs : elle est laissée. */
    private function dropRulesOutsideModel(): void
    {
        foreach (modelTables() as $table => $options) {
            if (!isset($options['field'], $this->rows[$table])) {
                continue;
            }
            [$field_column, $value_column, $parent_table] = $options['field'];
            $parent_column = getForeignKeyFieldForTable($parent_table);
            foreach ($this->rows[$table] as $row) {
                // Critères : seuls « est », « n'est pas », « sous » et « pas sous » comparent un identifiant.
                if ($field_column === 'criteria' && !in_array((int) $row['condition'], [Rule::PATTERN_IS, Rule::PATTERN_IS_NOT, Rule::PATTERN_UNDER, Rule::PATTERN_NOT_UNDER], true)) {
                    continue;
                }
                // Actions : « assign » et « append » donnent un identifiant ; « fromitem », « regex_result »… non.
                if (isset($row['action_type']) && !in_array($row['action_type'], ['assign', 'append'], true)) {
                    continue;
                }
                $parent_id = (int) $row[$parent_column];
                if (isset($this->rows[$parent_table][$parent_id]) && $this->pointsOutside((string) $row[$field_column], $row[$value_column])) {
                    $name = $this->rows[$parent_table][$parent_id]['name'];
                    $this->note("règle ou niveau « $name » : vise un objet absent du modèle, à refaire chez le client");
                    unset($this->rows[$parent_table][$parent_id]);
                }
            }
        }
        // Enfants des règles et niveaux retirés.
        foreach (modelTables() as $table => $options) {
            if (isset($options['parents'], $this->rows[$table])) {
                $this->rows[$table] = array_filter($this->rows[$table], fn(array $row): bool => $this->hasParents($row, $options['parents']));
            }
        }
    }

    private function cleanNotificationTargets(): void
    {
        foreach ($this->rows['glpi_notificationtargets'] ?? [] as $id => $row) {
            $type = (int) $row['type'];
            if (
                $type === Notification::USER_TYPE
                || ($type === Notification::PROFILE_TYPE && isset($this->rows['glpi_profiles'][(int) $row['items_id']]))
            ) {
                continue;
            }
            $this->note('notifications : destinataires « groupe » laissés, à remettre chez le client');
            unset($this->rows['glpi_notificationtargets'][$id]);
        }
    }

    private function cleanTemplates(): void
    {
        foreach (['ticket', 'change', 'problem'] as $type) {
            $table = "glpi_{$type}templatepredefinedfields";
            foreach ($this->rows[$table] ?? [] as $id => $row) {
                if (in_array((int) $row['num'], TEMPLATE_FIELDS_OUTSIDE, true)) {
                    $this->note('gabarits : valeurs qui visent une personne, un groupe ou un lieu, laissées');
                    unset($this->rows[$table][$id]);
                }
            }
        }
    }

    private function cleanForms(): void
    {
        foreach (array_keys($this->rows['glpi_forms_forms'] ?? []) as $id) {
            $this->rows['glpi_forms_forms'][$id]['usage_count'] = 0;
        }

        foreach ($this->rows['glpi_forms_accesscontrols_formaccesscontrols'] ?? [] as $id => $row) {
            $config = json_decode((string) $row['config'], true);
            if (!is_array($config)) {
                continue;
            }
            $before = $config;
            if (isset($config['user_ids'])) {
                $config['user_ids'] = array_values(array_filter($config['user_ids'], static fn($user): bool => $user === 'all'));
            }
            if (isset($config['group_ids'])) {
                $config['group_ids'] = [];
            }
            if (isset($config['profile_ids'])) {
                $config['profile_ids'] = array_values(array_filter($config['profile_ids'], fn($profile): bool => isset($this->rows['glpi_profiles'][(int) $profile])));
            }
            if ($config !== $before) {
                $this->note($this->formLabel((int) $row['forms_forms_id']) . ' : accès par utilisateur, groupe ou profil client retiré, à revoir');
            }
            if (isset($config['token'])) {
                // Lien public d'un formulaire : une clé neuve par modèle, jamais celle de la source.
                $config['token'] = bin2hex(random_bytes(32));
            }
            $this->rows['glpi_forms_accesscontrols_formaccesscontrols'][$id]['config'] = json_encode($config, JSON_THROW_ON_ERROR);
        }

        foreach ($this->rows['glpi_forms_destinations_formdestinations'] ?? [] as $id => $row) {
            $config = json_decode((string) $row['config'], true);
            if ($this->cleanDestination($config)) {
                $this->note($this->formLabel((int) $row['forms_forms_id']) . ' : personne, groupe, lieu ou entité précis retiré, à revoir');
                $this->rows['glpi_forms_destinations_formdestinations'][$id]['config'] = json_encode($config, JSON_THROW_ON_ERROR);
            }
        }

        foreach ($this->rows['glpi_forms_questions'] ?? [] as $id => $row) {
            $default = json_decode((string) $row['default_value'], true);
            $extra   = json_decode((string) $row['extra_data'], true);
            if (!is_array($default)) {
                continue;
            }
            $itemtype = is_array($extra) ? ($extra['itemtype'] ?? null) : null;
            $actors   = array_filter(array_intersect_key($default, ['users_ids' => 1, 'groups_ids' => 1, 'suppliers_ids' => 1]));
            $outside  = $actors !== [] || (
                is_string($itemtype) && !empty($default['items_ids'])
                && !isset($this->rows[getTableForItemType($itemtype)])
            );
            if ($outside) {
                $section = $this->rows['glpi_forms_sections'][(int) $row['forms_sections_id']];
                $this->note($this->formLabel((int) $section['forms_forms_id']) . " : réponse par défaut de « {$row['name']} » retirée");
                $this->rows['glpi_forms_questions'][$id]['default_value'] = null;
            }
        }
    }

    private function formLabel(int $id): string
    {
        return 'formulaire « ' . ($this->rows['glpi_forms_forms'][$id]['name'] ?? $id) . ' »';
    }

    /** Vide les cibles précises d'une destination de formulaire (GLPI prend alors son choix par défaut). */
    private function cleanDestination(mixed &$value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        $changed = false;
        foreach ($value as $key => &$child) {
            if (in_array($key, ['specific_itilactors_ids', 'specific_associated_items', 'specific_actors', 'specific_itilobject'], true)) {
                if (!empty($child)) {
                    $child   = [];
                    $changed = true;
                }
            } elseif (in_array($key, ['specific_entity_id', 'specific_location_id'], true)) {
                if (!empty($child)) {
                    $child   = null;
                    $changed = true;
                }
            } else {
                $changed = $this->cleanDestination($child) || $changed;
            }
        }
        return $changed;
    }

    /** Remet à zéro les liens vers un objet absent du modèle (utilisateur, groupe, lieu…). */
    private function cleanReferences(): void
    {
        foreach ($this->rows as $table => $rows) {
            $fields = $this->db->listFields($table);
            foreach (array_keys($fields) as $column) {
                if ($column === 'entities_id' || !isForeignKeyField($column)) {
                    continue;
                }
                $target = getTableNameForForeignKeyField($column);
                if (!$this->db->tableExists($target)) {
                    continue;
                }
                $empty = $fields[$column]['Null'] === 'YES' ? null : 0;
                foreach ($rows as $id => $row) {
                    if ((int) $row[$column] > 0 && !isset($this->rows[$target][(int) $row[$column]])) {
                        $this->rows[$table][$id][$column] = $empty;
                    }
                }
            }
        }
    }

    /** Filet de sécurité : aucune colonne chiffrée par GLPI ne sort. */
    private function removeSecretColumns(): void
    {
        foreach ((new GLPIKey())->getFields() as $field) {
            [$table, $column] = explode('.', $field);
            foreach (array_keys($this->rows[$table] ?? []) as $id) {
                unset($this->rows[$table][$id][$column]);
            }
        }
    }

    /** @return array<int, array{context: string, name: string, value: ?string}> */
    private function configs(): array
    {
        $contexts = ['core', 'inventory'];
        foreach ($this->plugins as $plugin) {
            $contexts[] = 'plugin:' . $plugin;
        }
        $key     = new GLPIKey();
        $configs = [];
        foreach ($this->db->request(['SELECT' => ['context', 'name', 'value'], 'FROM' => 'glpi_configs', 'WHERE' => ['context' => $contexts], 'ORDER' => ['context', 'name']]) as $row) {
            $is_plugin = str_starts_with($row['context'], 'plugin:');
            if (
                (!$is_plugin && preg_match(CONFIG_EXCLUDED, $row['name']))
                || preg_match(CONFIG_SECRET, $row['name'])
                || in_array($row['name'], Config::$undisclosedFields, true)
                || $key->isConfigSecured($row['context'], $row['name'])
            ) {
                continue;
            }
            $configs[] = $row;
        }
        return $configs;
    }

    /** @return array<string, mixed> */
    private function rootEntity(): array
    {
        $values = [];
        foreach ($this->db->request(['FROM' => 'glpi_entities', 'WHERE' => ['id' => 0]])->current() as $column => $value) {
            if (!preg_match(ROOT_ENTITY_COLUMNS, $column)) {
                continue;
            }
            $target = getTableNameForForeignKeyField($column);
            if ($target !== '' && (int) $value > 0 && !isset($this->rows[$target][(int) $value])) {
                continue;
            }
            $values[$column] = $value;
        }
        return $values;
    }

    /** @return array<int, array<string, mixed>> */
    private function crontasks(): array
    {
        $tasks = [];
        foreach ($this->db->request(['SELECT' => ['itemtype', 'name', ...CRONTASK_COLUMNS], 'FROM' => 'glpi_crontasks']) as $row) {
            if ($this->isFromOtherPlugin($row)) {
                continue;
            }
            if ((int) $row['state'] === CronTask::STATE_RUNNING) {
                $row['state'] = CronTask::STATE_WAITING;
            }
            $tasks[] = $row;
        }
        return $tasks;
    }

    /**
     * Noms d'entités clientes présents dans les réglages (titre de règle, texte de formulaire…).
     *
     * @param array<string, mixed> $data
     * @return string[]
     */
    private function clientNamesIn(array $data): array
    {
        $names = [];
        foreach ($this->db->request(['SELECT' => 'name', 'FROM' => 'glpi_entities', 'WHERE' => ['NOT' => ['id' => 0]]]) as $row) {
            if (mb_strlen(trim((string) $row['name'])) >= 3) {
                $names[] = preg_quote(trim($row['name']), '/');
            }
        }
        if ($names === []) {
            return [];
        }
        $pattern = '/(?<![\p{L}\p{N}])(' . implode('|', array_unique($names)) . ')(?![\p{L}\p{N}])/iu';

        $found = [];
        $scan  = static function (string $where, array $row) use (&$found, $pattern): void {
            foreach ($row as $column => $value) {
                if (is_string($value) && preg_match($pattern, $value, $m)) {
                    $found[] = "« {$m[1]} » dans $where, champ $column";
                }
            }
        };
        foreach ($data['tables'] as $table => $rows) {
            foreach ($rows as $row) {
                $scan("$table n° {$row['id']}" . (isset($row['name']) ? " (« {$row['name']} »)" : ''), $row);
            }
        }
        foreach ($data['config'] as $row) {
            $scan("le réglage {$row['context']} / {$row['name']}", ['valeur' => $row['value']]);
        }
        $scan('l\'entité racine', $data['entity']);
        return $found;
    }

    private function copyFiles(string $dir): int
    {
        $count = 0;
        foreach (FILE_DIRS as $relative) {
            if (is_dir(GLPI_VAR_DIR . "/$relative")) {
                $count += copyTree(GLPI_VAR_DIR . "/$relative", "$dir/fichiers/$relative");
            }
        }
        // Images générales de custombranding ; entities/<id> contient les logos des clients.
        $images = GLPI_PLUGIN_DOC_DIR . '/custombranding';
        if (in_array('custombranding', $this->plugins, true) && is_dir($images)) {
            $target = "$dir/fichiers/_plugins/custombranding";
            mkdir($target, 0o750, true);
            foreach (scandir($images) ?: [] as $name) {
                if (is_file("$images/$name") && !is_link("$images/$name") && copy("$images/$name", "$target/$name")) {
                    $count++;
                }
            }
            if (is_dir("$images/entities/0")) {
                $count += copyTree("$images/entities/0", "$target/entities/0");
            }
        }
        return $count;
    }

    /**
     * @param array<string, mixed> $data
     * @param string[] $leaks
     */
    private function report(array $data, int $files, array $leaks): void
    {
        foreach (REPORTED_TABLES as $table => $label) {
            $count = $this->db->tableExists($table) ? countElementsInTable($table) : 0;
            // GLPI neuf contient déjà un client d'API et un article d'aide.
            if ($count > (in_array($table, ['glpi_apiclients', 'glpi_knowbaseitems'], true) ? 1 : 0)) {
                $this->note("$label : jamais repris, à créer chez le client", $count);
            }
        }
        $count = static fn(string $table): int => count($data['tables'][$table] ?? []);
        echo 'GLPI ' . GLPI_VERSION . ', plugins : ' . implode(', ', $this->plugins) . "\n";
        printf(
            "Repris : %d réglages, %d profils, %d formulaires, %d tuiles, %d règles, %d SLA, %d tableaux de bord, %d notifications, %d images\n",
            count($data['config']),
            $count('glpi_profiles'),
            $count('glpi_forms_forms'),
            $count('glpi_helpdesks_tiles_items_tiles'),
            $count('glpi_rules'),
            $count('glpi_slas'),
            $count('glpi_dashboards_dashboards'),
            $count('glpi_notifications'),
            $files
        );
        foreach ($this->notes as $message => $times) {
            echo "  - $message" . ($times > 1 ? " ($times)" : '') . "\n";
        }
        foreach ($leaks as $leak) {
            echo "  ! nom de client gardé (--force) : $leak\n";
        }
    }
}

final class ModelImporter
{
    public function __construct(private DBmysql $db) {}

    public function run(string $dir): void
    {
        $data = json_decode((string) file_get_contents("$dir/donnees.json"), true, 512, JSON_THROW_ON_ERROR);
        $this->check($dir, $data);

        $rights = [];
        foreach ($this->db->request(['SELECT' => 'name', 'DISTINCT' => true, 'FROM' => 'glpi_profilerights']) as $row) {
            $rights[] = $row['name'];
        }

        $this->db->beginTransaction();
        try {
            foreach ($data['tables'] as $table => $rows) {
                $this->db->delete($table, [new QueryExpression('true')]);
                foreach ($rows as $row) {
                    $this->db->insert($table, $row);
                }
            }
            foreach ($data['config'] as $row) {
                $this->db->updateOrInsert('glpi_configs', ['value' => $row['value']], ['context' => $row['context'], 'name' => $row['name']]);
            }
            foreach ($data['crontasks'] as $row) {
                $this->db->update('glpi_crontasks', array_intersect_key($row, array_flip(CRONTASK_COLUMNS)), ['itemtype' => $row['itemtype'], 'name' => $row['name']]);
            }
            if ($data['entity'] !== []) {
                $this->db->update('glpi_entities', $data['entity'], ['id' => 0]);
            }
            $this->completeRights($rights);
            $this->checkAdministrator();
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $files = is_dir("$dir/fichiers") ? copyTree("$dir/fichiers", GLPI_VAR_DIR) : 0;
        printf("%d tables et %d réglages repris, %d images\n", count($data['tables']), count($data['config']), $files);
    }

    /** @param array<string, mixed> $data */
    private function check(string $dir, array $data): void
    {
        $manifest = (string) file_get_contents("$dir/MANIFESTE");
        if (!preg_match('/^format=(\d+)$/m', $manifest, $m) || (int) $m[1] !== MODEL_FORMAT) {
            fail('Ce modèle vient d\'une autre version du script : le recréer.');
        }
        if (!preg_match('/^glpi=(.+)$/m', $manifest, $m) || $m[1] !== GLPI_VERSION) {
            fail('Le modèle vient de GLPI ' . ($m[1] ?? '?') . ', cette installation est en ' . GLPI_VERSION . '.');
        }
        // L'import remplace les réglages : jamais sur un GLPI qui sert déjà.
        foreach (['glpi_tickets', 'glpi_contracts', 'glpi_computers', 'glpi_forms_answerssets'] as $table) {
            if (countElementsInTable($table) > 0) {
                fail("Ce GLPI contient déjà des données ($table) : un modèle ne s'installe que sur un GLPI neuf.");
            }
        }
        if (countElementsInTable('glpi_entities') > 1) {
            fail('Ce GLPI contient déjà des entités : un modèle ne s\'installe que sur un GLPI neuf.');
        }
        $known = modelTables();
        foreach (array_keys($data['tables']) as $table) {
            if (!isset($known[$table]) || !$this->db->tableExists($table)) {
                fail("Table inattendue dans le modèle : $table");
            }
        }
    }

    /**
     * Droits connus de cette installation mais absents du modèle : créés sans aucun accès.
     *
     * @param string[] $rights
     */
    private function completeRights(array $rights): void
    {
        $existing = [];
        foreach ($this->db->request(['SELECT' => ['profiles_id', 'name'], 'FROM' => 'glpi_profilerights']) as $row) {
            $existing[$row['profiles_id']][$row['name']] = true;
        }
        foreach ($existing as $profiles_id => $names) {
            foreach ($rights as $name) {
                if (!isset($names[$name])) {
                    $this->db->insert('glpi_profilerights', ['profiles_id' => $profiles_id, 'name' => $name, 'rights' => 0]);
                }
            }
        }
    }

    /** Les comptes d'origine gardent un profil qui existe, et un super-administrateur peut se connecter. */
    private function checkAdministrator(): void
    {
        $profiles = [];
        foreach ($this->db->request(['SELECT' => 'id', 'FROM' => 'glpi_profiles']) as $row) {
            $profiles[] = (int) $row['id'];
        }
        if ($profiles === []) {
            throw new RuntimeException('Le modèle ne contient aucun profil.');
        }
        $this->db->delete('glpi_profiles_users', ['NOT' => ['profiles_id' => $profiles]]);

        $administrators = $this->db->request([
            'COUNT'      => 'total',
            'FROM'       => 'glpi_profiles_users',
            'INNER JOIN' => [
                'glpi_profilerights' => ['ON' => ['glpi_profilerights' => 'profiles_id', 'glpi_profiles_users' => 'profiles_id']],
                'glpi_users'         => ['ON' => ['glpi_users' => 'id', 'glpi_profiles_users' => 'users_id']],
            ],
            'WHERE'      => [
                'glpi_users.is_active'      => 1,
                'glpi_profilerights.name'   => 'profile',
                'glpi_profilerights.rights' => ['&', UPDATE],
            ],
        ])->current()['total'];
        if ((int) $administrators === 0) {
            throw new RuntimeException('Après l\'import, aucun compte ne pourrait administrer GLPI : import annulé.');
        }
    }
}

// --- Lancement ------------------------------------------------------------------
$command = $argv[1] ?? '';
$dir     = rtrim($argv[2] ?? '', '/');
if (!in_array($command, ['export', 'import'], true) || $dir === '') {
    fail('Usage : php modele.php export <dossier> <plugins> [--force] | import <dossier>');
}

$root = getcwd();
if (!is_file("$root/vendor/autoload.php")) {
    fail('À lancer depuis le dossier de GLPI (/var/www/glpi).');
}
require_once "$root/vendor/autoload.php";
$kernel = new Kernel();
$kernel->boot();

global $DB;
if (!$DB instanceof DBmysql || !$DB->connected) {
    fail('La base de données de GLPI ne répond pas.');
}

try {
    if ($command === 'export') {
        $plugins = array_values(array_filter(explode(',', $argv[3] ?? '')));
        (new ModelExporter($DB, $plugins))->run($dir, in_array('--force', $argv, true));
    } else {
        (new ModelImporter($DB))->run($dir);
    }
} catch (Throwable $e) {
    fail('Échec : ' . $e->getMessage());
}
