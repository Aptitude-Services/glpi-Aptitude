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
 * Pages d'un compte client (espace client, GLPI 12, interface standard).
 *
 * L'admin d'une entité cliente garde le profil « Admin », mais :
 *  - les menus « Configuration » et « Entités » lui sont retirés, avec les pages
 *    d'administration qui parlent d'entités ou d'autres comptes (règles, inventaire) ; leurs
 *    adresses sont refusées (erreur 403) ;
 *  - « Profils » n'est ouvert qu'à l'admin d'une entité, pour les profils de son entité
 *    (PluginCustombrandingEntityprofiles) ;
 *  - les types de matériel masqués pour son entité quittent le menu « Parc », et leurs pages sont
 *    refusées (PluginCustombrandingClienttypes) ;
 *  - « Nouveau ticket » ouvre les mêmes formulaires que pour un utilisateur, d'où qu'il parte
 *    (PluginCustombrandingPortal::getNewTicketUrl()) ;
 *  - son accueil est celui du portail (PluginCustombrandingPortal), si l'option est active.
 *
 * GLPI trouve la page demandée avant l'événement « kernel.controller » : c'est là que le plugin
 * la refuse ou la remplace, comme le pare-feu de GLPI (FirewallStrategyListener).
 */
class PluginCustombrandingClientpages
{
    /** Entrées du menu retirées (clés de Html::getMenuInfos()) ; « null » : le secteur entier. */
    private const HIDDEN_MENU = [
        'config'     => null,
        'admin'      => ['entity', 'rule', 'profile', 'glpi\\inventory\\inventory', 'queuednotification', 'glpi\\system\\log\\logviewer'],
        'management' => ['contracttype'],
        'helpdesk'   => ['create_ticket'],
    ];

    /** Pages refusées, d'après leur nom sans « .form.php » ni « .php ». */
    private const CLOSED_PAGES = '#^(?:'
        . 'entity|profile|rule\w*(?:\.\w+)?|rulesengine\.test|transfer(?:\.action)?'
        . '|config|setup\.(?:auth|notification)|auth\.\w+|auth(?:ldap|mail)\w*|ldap(?:\.\w+)*|snmpcredential'
        . '|crontask|logs|logviewer|marketplace(?:\.\w+)?|plugin|oauthclient|link|link_itemtype'
        . '|(?:queued)?notification(?:s|\w*|\.tags)|(?:queued)?webhook|mailcollector|fieldunicity|defaultfilter'
        . '|sl[am]|slalevel\w*|ola|olalevel\w*|calendarsegment|calendar_holiday'
        . '|dropdown|dropdown\.common|dropdowntranslation|dictionnary|devices|dropdowndefinition|assetdefinition'
        . '|contractcost|contract_supplier'
        . '|itiltemplatefield|(?:ticket|change|problem)template\w*'
        . '|inventory\.conf|refusedequipment'
        . ')$#';

    /** Autres adresses refusées. */
    private const CLOSED_ROUTES = '#^/(?:Config|Inventory|AuthLDAP)(?:/|$)'
        . '|^/(?:front|ajax)/(?:asset|dropdown)/(?:assetdefinition|customfield|dropdowndefinition|ruledictionary)'
        . '|^/ajax/(?:entitytreesons|rule\w*|transfers|webhook|mailcollector|marketplace|logviewer|notificationmailingsettings)\.php$#';

    /** Intitulés au sens de GLPI (CommonDropdown) qui ne sont pas de la configuration. */
    private const OPEN_DROPDOWNS = ['TicketRecurrent', 'RecurrentChange', 'SoftwareLicense', 'Budget', 'Group'];

    /**
     * @return bool compte client sur l'interface standard (l'admin d'une entité)
     */
    public static function isActive(): bool
    {
        return PluginCustombrandingToolbox::isGlpi12OrLater()
            && Session::getLoginUserID() !== false
            && Session::getCurrentInterface() === 'central'
            && PluginCustombrandingClientaccount::isClient();
    }

    /**
     * Hook « post_init » : écoute la page demandée.
     *
     * @return void
     */
    public static function register(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        if (PHP_SAPI === 'cli' || !is_object($kernel) || !self::isActive()) {
            return;
        }
        $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.controller', [self::class, 'onController'], -10);
    }

    /**
     * @param \Symfony\Component\HttpKernel\Event\ControllerEvent $event
     *
     * @return void
     */
    public static function onController($event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $path    = PluginCustombrandingToolbox::normalizePath($request->getPathInfo());
        $input   = array_merge($request->query->all(), $request->request->all());

        if (self::isClosed($path, $input, $request->getMethod(), $request->attributes->get('class'))) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
        PluginCustombrandingEntityprofiles::open($path, $request->query->all(), $request->request->all());

        // Fenêtre « + » : GLPI ouvrirait ensuite la fiche créée, fermée à ce compte. Sans la
        // préférence « Aller à l'élément créé », il revient au formulaire, avec la confirmation.
        $class = $request->attributes->get('class');
        if (
            $request->isMethod('POST')
            && isset($input['add'])
            && !empty($input['_in_modal'])
            && is_string($class)
            && self::isClosedType($class)
        ) {
            $native = $event->getController();
            $event->setController(static function () use ($native, $request) {
                $preference                  = $_SESSION['glpibackcreated'] ?? null;
                $_SESSION['glpibackcreated'] = 0;
                try {
                    return $native($request);
                } finally {
                    $_SESSION['glpibackcreated'] = $preference;
                }
            });
            return;
        }

        if ($path === '/front/ticket.form.php' && self::opensNewTicket($request->getMethod(), $input)) {
            $url = PluginCustombrandingPortal::getNewTicketUrl();
            if ($url !== null) {
                $event->setController(static function () use ($url) {
                    return new \Symfony\Component\HttpFoundation\RedirectResponse($url);
                });
            }
            return;
        }

        if (
            $path === '/front/central.php'
            && !isset($input['redirect'])
            && !isset($input['embed'])
            && PluginCustombrandingPortal::isActive()
        ) {
            $native = $event->getController();
            $event->setController(static function () use ($native, $request) {
                try {
                    return new \Symfony\Component\HttpFoundation\Response(PluginCustombrandingPortal::renderCentralHome());
                } catch (\Throwable $e) {
                    // L'accueil doit toujours s'afficher : à défaut, celui de GLPI.
                    trigger_error(
                        sprintf('Custom Branding : accueil du portail non affiché : %s', $e->getMessage()),
                        E_USER_WARNING
                    );
                    return $native($request);
                }
            });
        }
    }

    /**
     * Formulaire de création d'un ticket demandé à GLPI : adresse sans ticket, ou bouton « Nouveau
     * ticket pour cet élément » de l'onglet « Tickets » d'un matériel ou d'un utilisateur, qui
     * envoie un formulaire. L'enregistrement d'un ticket (« add ») n'est pas concerné.
     *
     * @param string $method GET, POST…
     * @param array  $input  paramètres de l'adresse et du formulaire
     *
     * @return bool
     */
    private static function opensNewTicket(string $method, array $input): bool
    {
        return (int) ($input['id'] ?? 0) <= 0
            && ($method === 'GET' || (isset($input['_add_fromitem']) && !isset($input['add'])));
    }

    /**
     * Page refusée à un compte client ?
     *
     * @param string      $path   adresse sans la racine de l'application
     * @param array       $input  paramètres de l'adresse et du formulaire
     * @param string      $method GET, POST…
     * @param string|null $class  classe trouvée par GLPI pour une page générique (« /front/location.php »)
     *
     * @return bool
     */
    public static function isClosed(string $path, array $input, string $method = 'GET', ?string $class = null): bool
    {
        // Une entité, le coût ou le fournisseur d'un contrat ne sont jamais montrés, quelle que
        // soit la page qui les demande.
        $closed = array_map('strtolower', array_merge(['Entity'], PluginCustombrandingContractprivacy::CLOSED_TYPES));
        foreach (['itemtype', '_itemtype', 'item_type', 'type'] as $key) {
            if (isset($input[$key]) && is_string($input[$key]) && in_array(strtolower($input[$key]), $closed, true)) {
                return true;
            }
        }

        if (preg_match(self::CLOSED_ROUTES, $path) === 1) {
            return true;
        }

        // Onglets, listes et exports d'un type : même règle que sa page.
        $type = null;
        if ($path === '/ajax/common.tabs.php') {
            $type = $input['_itemtype'] ?? null;
        } elseif (in_array($path, ['/ajax/search.php', '/ajax/treebrowse.php'], true)) {
            $type = $input['itemtype'] ?? null;
        } elseif ($path === '/front/report.dynamic.php') {
            $type = $input['item_type'] ?? null;
        }
        if (is_string($type)) {
            return self::isClosedType($type);
        }

        if (
            preg_match('#^/front/([^/]+?)(?:\.form)?\.php$#', $path, $match) === 1
            && self::isClosedPage($match[1])
        ) {
            return true;
        }
        if ($class === null || !self::isClosedType($class)) {
            return false;
        }

        // Bouton « + » d'une liste déroulante (une fonction, un lieu…) : la fenêtre de création
        // reste permise selon les droits du profil, jamais la page elle-même.
        $creates = $method === 'POST' ? isset($input['add']) : (int) ($input['id'] ?? 0) <= 0;
        return !($creates && !empty($input['_in_modal']) && substr($path, -9) === '.form.php');
    }

    /**
     * @param string $type classe d'un objet
     *
     * @return bool type géré dans « Configuration », ou retiré du menu « Administration »
     */
    private static function isClosedType(string $type): bool
    {
        if (self::isClosedPage($type)) {
            return true;
        }
        if (!class_exists($type) || in_array($type, self::OPEN_DROPDOWNS, true)) {
            return false;
        }
        return is_a($type, CommonDropdown::class, true)
            || is_a($type, CommonDevice::class, true)
            || is_a($type, Rule::class, true)
            || is_a($type, RuleCollection::class, true);
    }

    /**
     * @param string $name page sans « .form.php » ni « .php », ou classe d'un objet
     *
     * @return bool
     */
    private static function isClosedPage(string $name): bool
    {
        $name = strtolower($name);
        if ($name === 'profile' && PluginCustombrandingEntityprofiles::canManage()) {
            return false;
        }
        return preg_match(self::CLOSED_PAGES, $name) === 1 || PluginCustombrandingClienttypes::isHidden($name);
    }

    /**
     * Hook « redefine_menus » : boutons « Gabarits » et « Kanban global », en haut des listes et des
     * fiches, retirés pour un compte client.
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
        foreach ($menu as $sector => $category) {
            if (!is_array($category) || !is_array($category['content'] ?? null)) {
                continue;
            }
            foreach ($category['content'] as $key => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                unset($entry['links']['template'], $entry['links']['summary_kanban']);
                foreach (is_array($entry['options'] ?? null) ? $entry['options'] : [] as $option => $page) {
                    if (is_array($page)) {
                        unset($entry['options'][$option]['links']['template'], $entry['options'][$option]['links']['summary_kanban']);
                    }
                }
                $menu[$sector]['content'][$key] = $entry;
            }
        }
        return $menu;
    }

    /**
     * Entrées à retirer du menu, au format de PluginCustombrandingMenu.
     *
     * @return array<string, array<string, true>> secteur => [clé d'entrée => true]
     */
    public static function getHiddenMenu(): array
    {
        if (!self::isActive()) {
            return [];
        }

        $hidden = [];
        foreach (self::HIDDEN_MENU as $sector => $entries) {
            $hidden[$sector] = array_fill_keys($entries ?? [PluginCustombrandingMenu::SECTOR], true);
        }
        if (PluginCustombrandingEntityprofiles::canManage()) {
            unset($hidden['admin']['profile']);
        }
        foreach (PluginCustombrandingClienttypes::forSession() as $type) {
            $hidden['assets'][strtolower($type)] = true;
        }
        return $hidden;
    }
}
