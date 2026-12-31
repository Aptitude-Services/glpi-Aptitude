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
 * Portail self-service moderne (GLPI 11 et 12, interface simplifiée).
 *
 * L'admin d'une entité cliente (GLPI 12) garde l'interface standard et ses droits, avec la même
 * présentation : voir isClientAdmin().
 *
 * Option « portal_layout = modern ». Rien ne change dans le cœur de GLPI :
 *  - menu : GLPI impose la barre horizontale au self-service ; resources/portal.css la place
 *    en colonne à gauche (écrans d'au moins 992 px). Le hook « redefine_menus » renomme
 *    « Accueil » et « Tickets », et range dans la rubrique « Assistance » les formulaires des
 *    tuiles de l'accueil (« Signaler un incident »…), le catalogue et « Mes tickets » ;
 *  - barre du haut : recherche de tickets, cloche et bouton « Nouveau ticket »,
 *    construite par resources/portal.js, servi par front/portal.js.php avec ses textes et
 *    ses données ;
 *  - accueil : le hook « display_central » affiche quatre indicateurs et le tableau des
 *    tickets ; la feuille de style masque alors la bannière, les tuiles et les onglets natifs.
 *    Si l'affichage échoue, l'accueil natif reste visible (règles en « :has(.cb-portal) »).
 *
 * Les tickets sont ceux que la liste native montre à l'utilisateur : mêmes droits
 * (Ticket::getCriteriaFromProfile(), comme les tableaux de bord de GLPI) et mêmes entités.
 *
 * Ce fichier reste lisible par PHP 7.4 : il est chargé sous GLPI 10, où l'option est sans effet.
 */
class PluginCustombrandingPortal
{
    /** Feuille de style du portail. */
    private const CSS_FILE = __DIR__ . '/../resources/portal.css';

    /** Script du portail. */
    private const JS_FILE = __DIR__ . '/../resources/portal.js';

    /** Tickets chargés dans le tableau de l'accueil (les plus récemment modifiés). */
    public const MAX_TICKETS = 500;

    /** Période de calcul du délai moyen de prise en charge, en jours. */
    private const DELAY_PERIOD_DAYS = 90;

    /** Paramètre d'adresse de la recherche de la barre du haut (repris par le tableau de l'accueil). */
    public const SEARCH_PARAM = 'cb_q';

    /** Pages des tuiles « page de GLPI » déjà présentes dans le menu natif du self-service. */
    private const NATIVE_MENU_PAGES = ['service_catalog', 'faq', 'reservation', 'tickets'];

    /**
     * Rubrique « Assistance » du portail. Clés de GLPI : les pages de tickets les citent pour le fil
     * d'Ariane et l'entrée active.
     */
    private const ASSISTANCE = 'tickets';
    private const MY_TICKETS = 'ticket';

    /** @var array<int, array{key: string, kind: string, title: string, path: string, url: string, icon: string, renamed: bool}>|null */
    private static $tile_links = null;

    /**
     * Option activée (et version de GLPI compatible) ?
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PluginCustombrandingToolbox::isGlpi11OrLater() && PluginCustombrandingConfig::isPortalModern();
    }

    /**
     * Option activée ET utilisateur connecté sur l'interface simplifiée, ou admin client ?
     *
     * @return bool
     */
    public static function isActive(): bool
    {
        return self::isEnabled()
            && Session::getLoginUserID() !== false
            && (Session::getCurrentInterface() === 'helpdesk' || self::isClientAdmin());
    }

    /**
     * Admin client : il garde l'interface standard (utilisateurs, matériels, contrats…), avec
     * la présentation du portail : colonne du menu, barre du haut, accueil.
     *
     * @return bool
     */
    public static function isClientAdmin(): bool
    {
        return PluginCustombrandingClientpages::isActive();
    }

    /**
     * Admin client : barre de menu horizontale de GLPI, celle que resources/portal.css place en
     * colonne. La préférence de l'utilisateur n'est changée que dans sa session ; elle est
     * rétablie s'il passe à un autre profil.
     *
     * @return void
     */
    public static function applyLayoutToSession(): void
    {
        $key = 'custombranding_page_layout';
        if (self::isEnabled() && self::isClientAdmin()) {
            if (($_SESSION['glpipage_layout'] ?? '') !== 'horizontal') {
                $_SESSION[$key]              = $_SESSION['glpipage_layout'] ?? '';
                $_SESSION['glpipage_layout'] = 'horizontal';
            }
        } elseif (isset($_SESSION[$key])) {
            $_SESSION['glpipage_layout'] = $_SESSION[$key];
            unset($_SESSION[$key]);
        }
    }

    /**
     * Règles CSS du portail (contenu de resources/portal.css). Écrites pour l'interface
     * simplifiée (« body.helpdesk »), elles visent l'interface standard pour un admin client.
     *
     * @return string chaîne vide si le fichier est illisible
     */
    public static function getStylesheet(): string
    {
        $css = is_readable(self::CSS_FILE) ? file_get_contents(self::CSS_FILE) : false;
        if (!is_string($css)) {
            return '';
        }
        return self::isClientAdmin() ? str_replace('body.helpdesk', 'body.central', $css) : $css;
    }

    // ---------------------------------------------------------------------------------------
    // Menu
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « redefine_menus ».
     *
     * @param mixed $menu
     *
     * @return mixed
     */
    public static function adaptMenu($menu)
    {
        if (!is_array($menu) || !self::isActive()) {
            return $menu;
        }
        return self::isClientAdmin() ? self::adaptClientAdminMenu($menu) : self::adaptPortalMenu($menu);
    }

    /**
     * Admin client : le menu de l'utilisateur d'abord, à l'identique, puis les rubriques de
     * l'interface standard. Ce que le premier contient déjà n'est pas répété dans les secondes.
     *
     * @param array $menu
     *
     * @return array
     */
    private static function adaptClientAdminMenu(array $menu): array
    {
        $portal = Html::generateHelpMenu();
        unset($portal['plugins']); // Les plugins ont leurs propres rubriques dans l'interface standard.
        $portal['home']['default'] = '/front/central.php';

        if (isset($portal['reservation'])) {
            $menu = self::hideEntries($menu, 'tools', ['reservationitem']);
        }
        $menu = self::hideEntries($menu, 'helpdesk', ['ticket', 'glpi\\form\\servicecatalog\\servicecatalog']);

        $result = [];
        foreach (self::adaptPortalMenu($portal) as $key => $entry) {
            if ($key === self::ASSISTANCE) {
                $result['helpdesk'] = self::mergeAssistance($entry, $menu['helpdesk'] ?? []);
            } else {
                $result[$key] = $entry;
            }
        }
        return $result + $menu;
    }

    /**
     * Entrées déjà dans le menu de l'utilisateur, retirées d'un secteur de l'interface standard.
     *
     * @param array    $menu
     * @param string   $sector
     * @param string[] $entries
     *
     * @return array
     */
    private static function hideEntries(array $menu, string $sector, array $entries): array
    {
        if (!isset($menu[$sector]['content']) || !is_array($menu[$sector]['content'])) {
            return $menu;
        }
        foreach ($entries as $entry) {
            // Sans « page », l'entrée n'est plus dessinée ; ses boutons (« Ajouter »…) restent.
            unset($menu[$sector]['content'][$entry]['page']);
        }
        if (!self::hasPages($menu[$sector]['content'])) {
            $menu[$sector]['display'] = false;
        }
        return $menu;
    }

    /**
     * @param array $content entrées d'un secteur
     *
     * @return bool l'une d'elles est dessinée
     */
    private static function hasPages(array $content): bool
    {
        foreach ($content as $entry) {
            if (is_array($entry) && isset($entry['page'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Admin client : une seule rubrique « Assistance », celle de l'utilisateur puis ce que
     * l'interface standard y ajoute selon le profil (planning, statistiques…).
     *
     * @param array $portal rubrique du portail
     * @param array $native secteur « helpdesk », sans ce que la première contient déjà
     *
     * @return array
     */
    private static function mergeAssistance(array $portal, array $native): array
    {
        $content = is_array($native['content'] ?? null) ? $native['content'] : [];
        if (!self::hasPages($content)) {
            // Sans autre entrée, ce secteur n'était pas dessiné : son lien « Tableau de bord » non plus.
            unset($native['default_dashboard']);
        }
        unset($native['display']);

        // Les boutons d'une liste sont ceux de l'interface standard. Pas de lettre soulignée
        // (raccourci clavier de GLPI) au milieu du libellé.
        $entries = [];
        foreach ($portal['content'] as $key => $entry) {
            $known = is_array($content[$key] ?? null) ? $content[$key] : [];
            if (isset($known['links'])) {
                unset($entry['links']);
            }
            $entries[$key] = array_merge($known, $entry, ['shortcut' => '']);
        }
        $portal['content'] = $entries + $content;
        return array_merge($native, $portal);
    }

    /**
     * Menu de l'interface simplifiée : « Tableau de bord », puis la rubrique « Assistance » avec un
     * lien par formulaire des tuiles de l'accueil, le catalogue de services et « Mes tickets ».
     *
     * @param array $menu
     *
     * @return array
     */
    private static function adaptPortalMenu(array $menu): array
    {
        if (isset($menu['home']) && is_array($menu['home'])) {
            $menu['home']['title'] = __('Dashboard');
            $menu['home']['icon']  = 'ti ti-layout-dashboard';
        }

        // Entrées masquées dans la configuration du plugin : pages de GLPI, puis tuiles.
        $menu    = PluginCustombrandingPortalmenu::apply($menu);
        $hidden  = PluginCustombrandingPortalmenu::getHidden();
        $content = [];
        foreach (self::getTileLinks() as $index => $link) {
            if (isset($hidden[$link['key']])) {
                continue;
            }
            $content['custombranding_tile_' . $index] = [
                'title' => $link['title'],
                'page'  => $link['path'],
                'icon'  => $link['icon'],
            ];
        }
        if (isset($menu['create_ticket']['default']) && ($menu['create_ticket']['display'] ?? true) !== false) {
            $content['create_ticket'] = [
                'title' => $menu['create_ticket']['title'],
                'page'  => $menu['create_ticket']['default'],
                'icon'  => $menu['create_ticket']['icon'],
            ];
            // Plus dessinée ici ; son titre reste au fil d'Ariane de sa page.
            $menu['create_ticket']['display'] = false;
        }
        if (isset($menu['tickets']['default'])) {
            $content[self::MY_TICKETS] = array_merge($menu['tickets']['content'][self::MY_TICKETS] ?? [], [
                'title' => __('My tickets', 'custombranding'),
                'page'  => $menu['tickets']['default'],
                'icon'  => 'ti ti-ticket',
            ]);
        }
        if ($content === []) {
            return $menu;
        }

        $first  = $content[self::MY_TICKETS] ?? reset($content);
        $result = isset($menu['home']) ? ['home' => $menu['home']] : [];
        $result[self::ASSISTANCE] = [
            'title'   => __('Assistance'),
            'icon'    => 'ti ti-headset',
            'default' => $first['page'],
            'content' => $content,
        ];
        unset($menu['home'], $menu['tickets']);
        return $result + $menu;
    }

    /**
     * Liens des tuiles de l'accueil visibles par l'utilisateur, hors pages déjà dans le menu
     * natif (catalogue, FAQ, réservations, tickets) et hors pages externes : le menu de GLPI
     * préfixe chaque adresse par la racine de l'application.
     *
     * @return array<int, array{key: string, kind: string, title: string, path: string, url: string, icon: string, renamed: bool}>
     */
    public static function getTileLinks(): array
    {
        if (self::$tile_links !== null) {
            return self::$tile_links;
        }
        self::$tile_links = [];

        $manager = 'Glpi\\Helpdesk\\Tile\\TilesManager';
        if (
            !class_exists($manager)
            || !method_exists($manager, 'getInstance')
            || !method_exists('Session', 'getCurrentSessionInfo')
        ) {
            return self::$tile_links;
        }
        $session_info = Session::getCurrentSessionInfo();
        if ($session_info === null) {
            return self::$tile_links;
        }

        foreach (self::getTiles($manager::getInstance(), $session_info) as $tile) {
            $link = self::describeTile($tile);
            if ($link !== null) {
                self::$tile_links[] = $link;
            }
        }
        return self::$tile_links;
    }

    /**
     * Tuiles de l'accueil visibles par le compte. GLPI ne permet de régler des tuiles que sur un
     * profil de l'interface simplifiée : un admin client recevrait celles de l'entité même quand
     * le profil User a les siennes, donc d'autres formulaires. Il reçoit celles du profil User ;
     * le contrôle d'accès de chaque formulaire reste vérifié pour son propre compte. Si aucune ne
     * lui est ouverte (formulaire réservé au profil User), il garde celles de l'entité.
     *
     * @param \Glpi\Helpdesk\Tile\TilesManager $manager
     * @param \Glpi\Session\SessionInfo         $session_info
     *
     * @return array
     */
    private static function getTiles($manager, $session_info): array
    {
        if (self::isClientAdmin()) {
            $profile = Profile::getById(PluginCustombrandingProfilechoice::getUserProfileId());
            $tiles   = $profile instanceof Profile && $profile->acceptTiles() ? $manager->getTilesForItem($profile) : [];
            $tiles   = array_filter($tiles, static function ($tile) use ($session_info): bool {
                return $tile->isAvailable($session_info);
            });
            if ($tiles !== []) {
                return $tiles;
            }
        }
        return $manager->getVisibleTilesForSession($session_info);
    }

    /**
     * Lien de menu d'une tuile, sans vérifier que l'utilisateur la voit.
     *
     * @param mixed $tile
     *
     * @return array{key: string, kind: string, title: string, path: string, url: string, icon: string, renamed: bool}|null
     *         null si la tuile n'a pas d'entrée à elle dans le menu ; « key » : voir PluginCustombrandingPortalmenu
     */
    public static function describeTile($tile): ?array
    {
        $kind = self::getTileKind($tile);
        if ($kind === null) {
            return null;
        }
        $url  = (string) $tile->getTileUrl();
        $path = self::toAppPath($url);
        if ($path === null) {
            return null;
        }
        $title   = trim((string) $tile->getTitle());
        $renamed = $kind === 'form' && self::isDefaultIncidentTitle($title);
        return [
            'key'     => $kind === 'form'
                ? PluginCustombrandingPortalmenu::getFormKey((int) ($tile->fields['forms_forms_id'] ?? 0))
                : PluginCustombrandingPortalmenu::APPROVAL,
            'kind'    => $kind,
            'title'   => $renamed ? __('Create a ticket', 'custombranding') : $title,
            'path'    => $path,
            'url'     => $url,
            'icon'    => self::guessIcon($title, $kind),
            'renamed' => $renamed,
        ];
    }

    /**
     * Nom d'origine du formulaire d'incident de GLPI ? Il est affiché « Créer un ticket » : ce
     * formulaire sert à toutes les demandes. Un nom choisi par l'administrateur est gardé.
     *
     * Le nom est enregistré dans la langue de l'installation, d'où les deux noms en dur.
     *
     * @param string $title
     *
     * @return bool
     */
    private static function isDefaultIncidentTitle(string $title): bool
    {
        $defaults = ['Report an issue', 'Signaler un incident', __('Report an issue')];
        return in_array(self::fold($title), array_map([self::class, 'fold'], $defaults), true);
    }

    /**
     * Entrées du bouton « Nouveau ticket » : formulaires des tuiles, puis catalogue de services
     * s'il est activé pour l'entité. Une entrée masquée du menu l'est aussi ici, sauf s'il n'en
     * reste aucune : le masquage vaut pour tous les clients, alors que les formulaires ouverts
     * dépendent du compte ; il ne doit pas retirer à un compte son seul moyen de créer un ticket.
     * Sans aucun formulaire ouvert au compte, ni catalogue, le bouton n'est pas affiché.
     *
     * @return array<int, array{title: string, url: string, icon: string}>
     */
    public static function getNewTicketLinks(): array
    {
        return array_values(self::getNewTicketEntries());
    }

    /**
     * Page ouverte à la place du formulaire de création de GLPI : le seul formulaire du bouton
     * « Nouveau ticket », sinon le catalogue, sinon le premier formulaire (les autres restent dans
     * la colonne de menu).
     *
     * @return string|null null si rien n'est ouvert au compte : le formulaire de GLPI reste affiché
     */
    public static function getNewTicketUrl(): ?string
    {
        $entries = self::getNewTicketEntries();
        $entry   = count($entries) > 1 && isset($entries['create_ticket']) ? $entries['create_ticket'] : reset($entries);
        return $entry === false ? null : $entry['url'];
    }

    /**
     * @return array<string, array{title: string, url: string, icon: string}> voir getNewTicketLinks()
     */
    private static function getNewTicketEntries(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $links = [];
        foreach (self::getTileLinks() as $link) {
            if ($link['kind'] === 'form') {
                $links[$link['key']] = ['title' => $link['title'], 'url' => $link['url'], 'icon' => $link['icon']];
            }
        }

        $entity = Entity::getById(Session::getActiveEntity());
        if ($entity instanceof Entity && method_exists($entity, 'isServiceCatalogEnabled') && $entity->isServiceCatalogEnabled()) {
            $links['create_ticket'] = [
                'title' => __('Service catalog'),
                'url'   => rtrim((string) $CFG_GLPI['root_doc'], '/') . '/ServiceCatalog',
                'icon'  => 'ti ti-apps',
            ];
        }

        // Les entrées masquées sont un réglage de la présentation moderne.
        $shown = self::isEnabled() ? array_diff_key($links, PluginCustombrandingPortalmenu::getHidden()) : $links;
        if ($shown !== []) {
            return $shown;
        }
        // Tout est masqué : les formulaires du compte ; le catalogue masqué seulement à défaut.
        $forms = array_diff_key($links, ['create_ticket' => true]);
        return $forms === [] ? $links : $forms;
    }

    /**
     * Nature d'une tuile pour le menu : « form », « approval », ou null (tuile ignorée).
     *
     * @param mixed $tile
     *
     * @return string|null
     */
    private static function getTileKind($tile): ?string
    {
        if ($tile instanceof \Glpi\Helpdesk\Tile\FormTile) {
            return 'form';
        }
        if ($tile instanceof \Glpi\Helpdesk\Tile\GlpiPageTile) {
            $page = (string) ($tile->fields['page'] ?? '');
            return in_array($page, self::NATIVE_MENU_PAGES, true) ? null : 'approval';
        }
        // Pages externes : adresse absolue, que le menu de GLPI préfixerait.
        return null;
    }

    /**
     * Adresse interne sans la racine de l'application (« /Form/Render/3 »), ou null si
     * l'adresse est externe.
     *
     * @param string $url
     *
     * @return string|null
     */
    private static function toAppPath(string $url): ?string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $root = rtrim((string) $CFG_GLPI['root_doc'], '/');
        if ($root !== '' && strpos($url, $root . '/') === 0) {
            return substr($url, strlen($root));
        }
        if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            return $url;
        }
        return null;
    }

    /**
     * Icône d'un lien de tuile, devinée d'après son titre (les formulaires n'ont pas d'icône).
     *
     * @param string $title
     * @param string $kind
     *
     * @return string
     */
    private static function guessIcon(string $title, string $kind): string
    {
        if ($kind === 'approval') {
            return 'ti ti-checklist';
        }
        $text = self::fold($title);
        foreach (['incident', 'panne', 'probleme', 'issue', 'bug', 'erreur', 'signal', 'report'] as $word) {
            if (strpos($text, $word) !== false) {
                return 'ti ti-alert-triangle';
            }
        }
        foreach (['demand', 'request', 'service', 'besoin', 'commande', 'acces', 'access'] as $word) {
            if (strpos($text, $word) !== false) {
                return 'ti ti-tool';
            }
        }
        return 'ti ti-file-plus';
    }

    /**
     * Texte en minuscules sans accents (comparaisons, recherche).
     *
     * @param string $text
     *
     * @return string
     */
    private static function fold(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        return strtr($text, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e',
            'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o',
            'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'œ' => 'oe',
            'æ' => 'ae',
        ]);
    }

    // ---------------------------------------------------------------------------------------
    // Données
    // ---------------------------------------------------------------------------------------

    /**
     * Statuts « résolu » et « clos ».
     *
     * @return int[]
     */
    private static function getDoneStatuses(): array
    {
        return array_map('intval', array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()));
    }

    /**
     * Requête de base : tickets non supprimés des entités actives, restreints aux droits du profil.
     *
     * @param array $select Champs de glpi_tickets
     * @param array $where  Conditions supplémentaires
     *
     * @return array critères pour $DB->request()
     */
    public static function getBaseCriteria(array $select, array $where = []): array
    {
        $table  = Ticket::getTable();
        $fields = [];
        foreach ($select as $field) {
            $fields[] = $table . '.' . $field;
        }
        return array_merge_recursive(
            [
                'SELECT'   => $fields,
                'DISTINCT' => true,
                'FROM'     => $table,
                'WHERE'    => array_merge(
                    [$table . '.is_deleted' => 0],
                    getEntitiesRestrictCriteria($table),
                    $where
                ),
            ],
            Ticket::getCriteriaFromProfile()
        );
    }

    /**
     * Tickets du tableau de l'accueil, les plus récemment modifiés d'abord.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getTickets(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table    = Ticket::getTable();
        $criteria = self::getBaseCriteria(
            ['id', 'name', 'type', 'status', 'priority', 'date', 'date_mod']
        );
        $criteria['ORDER'] = [$table . '.date_mod DESC', $table . '.id DESC'];
        $criteria['LIMIT'] = self::MAX_TICKETS;

        $tickets = [];
        foreach ($DB->request($criteria) as $row) {
            $tickets[] = $row;
        }

        // Référence propre à l'entité (GLPI 12) ; sinon l'identifiant du ticket.
        $has_references = PluginCustombrandingTicketref::isReady();
        $ids            = array_map('intval', array_column($tickets, 'id'));
        $references     = PluginCustombrandingTicketref::getMany($ids);
        $requesters     = self::getRequesters($ids);
        foreach ($tickets as &$ticket) {
            $id        = (int) $ticket['id'];
            $ticket['requester'] = implode(', ', $requesters[$id] ?? []);
            $reference = $references[$id] ?? null;
            if ($has_references) {
                $ticket['ref_number'] = $reference['number'] ?? 0;
                $ticket['reference']  = $reference['reference'] ?? PluginCustombrandingTicketref::get($id);
            } else {
                $ticket['ref_number'] = $id;
                $ticket['reference']  = '#' . str_pad((string) $id, 3, '0', STR_PAD_LEFT);
            }
        }
        unset($ticket);
        return $tickets;
    }

    /**
     * Demandeurs des tickets : nom affiché, ou adresse e-mail d'un demandeur sans compte.
     *
     * @param int[] $tickets_ids
     *
     * @return array<int, string[]> ticket => demandeurs
     */
    private static function getRequesters(array $tickets_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($tickets_ids === []) {
            return [];
        }
        $names      = [];
        $requesters = [];
        foreach (
            $DB->request([
                'SELECT' => ['tickets_id', 'users_id', 'alternative_email'],
                'FROM'   => Ticket_User::getTable(),
                'WHERE'  => ['tickets_id' => $tickets_ids, 'type' => CommonITILActor::REQUESTER],
                'ORDER'  => 'id',
            ]) as $row
        ) {
            $users_id = (int) $row['users_id'];
            if ($users_id > 0) {
                $names[$users_id] = $names[$users_id] ?? (string) getUserName($users_id);
            }
            $name = $users_id > 0 ? $names[$users_id] : (string) $row['alternative_email'];
            if ($name !== '') {
                $requesters[(int) $row['tickets_id']][] = $name;
            }
        }
        return $requesters;
    }

    /**
     * Indicateurs de l'accueil, calculés sur tous les tickets visibles (pas seulement ceux du tableau).
     *
     * @return array{open: int, open_requests: int, open_incidents: int, open_taken: int, waiting: int,
     *               solved_month: int, solved_previous: int, delay: int|null}
     */
    public static function getStats(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table      = Ticket::getTable();
        $done       = self::getDoneStatuses();
        $this_month = date('Y-m-01 00:00:00');
        $prev_month = date('Y-m-01 00:00:00', (int) strtotime('first day of previous month'));
        $since      = date('Y-m-d H:i:s', time() - self::DELAY_PERIOD_DAYS * DAY_TIMESTAMP);

        $criteria = self::getBaseCriteria(
            ['id', 'type', 'status', 'date', 'solvedate', 'takeintoaccount_delay_stat'],
            [
                [
                    'OR' => [
                        ['NOT' => [$table . '.status' => $done]],
                        [$table . '.solvedate' => ['>=', $prev_month]],
                        [$table . '.date' => ['>=', $since]],
                    ],
                ],
            ]
        );

        $stats = [
            'open'            => 0,
            'open_requests'   => 0,
            'open_incidents'  => 0,
            'open_taken'      => 0,
            'waiting'         => 0,
            'solved_month'    => 0,
            'solved_previous' => 0,
            'delay'           => null,
        ];
        $delay_sum   = 0;
        $delay_count = 0;

        foreach ($DB->request($criteria) as $row) {
            $status = (int) $row['status'];
            if (in_array($status, $done, true)) {
                $solved = (string) ($row['solvedate'] ?? '');
                if ($solved >= $this_month) {
                    $stats['solved_month']++;
                } elseif ($solved >= $prev_month) {
                    $stats['solved_previous']++;
                }
            } else {
                $stats['open']++;
                if ((int) $row['type'] === Ticket::DEMAND_TYPE) {
                    $stats['open_requests']++;
                } else {
                    $stats['open_incidents']++;
                }
                if (PluginCustombrandingTicketprogress::isTaken($status, (int) ($row['takeintoaccount_delay_stat'] ?? 0))) {
                    $stats['open_taken']++;
                }
                if ($status === CommonITILObject::WAITING) {
                    $stats['waiting']++;
                }
            }

            $delay = (int) ($row['takeintoaccount_delay_stat'] ?? 0);
            if ($delay > 0 && (string) $row['date'] >= $since) {
                $delay_sum += $delay;
                $delay_count++;
            }
        }
        if ($delay_count > 0) {
            $stats['delay'] = (int) round($delay_sum / $delay_count);
        }
        return $stats;
    }

    // ---------------------------------------------------------------------------------------
    // Accueil
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « display_central » : tableau de bord de l'accueil du self-service.
     * GLPI appelle ce hook dans un <table class="central"> : une ligne et une cellule l'entourent.
     *
     * @return void
     */
    public static function showHome(): void
    {
        if (!self::isActive() || self::isClientAdmin()) {
            return; // Accueil d'un admin client : voir renderCentralHome().
        }
        $html = self::renderHome(self::getTickets(), self::getStats());
        echo '<tr><td class="cb-portal-cell">' . $html . '</td></tr>';
    }

    /**
     * Accueil d'un admin client : le même tableau de bord que sur l'interface simplifiée, à la
     * place des onglets « Vue personnelle », « Vue globale »… (/front/central.php).
     *
     * @return string page complète
     */
    public static function renderCentralHome(): string
    {
        $html = self::renderHome(self::getTickets(), self::getStats());

        ob_start();
        Html::header(__('Home'), '', 'home');
        echo $html;
        Html::footer();
        return (string) ob_get_clean();
    }

    /**
     * Tableau de bord : indicateurs, équipements, puis tableau des tickets.
     *
     * @param array $tickets
     * @param array $stats
     *
     * @return string
     */
    private static function renderHome(array $tickets, array $stats): string
    {
        $done     = self::getDoneStatuses();
        $counts   = ['open' => 0, 'waiting' => 0, 'done' => 0];
        $statuses = [];
        $rows     = [];

        foreach ($tickets as $ticket) {
            $status = (int) $ticket['status'];
            if (in_array($status, $done, true)) {
                $groups = ['done'];
            } elseif ($status === CommonITILObject::WAITING) {
                $groups = ['open', 'waiting'];
            } else {
                $groups = ['open'];
            }
            foreach ($groups as $group) {
                $counts[$group]++;
            }

            $statuses[$status] = (string) Ticket::getStatus($status);

            $rows[] = self::renderRow($ticket, $groups);
        }
        ksort($statuses);

        $html  = '<section class="cb-portal" data-cb-portal aria-label="' . self::e(__('Dashboard')) . '">';
        $html .= self::renderKpis($stats);
        $html .= PluginCustombrandingClientassets::render();
        $html .= self::renderTicketsCard($rows, $counts, $statuses, count($tickets));
        $html .= '</section>';
        return $html;
    }

    /**
     * Quatre indicateurs.
     *
     * @param array $stats
     *
     * @return string
     */
    private static function renderKpis(array $stats): string
    {
        // 1. Tickets en cours : répartition par type et part déjà prise en charge.
        $parts = [];
        if ($stats['open_requests'] > 0) {
            $parts[] = sprintf(_n('%d request', '%d requests', $stats['open_requests'], 'custombranding'), $stats['open_requests']);
        }
        if ($stats['open_incidents'] > 0) {
            $parts[] = sprintf(_n('%d incident', '%d incidents', $stats['open_incidents'], 'custombranding'), $stats['open_incidents']);
        }
        $open_foot = '<span>' . self::e(count($parts) > 0 ? implode(' • ', $parts) : __('Nothing in progress', 'custombranding')) . '</span>';
        if ($stats['open'] > 0) {
            $taken     = (int) round(100 * $stats['open_taken'] / $stats['open']);
            $bar_label = sprintf(__('%1$d of %2$d taken into account', 'custombranding'), $stats['open_taken'], $stats['open']);
            $open_foot .= '<span class="cb-kpi-bar" role="img" title="' . self::e($bar_label) . '" aria-label="'
                . self::e($bar_label) . '" style="--cb-progress: ' . $taken . '%;"></span>';
        }

        // 2. En attente.
        $waiting_foot = '<span>' . self::e(
            $stats['waiting'] > 0
                ? __('Your feedback may be expected', 'custombranding')
                : __('No feedback needed', 'custombranding')
        ) . '</span>';

        // 3. Résolus ce mois-ci, comparés au mois précédent.
        $delta      = $stats['solved_month'] - $stats['solved_previous'];
        $trend      = $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat');
        $trend_icon = $delta > 0 ? 'ti-trending-up' : ($delta < 0 ? 'ti-trending-down' : 'ti-minus');
        $solved_foot = '<span>' . self::e(sprintf(__('Last month: %d', 'custombranding'), $stats['solved_previous'])) . '</span>'
            . '<span class="cb-trend cb-trend--' . $trend . '"><i class="ti ' . $trend_icon . '" aria-hidden="true"></i>'
            . self::e(sprintf(__('%s vs last month', 'custombranding'), ($delta > 0 ? '+' : '') . $delta)) . '</span>';

        // 4. Délai moyen de prise en charge.
        $delay_value = $stats['delay'] !== null ? self::formatDelay($stats['delay']) : '—';
        $delay_foot  = '<span>' . self::e(
            $stats['delay'] !== null
                ? sprintf(__('Over the last %d days', 'custombranding'), self::DELAY_PERIOD_DAYS)
                : __('No data yet', 'custombranding')
        ) . '</span>';

        $html  = '<div class="cb-kpis">';
        $html .= self::renderKpi('blue', 'ti-ticket', __('Ongoing tickets'), (string) $stats['open'], $open_foot);
        $html .= self::renderKpi('amber', 'ti-clock', __('Awaiting action', 'custombranding'), (string) $stats['waiting'], $waiting_foot);
        $html .= self::renderKpi('green', 'ti-circle-check', __('Solved this month', 'custombranding'), (string) $stats['solved_month'], $solved_foot);
        $html .= self::renderKpi('violet', 'ti-stopwatch', __('Average time to take into account', 'custombranding'), $delay_value, $delay_foot);
        $html .= '</div>';
        return $html;
    }

    /**
     * Une carte d'indicateur.
     *
     * @param string $tone  Couleur de l'icône
     * @param string $icon  Icône Tabler (sans « ti »)
     * @param string $label Libellé (texte brut)
     * @param string $value Valeur (texte brut)
     * @param string $foot  Pied de carte (HTML déjà échappé)
     *
     * @return string
     */
    private static function renderKpi(string $tone, string $icon, string $label, string $value, string $foot): string
    {
        return '<div class="cb-kpi cb-kpi--' . self::e($tone) . '">'
            . '<div class="cb-kpi-head"><span class="cb-kpi-label">' . self::e($label) . '</span>'
            . '<i class="ti ' . self::e($icon) . ' cb-kpi-icon" aria-hidden="true"></i></div>'
            . '<div class="cb-kpi-value">' . self::e($value) . '</div>'
            . '<div class="cb-kpi-foot">' . $foot . '</div>'
            . '</div>';
    }

    /**
     * Carte « Tickets récents » : onglets, filtres, tableau et pagination.
     *
     * @param string[] $rows     Lignes déjà rendues
     * @param array    $counts   Nombre de tickets par onglet
     * @param array    $statuses statut => libellé
     * @param int      $total    Nombre de tickets chargés
     *
     * @return string
     */
    private static function renderTicketsCard(array $rows, array $counts, array $statuses, int $total): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $tabs = [
            'open'    => ['ti-progress', __('Ongoing tickets')],
            'waiting' => ['ti-clock', __('Pending', 'custombranding')],
            'done'    => ['ti-circle-check', __('Solved / closed tickets', 'custombranding')],
        ];

        $html  = '<div class="cb-card cb-tickets">';
        $html .= '<div class="cb-tickets-head"><h2 class="cb-title">' . self::e(__('Recent tickets', 'custombranding')) . '</h2>';
        $html .= '<a class="cb-link" href="' . self::e(rtrim((string) $CFG_GLPI['root_doc'], '/') . '/front/ticket.php') . '">'
            . self::e(__('Advanced search', 'custombranding')) . '<i class="ti ti-arrow-right" aria-hidden="true"></i></a></div>';

        $html .= '<div class="cb-tabs" role="tablist">';
        $first = true;
        foreach ($tabs as $key => $tab) {
            $html .= '<button type="button" class="cb-tab' . ($first ? ' is-active' : '') . '" role="tab" data-tab="' . $key . '"'
                . ' aria-selected="' . ($first ? 'true' : 'false') . '">'
                . '<i class="ti ' . $tab[0] . '" aria-hidden="true"></i><span>' . self::e($tab[1]) . '</span>'
                . '<span class="cb-count">' . (int) $counts[$key] . '</span></button>';
            $first = false;
        }
        $html .= '</div>';

        // Filtres
        $html .= '<div class="cb-filters">';
        $html .= '<label class="cb-filter-search"><i class="ti ti-filter" aria-hidden="true"></i>'
            . '<span class="visually-hidden">' . self::e(__('Filter by title or number', 'custombranding')) . '</span>'
            . '<input type="search" class="form-control" data-filter="text" autocomplete="off" placeholder="'
            . self::e(__('Filter by title, number…', 'custombranding')) . '"></label>';

        $html .= self::renderSelect('status', 'ti-arrows-sort', __('Status'), __('All statuses', 'custombranding'), $statuses);
        $html .= self::renderSelect('period', 'ti-calendar', __('Opening date'), __('All dates', 'custombranding'), [
            '7'   => __('Last 7 days', 'custombranding'),
            '30'  => __('Last 30 days', 'custombranding'),
            '90'  => __('Last 3 months', 'custombranding'),
            '365' => __('Last 12 months', 'custombranding'),
        ]);
        $html .= '<button type="button" class="cb-reset" data-filter-reset hidden><i class="ti ti-x" aria-hidden="true"></i>'
            . self::e(__('Reset', 'custombranding')) . '</button>';
        $html .= '</div>';

        // Tableau
        $columns = [
            'id'        => PluginCustombrandingTicketref::isReady() ? __('Reference', 'custombranding') : __('ID'),
            'title'     => __('Title'),
            'type'      => _n('Type', 'Types', 1),
            'created'   => __('Opening date'),
            'requester' => _n('Requester', 'Requesters', 1),
            'priority'  => __('Priority'),
            'modified'  => __('Last update'),
            'status'    => __('Status'),
        ];
        $html .= '<div class="cb-table-wrap"><table class="cb-table"><thead><tr>';
        foreach ($columns as $key => $label) {
            $sorted = $key === 'modified';
            $html .= '<th scope="col"' . ($sorted ? ' aria-sort="descending"' : '') . '>'
                . '<button type="button" class="cb-sort" data-sort="' . $key . '">' . self::e($label)
                . '<i class="ti ti-chevron-down" aria-hidden="true"></i></button></th>';
        }
        $html .= '</tr></thead><tbody>' . implode('', $rows) . '</tbody></table></div>';

        $html .= '<div class="cb-empty" hidden><i class="ti ti-mood-empty" aria-hidden="true"></i><p data-empty-text></p></div>';

        // Pagination
        $html .= '<div class="cb-pager">';
        $html .= '<label class="cb-per-page">' . self::e(__('Show', 'custombranding'))
            . ' <select class="form-select form-select-sm" data-per-page>'
            . '<option value="10" selected>10</option><option value="25">25</option><option value="50">50</option>'
            . '</select> ' . self::e(__('per page', 'custombranding')) . '</label>';
        $html .= '<span class="cb-pager-info" data-pager-info aria-live="polite"></span>';
        if ($total >= self::MAX_TICKETS) {
            $html .= PluginCustombrandingToolbox::hint(sprintf(
                __('Only the %d most recently updated tickets are shown here. Use the advanced search to find older ones.', 'custombranding'),
                self::MAX_TICKETS
            ));
        }
        $html .= '<nav class="cb-pages" data-pages aria-label="' . self::e(__('Pagination', 'custombranding')) . '"></nav>';
        $html .= '</div>';

        $html .= '</div>';
        return $html;
    }

    /**
     * Liste déroulante de filtre.
     *
     * @param string $key
     * @param string $icon
     * @param string $label
     * @param string $all     Libellé de l'option « tout »
     * @param array  $options valeur => libellé
     *
     * @return string
     */
    private static function renderSelect(string $key, string $icon, string $label, string $all, array $options): string
    {
        $html = '<label class="cb-filter-select"><i class="ti ' . $icon . '" aria-hidden="true"></i>'
            . '<span class="visually-hidden">' . self::e($label) . '</span>'
            . '<select class="form-select" data-filter="' . $key . '"><option value="">' . self::e($all) . '</option>';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . self::e((string) $value) . '">' . self::e((string) $text) . '</option>';
        }
        return $html . '</select></label>';
    }

    /**
     * Une ligne du tableau. Les attributs « data-* » servent au filtre, au tri et aux onglets.
     *
     * @param array    $ticket
     * @param string[] $groups Onglets où la ligne apparaît
     *
     * @return string
     */
    private static function renderRow(array $ticket, array $groups): string
    {
        $id        = (int) $ticket['id'];
        $number    = (int) ($ticket['ref_number'] ?? 0);
        $reference = (string) ($ticket['reference'] ?? '');
        $status    = (int) $ticket['status'];
        $priority  = (int) $ticket['priority'];
        $type      = (int) $ticket['type'];
        $requester = (string) $ticket['requester'];
        $title     = (string) $ticket['name'];
        if (trim($title) === '') {
            $title = trim(sprintf(__('Ticket %s', 'custombranding'), $reference));
        }
        $type_name     = (string) Ticket::getTicketTypeName($type);
        $priority_name = (string) Ticket::getPriorityName($priority);
        $status_name   = (string) Ticket::getStatus($status);
        $created       = strtotime((string) $ticket['date']);
        $modified      = strtotime((string) $ticket['date_mod']);
        $url           = Ticket::getFormURLWithID($id);

        $text = self::fold(implode(' ', [$reference, $number, $title, $type_name, $requester, $status_name]));

        return '<tr data-groups="' . self::e(implode(' ', $groups)) . '"'
            . ' data-id="' . $number . '"'
            . ' data-title="' . self::e(self::fold($title)) . '"'
            . ' data-type="' . self::e(self::fold($type_name)) . '"'
            . ' data-requester="' . self::e(self::fold($requester)) . '"'
            . ' data-priority="' . $priority . '"'
            . ' data-status="' . $status . '"'
            . ' data-created="' . ($created !== false ? $created : 0) . '"'
            . ' data-modified="' . ($modified !== false ? $modified : 0) . '"'
            . ' data-text="' . self::e($text) . '"'
            . ' data-href="' . self::e($url) . '">'
            . '<td class="cb-col-id">' . self::e($reference) . '</td>'
            . '<td class="cb-col-title"><a href="' . self::e($url) . '">' . self::e($title) . '</a></td>'
            . '<td class="cb-col-type">' . self::e($type_name) . '</td>'
            . '<td class="cb-col-date">' . self::e(self::formatDate((string) $ticket['date'])) . '</td>'
            . '<td class="cb-col-requester">' . ($requester !== '' ? self::e($requester) : '<span class="cb-muted">—</span>') . '</td>'
            . '<td><span class="cb-priority cb-priority--' . self::getPriorityTone($priority) . '">' . self::e($priority_name) . '</span></td>'
            . '<td class="cb-col-date">' . self::e(self::formatDate((string) $ticket['date_mod'])) . '</td>'
            . '<td><span class="cb-status cb-status--' . self::getStatusTone($status) . '">'
            . ($status === CommonITILObject::SOLVED || $status === CommonITILObject::CLOSED ? '<i class="ti ti-check" aria-hidden="true"></i>' : '<span class="cb-dot" aria-hidden="true"></span>')
            . self::e($status_name) . '</span></td>'
            . '</tr>';
    }

    /**
     * Couleur d'un statut.
     *
     * @param int $status
     *
     * @return string
     */
    private static function getStatusTone(int $status): string
    {
        switch ($status) {
            case CommonITILObject::INCOMING:
                return 'new';
            case CommonITILObject::WAITING:
                return 'waiting';
            case CommonITILObject::SOLVED:
                return 'solved';
            case CommonITILObject::CLOSED:
                return 'closed';
            default:
                return 'progress';
        }
    }

    /**
     * Couleur d'une priorité (1 très basse … 6 majeure).
     *
     * @param int $priority
     *
     * @return string
     */
    private static function getPriorityTone(int $priority): string
    {
        if ($priority >= 4) {
            return 'high';
        }
        return $priority === 3 ? 'medium' : 'low';
    }

    /**
     * Date et heure lisibles dans la langue de l'utilisateur (« 15 déc. 2026, 10:17 »).
     *
     * @param string $datetime
     *
     * @return string
     */
    private static function formatDate(string $datetime): string
    {
        if ($datetime === '') {
            return '';
        }
        $timestamp = strtotime($datetime);
        if ($timestamp === false) {
            return '';
        }
        if (class_exists('IntlDateFormatter')) {
            $formatter = new IntlDateFormatter(
                (string) ($_SESSION['glpilanguage'] ?? 'en_GB'),
                IntlDateFormatter::MEDIUM,
                IntlDateFormatter::SHORT,
                null,
                null,
                'd MMM y, HH:mm'
            );
            $text = $formatter->format($timestamp);
            if (is_string($text)) {
                return $text;
            }
        }
        return (string) Html::convDateTime($datetime);
    }

    /**
     * Durée lisible (« 45 min », « 2 h 15 », « 3 j 4 h »).
     *
     * @param int $seconds
     *
     * @return string
     */
    private static function formatDelay(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        if ($minutes < 60) {
            return sprintf(__('%d min', 'custombranding'), max(1, $minutes));
        }
        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;
        if ($hours < 24) {
            return $rest >= 5
                ? sprintf(__('%1$d h %2$02d', 'custombranding'), $hours, $rest)
                : sprintf(__('%d h', 'custombranding'), $hours);
        }
        $days  = intdiv($hours, 24);
        $hours = $hours % 24;
        return $hours > 0
            ? sprintf(__('%1$d d %2$d h', 'custombranding'), $days, $hours)
            : sprintf(_n('%d day', '%d days', $days, 'custombranding'), $days);
    }

    // ---------------------------------------------------------------------------------------
    // Script
    // ---------------------------------------------------------------------------------------

    /**
     * Textes et données du script.
     *
     * @return array<string, mixed>
     */
    public static function getScriptData(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $root    = rtrim((string) $CFG_GLPI['root_doc'], '/');
        $waiting = PluginCustombrandingBell::getWaiting();
        return [
            'rootUrl'     => $root,
            'homeUrl'     => $root . (self::isClientAdmin() ? '/front/central.php' : '/Helpdesk'),
            'searchParam' => self::SEARCH_PARAM,
            // Cloche : tickets en attente, et parmi eux ceux que l'utilisateur n'a pas encore vus.
            'waiting'     => count($waiting),
            'unread'      => count(PluginCustombrandingBellread::getUnread($waiting)),
            'readUrl'     => PluginCustombrandingBellread::isReady() ? PluginCustombrandingToolbox::getFrontUrl('bell.php') : '',
            'newTicket'   => self::getNewTicketLinks(),
            // Formulaires affichés sous un autre nom : le titre de leur page doit être le même.
            'renamed'     => array_values(array_filter(self::getTileLinks(), static function (array $link): bool {
                return $link['renamed'];
            })),
            'texts'       => [
                'search'        => __('Search a ticket by title or number…', 'custombranding'),
                'searchLabel'   => __('Search a ticket', 'custombranding'),
                'newTicket'     => __('New ticket', 'custombranding'),
                'notifications' => __('Pending tickets', 'custombranding'),
                /* TRANS: %d est le nombre de tickets en attente */
                'waitingCount'  => __('%d pending ticket(s)', 'custombranding'),
                'noWaiting'     => __('No pending ticket', 'custombranding'),
                /* TRANS: %1$s premier, %2$s dernier, %3$s total */
                'pagerInfo'     => __('Showing %1$s to %2$s of %3$s tickets', 'custombranding'),
                'previous'      => __('Previous page', 'custombranding'),
                'next'          => __('Next page', 'custombranding'),
                'page'          => __('Page %s', 'custombranding'),
                'emptyOpen'     => __('No ongoing ticket.', 'custombranding'),
                'emptyWaiting'  => __('No pending ticket.', 'custombranding'),
                'emptyDone'     => __('No solved or closed ticket.', 'custombranding'),
                'emptyFiltered' => __('No ticket matches these filters.', 'custombranding'),
            ],
        ];
    }

    /**
     * Envoie le script au navigateur (front/portal.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        if (!self::isActive() || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : portail self-service inactif. */' . "\n";
        } else {
            $data = json_encode(
                self::getScriptData(),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $js = 'window.customBrandingPortal = ' . ($data !== false ? $data : '{}') . ";\n" . $source;
        }

        $etag = '"' . md5($js) . '"';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique : le nombre de tickets en attente reste à jour.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'private, no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $js;
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function e($value): string
    {
        return PluginCustombrandingToolbox::e($value);
    }
}
