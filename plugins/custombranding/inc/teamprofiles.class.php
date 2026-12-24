<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

/**
 * Profils de l'équipe (GLPI 12) : réglages propres à chaque profil de l'interface standard.
 *
 *  - menus « Administration » et « Configuration » masqués ;
 *  - « Ses tickets seulement » : le profil ne voit que les tickets où il est assigné (lui ou l'un
 *    de ses groupes), demandeur ou observateur, même quand ils sont nouveaux. Avec le plugin
 *    formule, l'ingénieur responsable d'un contrat est assigné aux tickets de ce contrat : les
 *    autres ingénieurs ne les voient pas ;
 *  - « Ses contrats seulement » : le profil ne voit que les contrats dont l'utilisateur est
 *    responsable (PluginCustombrandingTeamcontracts, plugin formule) ;
 *  - « Un client à la fois » : l'utilisateur choisit chez quel client il va, et tout son écran ne
 *    concerne que lui (PluginCustombrandingClientspace, plugin formule).
 *
 * Tant que le réglage n'a pas été enregistré, et pour un profil créé depuis, les profils dont le
 * nom contient « ingénieur » (ou « engineer ») ont toutes les options.
 *
 * Masquer un menu ne change aucun droit. « Ses tickets seulement » passe par les droits GLPI de
 * la session (« Voir tous les tickets » et « Voir les nouveaux tickets » retirés, « Voir les
 * tickets assignés » donné) : listes, fiches, recherche, tableaux de bord et API suivent. Le
 * profil enregistré ne change pas.
 *
 *  - stockage : clé « team_profiles » de la configuration, JSON
 *    {"<id du profil>": {"hide": ["admin","config"], "own_tickets": true,
 *    "own_contracts": true, "one_client": true}} ; vide = réglage d'origine.
 */
class PluginCustombrandingTeamprofiles
{
    public const CONFIG_KEY = 'team_profiles';

    /** Préfixe des champs du formulaire de configuration. */
    public const SECTION = 'team_profiles';

    /** Secteurs du menu qu'un profil peut masquer. */
    private const SECTORS = ['admin', 'config'];

    /** Mots qui désignent un profil d'ingénieur (sans accents, en minuscules). */
    private const ENGINEER_WORDS = ['ingenieur', 'engineer'];

    /** Droit « tickets » d'origine, gardé en session avec celui donné à sa place. */
    private const SESSION_KEY = 'custombranding_ticket_right';

    /** @var int onglets « Tickets » d'un contrat en cours de capture */
    private static $capturing = 0;

    // ---------------------------------------------------------------------------------------
    // Réglages
    // ---------------------------------------------------------------------------------------

    /**
     * @param int    $profiles_id
     * @param string $name        nom du profil, pour le réglage d'origine
     *
     * @return array{hide: string[], own_tickets: bool, own_contracts: bool, one_client: bool}
     */
    public static function getSettings(int $profiles_id, string $name): array
    {
        $stored = json_decode(PluginCustombrandingConfig::get(self::CONFIG_KEY), true);
        $entry  = is_array($stored) ? ($stored[$profiles_id] ?? null) : null;
        if (is_array($entry)) {
            $hide = is_array($entry['hide'] ?? null) ? $entry['hide'] : [];
            return [
                'hide'        => array_values(array_intersect(self::SECTORS, $hide)),
                'own_tickets' => !empty($entry['own_tickets']),
                // Absents d'une configuration enregistrée avant ces options : réglage d'origine.
                'own_contracts' => (bool) ($entry['own_contracts'] ?? self::isEngineerName($name)),
                'one_client'    => (bool) ($entry['one_client'] ?? self::isEngineerName($name)),
            ];
        }

        $is_engineer = self::isEngineerName($name);
        return [
            'hide'          => $is_engineer ? self::SECTORS : [],
            'own_tickets'   => $is_engineer,
            'own_contracts' => $is_engineer,
            'one_client'    => $is_engineer,
        ];
    }

    /**
     * @param string $name
     *
     * @return bool
     */
    private static function isEngineerName(string $name): bool
    {
        $name = strtr(mb_strtolower($name, 'UTF-8'), ['é' => 'e', 'è' => 'e', 'ê' => 'e']);
        foreach (self::ENGINEER_WORDS as $word) {
            if (strpos($name, $word) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{hide: string[], own_tickets: bool, own_contracts: bool, one_client: bool}|null null hors de l'interface standard, ou
     *                                                       pour un compte client
     */
    private static function forActiveProfile(): ?array
    {
        $profile = $_SESSION['glpiactiveprofile'] ?? null;
        if (
            !is_array($profile)
            || empty($profile['id'])
            || ($profile['interface'] ?? '') !== 'central'
            || !PluginCustombrandingToolbox::isGlpi12OrLater()
            || PluginCustombrandingClientaccount::isClient()
        ) {
            return null;
        }
        return self::getSettings((int) $profile['id'], (string) ($profile['name'] ?? ''));
    }

    /**
     * @return bool le profil actif est réglé sur « Ses contrats seulement »
     */
    public static function hasOwnContractsOnly(): bool
    {
        $settings = self::forActiveProfile();
        return $settings !== null && $settings['own_contracts'];
    }

    /**
     * @return bool le profil actif est réglé sur « Un client à la fois »
     */
    public static function hasOneClientAtATime(): bool
    {
        $settings = self::forActiveProfile();
        return $settings !== null && $settings['one_client'];
    }

    // ---------------------------------------------------------------------------------------
    // Menu
    // ---------------------------------------------------------------------------------------

    /**
     * Secteurs à retirer du menu du profil actif, au format de PluginCustombrandingMenu.
     *
     * @return array<string, array<string, true>> secteur => [clé d'entrée => true]
     */
    public static function getHiddenMenu(): array
    {
        $settings = self::forActiveProfile();
        return $settings === null
            ? []
            : array_fill_keys($settings['hide'], [PluginCustombrandingMenu::SECTOR => true]);
    }

    // ---------------------------------------------------------------------------------------
    // Tickets
    // ---------------------------------------------------------------------------------------

    /**
     * À chaque page et au changement de profil : droit « tickets » de la session d'un profil
     * limité à ses tickets, ou droit d'origine si le réglage a changé.
     *
     * @return void
     */
    public static function applyToSession(): void
    {
        $right = $_SESSION['glpiactiveprofile']['ticket'] ?? null;
        if ($right === null) {
            unset($_SESSION[self::SESSION_KEY]);
            return;
        }

        $right       = (int) $right;
        $profiles_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        $saved       = $_SESSION[self::SESSION_KEY] ?? null;
        // Change quand GLPI recharge les droits d'un profil modifié.
        $updated     = (string) ($_SESSION['glpiactiveprofile']['last_rights_update'] ?? '');
        // Droit donné par une page précédente. Sinon, GLPI vient de recharger celui du profil.
        $original = is_array($saved) && $saved['profile'] === $profiles_id && $saved['limited'] === $right
            && ($saved['updated'] ?? null) === $updated
            ? (int) $saved['original']
            : $right;

        // Droits qui montrent les tickets des autres.
        $others   = Ticket::READALL | Ticket::READNEWTICKET;
        $settings = self::forActiveProfile();
        if ($settings === null || !$settings['own_tickets'] || ($original & $others) === 0) {
            $_SESSION['glpiactiveprofile']['ticket'] = $original;
            unset($_SESSION[self::SESSION_KEY]);
            return;
        }

        $limited = ($original & ~$others) | Ticket::READMY | Ticket::READASSIGN;
        $_SESSION['glpiactiveprofile']['ticket'] = $limited;
        $_SESSION[self::SESSION_KEY] = [
            'profile'  => $profiles_id,
            'original' => $original,
            'limited'  => $limited,
            'updated'  => $updated,
        ];
    }

    /**
     * Hook « post_init » : GLPI recharge les droits d'un profil modifié pendant le contrôle de
     * la session, après l'initialisation des plugins. Le réglage est appliqué de nouveau juste
     * avant la page.
     *
     * @return void
     */
    public static function postInit(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        $settings = self::forActiveProfile();
        if (PHP_SAPI === 'cli' || !is_object($kernel) || $settings === null || !$settings['own_tickets']) {
            return;
        }
        $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.controller', [self::class, 'applyToSession'], -10);
    }

    /**
     * Onglet « Tickets » d'un contrat, où GLPI nomme tous les tickets du contrat, pour un profil
     * limité à ses tickets.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …, 'tabnum' => …]]
     *
     * @return bool
     */
    private static function isFilteredTab($params): bool
    {
        if (
            !is_array($params)
            || !($params['item'] ?? null) instanceof Contract
            || ($params['options']['itemtype'] ?? null) !== Ticket_Contract::class
        ) {
            return false;
        }
        $settings = self::forActiveProfile();
        return $settings !== null && $settings['own_tickets'];
    }

    /**
     * Hook « pre_show_tab » : contenu de GLPI mis de côté.
     *
     * @param mixed $params voir isFilteredTab()
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        if (self::isFilteredTab($params)) {
            self::$capturing++;
            ob_start();
        }
    }

    /**
     * Hook « post_show_tab » : contenu de GLPI réaffiché sans les tickets des autres.
     *
     * @param mixed $params voir isFilteredTab()
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        if (self::$capturing === 0 || !self::isFilteredTab($params)) {
            return;
        }
        self::$capturing--;

        $kept = 0;
        $html = preg_replace_callback(
            '#<tr\b[^>]*\bdata-itemtype="Ticket_Contract"[^>]*>.*?</tr>#s',
            static function (array $row) use (&$kept): string {
                $link   = new Ticket_Contract();
                $ticket = new Ticket();
                if (
                    preg_match('#^<tr\b[^>]*\bdata-id="(\d+)"#', $row[0], $id) !== 1
                    || !$link->getFromDB((int) $id[1])
                    || !$ticket->can((int) $link->fields['tickets_id'], READ)
                ) {
                    return '';
                }
                $kept++;
                return $row[0];
            },
            (string) ob_get_clean(),
            -1,
            $rows
        );
        // Aucune ligne à montrer : le tableau vide laisse place au message de GLPI.
        echo $rows > 0 && $kept === 0
            ? '<div class="alert alert-info">' . PluginCustombrandingToolbox::e(__('No results found')) . '</div>'
            : (string) $html;
    }

    // ---------------------------------------------------------------------------------------
    // Configuration
    // ---------------------------------------------------------------------------------------

    /**
     * Profils de l'interface standard, sans ceux que les clients créent pour leur entité.
     *
     * @return array<int, string> identifiant => nom
     */
    private static function getProfiles(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => Profile::getTable(),
                'WHERE'  => ['interface' => 'central'],
                'ORDER'  => ['name', 'id'],
            ]) as $row
        ) {
            if (!PluginCustombrandingEntityprofiles::isEntityProfile((int) $row['id'])) {
                $names[(int) $row['id']] = (string) $row['name'];
            }
        }
        return $names;
    }

    /**
     * Nouvelle configuration à partir du formulaire.
     *
     * @param mixed $posted [id du profil => ['hide' => [secteur, …], 'own_tickets' => '1', 'own_contracts' => '1', 'one_client' => '1']]
     *
     * @return string JSON
     */
    public static function buildFromPost($posted): string
    {
        $posted = is_array($posted) ? $posted : [];
        $values = [];
        // Cases absentes de la page sans le plugin formule : réglage gardé.
        $has_contracts = PluginCustombrandingTeamcontracts::isAvailable();
        foreach (self::getProfiles() as $id => $name) {
            $entry = is_array($posted[$id] ?? null) ? $posted[$id] : [];
            $hide  = is_array($entry['hide'] ?? null) ? $entry['hide'] : [];
            // Le profil qui règle cette page garde « Configuration », qui y mène.
            $sectors = self::isActiveProfile($id) ? array_diff(self::SECTORS, ['config']) : self::SECTORS;
            $values[$id] = [
                'hide'        => array_values(array_intersect($sectors, $hide)),
                'own_tickets' => !empty($entry['own_tickets']),
                'own_contracts' => $has_contracts ? !empty($entry['own_contracts']) : self::getSettings($id, $name)['own_contracts'],
                'one_client'    => $has_contracts ? !empty($entry['one_client']) : self::getSettings($id, $name)['one_client'],
            ];
        }
        $json = json_encode((object) $values);
        return is_string($json) ? $json : '';
    }

    /**
     * @param int $profiles_id
     *
     * @return bool
     */
    private static function isActiveProfile(int $profiles_id): bool
    {
        return $profiles_id === (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
    }

    /**
     * Carte « Profils de l'équipe » du formulaire de configuration (dans le formulaire principal).
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        if (!PluginCustombrandingToolbox::isGlpi12OrLater()) {
            return;
        }

        $e = static function ($value): string {
            return PluginCustombrandingToolbox::e($value);
        };

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-users-group me-2"></i>'
            . $e(__('Team profiles', 'custombranding')) . '</h3></div>';
        echo '<div class="card-body">';
        echo '<input type="hidden" name="' . self::SECTION . '_form" value="1">';
        echo '<p class="text-muted mb-2">' . $e(__('Hiding a menu does not change the rights of the profile. "Own tickets only": tickets assigned to the user or their groups, and tickets they opened or follow. A ticket assigned to nobody is only seen by the profiles that see all tickets.', 'custombranding')) . '</p>';
        $has_contracts = PluginCustombrandingTeamcontracts::isAvailable();
        if ($has_contracts) {
            echo '<p class="text-muted mb-2">' . $e(__('"Own contracts only": the contracts whose "Person in charge" field names the user. The profile still needs the right to read contracts.', 'custombranding')) . '</p>';
            echo '<p class="text-muted mb-2">' . $e(__('"One client at a time": the user first chooses one of their clients, then their whole screen is about this client only. Their clients: those with a contract they are in charge of, or with an open ticket assigned to them.', 'custombranding')) . '</p>';
        }

        $columns = [
            'admin'       => sprintf(__('Hide "%s"', 'custombranding'), __('Administration')),
            'config'      => sprintf(__('Hide "%s"', 'custombranding'), __('Setup')),
            'own_tickets' => __('Own tickets only', 'custombranding'),
        ];
        if ($has_contracts) {
            $columns['own_contracts'] = __('Own contracts only', 'custombranding');
            $columns['one_client']    = __('One client at a time', 'custombranding');
        }
        echo '<div class="table-responsive"><table class="table table-sm table-vcenter mb-0"><thead><tr>';
        echo '<th scope="col">' . $e(_n('Profile', 'Profiles', 1)) . '</th>';
        foreach ($columns as $label) {
            echo '<th scope="col" class="text-center">' . $e($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach (self::getProfiles() as $id => $name) {
            $settings = self::getSettings($id, $name);
            echo '<tr><th scope="row" class="fw-normal">' . $e($name) . '</th>';
            foreach ($columns as $key => $label) {
                $is_sector = in_array($key, self::SECTORS, true);
                $locked    = $key === 'config' && self::isActiveProfile($id);
                $checked   = $is_sector ? in_array($key, $settings['hide'], true) : $settings[$key];
                echo '<td class="text-center"><input type="checkbox" class="form-check-input"'
                    . ' name="' . self::SECTION . '[' . $id . ']' . ($is_sector ? '[hide][]' : '[' . $key . ']') . '"'
                    . ' value="' . $e($is_sector ? $key : '1') . '"'
                    . ' aria-label="' . $e($name . ' : ' . $label) . '"'
                    . ($locked ? ' disabled title="' . $e(__('Your own profile keeps this menu: it leads to this page.', 'custombranding')) . '"' : '')
                    . ($checked && !$locked ? ' checked' : '') . '></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        echo '</div></div>';
    }
}
