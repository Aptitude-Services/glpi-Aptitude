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
 * « Un client à la fois » (GLPI 12, plugin formule) : un ingénieur responsable de plusieurs clients
 * choisit chez lequel il va, puis tout son écran ne concerne que celui-là. Réglage par profil :
 * PluginCustombrandingTeamprofiles. Ses clients : PluginCustombrandingClientlist.
 *
 * Être chez un client, c'est avoir son entité pour entité active de GLPI, et ne pas pouvoir en
 * changer autrement que par la page de choix : listes, fiches, compteurs, recherche, planning et
 * cloche suivent, et GLPI refuse d'écrire sur le ticket d'un autre client.
 *
 *  - sans client choisi (après la connexion, un changement de profil), toute page renvoie à la
 *    page de choix ; un ingénieur qui n'a qu'un client y entre directement ;
 *  - GLPI change parfois d'entité tout seul (lien d'un courriel, « force_entity » dans une adresse,
 *    sélecteur d'entités) : l'entité du client choisi est remise avant la page ;
 *  - la fiche d'un autre de ses clients ne s'ouvre pas : une page propose d'aller chez lui ;
 *  - la session est commune à tous les onglets du navigateur. Chaque page dit donc au serveur de
 *    quel client elle est (public/js/clientspace.js) : si l'ingénieur est passé chez un autre
 *    client dans un autre onglet, plus rien ne part de l'ancien.
 *
 * L'API n'est pas concernée.
 */
class PluginCustombrandingClientspace
{
    public const META_NAME = 'custombranding-client';

    /** Client de la page qui envoie une requête : en-tête d'un script, champ d'un formulaire. */
    private const MARKER_HEADER = 'X-Custombranding-Client';
    private const MARKER_FIELD  = '_custombranding_client';

    private const SESSION_KEY = 'custombranding_client';

    /** Ouvert sans client choisi : ce qui n'affiche rien d'un client, ou permet de partir. */
    private const FREE_ROUTES = '#^/(?:index\.php)?$'
        . '|^/front/(?:css|locale|cron|login|logout|updatepassword|initpassword|lostpassword|pluginimage\.send)\.php$'
        . '|^/(?:MFA|Altcha)(?:/|$)|^/Session/ChangeProfile$'
        . '|^/(?:api|apirest|apixmlrpc|caldav|status)\.php(?:/|$)'
        . '|^/plugins/[^/]+/front/(?:.+/)?[^/]+\.(?:js|css)\.php$'
        . '|^/plugins/custombranding/front/(?:asset|clientspace)\.php$#';

    // ---------------------------------------------------------------------------------------
    // Client choisi
    // ---------------------------------------------------------------------------------------

    /**
     * @return bool l'utilisateur connecté travaille chez un client à la fois
     */
    public static function isActive(): bool
    {
        return Session::getLoginUserID() !== false
            && PluginCustombrandingTeamprofiles::hasOneClientAtATime()
            && PluginCustombrandingTeamcontracts::isAvailable();
    }

    /**
     * Client chez qui se trouve l'utilisateur.
     *
     * @return array{id: int, recursive: bool, name: string, letter: string, at: int, user: int, profile: int}|null
     */
    public static function getCurrent(): ?array
    {
        $current = $_SESSION[self::SESSION_KEY] ?? null;
        return is_array($current)
            && self::isActive()
            && $current['user'] === (int) Session::getLoginUserID()
            && $current['profile'] === (int) $_SESSION['glpiactiveprofile']['id']
                ? $current
                : null;
    }

    /**
     * Entre chez un client.
     *
     * @param int $id entité, parmi les clients de l'utilisateur
     *
     * @return bool
     */
    public static function enter(int $id): bool
    {
        $client = self::isActive() ? (PluginCustombrandingClientlist::getAll()[$id] ?? null) : null;
        if ($client === null) {
            return false;
        }

        $previous = $_SESSION[self::SESSION_KEY] ?? null;
        unset($client['contracts']);
        $_SESSION[self::SESSION_KEY] = $client + [
            // Permet à un onglet de savoir si un autre est passé chez un client après lui.
            'at'      => (int) round(microtime(true) * 1000),
            'user'    => (int) Session::getLoginUserID(),
            'profile' => (int) $_SESSION['glpiactiveprofile']['id'],
        ];
        if (!Session::changeActiveEntities($id, $client['recursive'])) {
            $_SESSION[self::SESSION_KEY] = $previous;
            return false;
        }

        if (($previous['id'] ?? null) !== $id) {
            // Critères des listes et fiches « précédente / suivante » : ceux de l'autre client.
            Search::resetSaveSearch();
            $_SESSION['glpilistitems'] = [];
        }
        return true;
    }

    /**
     * Hook « change_profile » : le client se choisit de nouveau.
     *
     * @return void
     */
    public static function forget(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * Hook « change_entity » : l'en-tête nomme le client, sans ses entités parentes.
     *
     * @return void
     */
    public static function nameEntity(): void
    {
        $current = self::getCurrent();
        if ($current !== null && (int) ($_SESSION['glpiactive_entity'] ?? -1) === $current['id']) {
            $_SESSION['glpiactive_entity_name']      = $current['name'];
            $_SESSION['glpiactive_entity_shortname'] = $current['name'];
        }
    }

    // ---------------------------------------------------------------------------------------
    // Avant chaque page
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « post_init » : écoute la page demandée. L'événement « kernel.controller » vient après
     * les changements d'entité et de profil demandés par l'adresse, et après le pare-feu de GLPI.
     *
     * @return void
     */
    public static function postInit(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        if (PHP_SAPI !== 'cli' && is_object($kernel) && Session::getLoginUserID() !== false) {
            // Après PluginCustombrandingTeamprofiles : les droits de la session sont à jour.
            $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.controller', [self::class, 'onController'], -20);
        }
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
        $marker  = self::takeMarker($request);
        if (!self::isActive() || self::isFree($request)) {
            return;
        }

        $current = self::getCurrent();
        if ($current !== null && !self::keepEntity($current)) {
            // Habilitation retirée depuis : à choisir de nouveau.
            self::forget();
            $current = null;
        }

        if ($marker !== null && $marker !== ($current['id'] ?? null)) {
            self::refuseOldTab($event, $marker, $current);
        } elseif ($current === null) {
            self::askClient($event);
        } elseif (PluginCustombrandingToolbox::normalizePath($request->getPathInfo()) === '/Session/ChangeEntity') {
            self::respond($event, static function () use ($request) {
                return $request->isXmlHttpRequest()
                    ? new \Symfony\Component\HttpFoundation\Response('', 403)
                    : new \Symfony\Component\HttpFoundation\RedirectResponse(self::getChoiceUrl());
            });
        } elseif (self::isNavigation($request)) {
            $other = self::findOtherClient($request, $current['id']);
            if ($other !== null) {
                self::respond($event, static function () use ($other, $current, $request) {
                    return new \Symfony\Component\HttpFoundation\Response(
                        PluginCustombrandingClientchoice::renderOtherClient($other, $current, self::getTarget($request))
                    );
                });
            }
        }
    }

    /**
     * Remet l'entité du client choisi si GLPI en a changé.
     *
     * @param array $current voir getCurrent()
     *
     * @return bool
     */
    private static function keepEntity(array $current): bool
    {
        if (
            (int) ($_SESSION['glpiactive_entity'] ?? -1) === $current['id']
            && (bool) ($_SESSION['glpiactive_entity_recursive'] ?? false) === $current['recursive']
            && empty($_SESSION['glpientity_fullstructure'])
        ) {
            return true;
        }
        return Session::changeActiveEntities($current['id'], $current['recursive']);
    }

    /**
     * Aucun client choisi : page de choix, ou client unique.
     *
     * @param \Symfony\Component\HttpKernel\Event\ControllerEvent $event
     *
     * @return void
     */
    private static function askClient($event): void
    {
        $request = $event->getRequest();
        if (!self::isNavigation($request)) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }

        // Lien d'un courriel, ouvert juste après la connexion : GLPI le change en adresse de fiche.
        $url      = null;
        $redirect = $request->query->get('redirect');
        if ($request->getPathInfo() === '/front/central.php' && is_string($redirect) && $redirect !== '') {
            $url = Toolbox::computeRedirect($redirect);
        }

        if ($url === null) {
            $clients = PluginCustombrandingClientlist::getAll();
            if (count($clients) === 1 && self::enter((int) key($clients))) {
                $url = self::getTarget($request);
            }
        }

        $other = $url === null ? self::findOtherClient($request, null) : null;
        self::respond($event, static function () use ($url, $other, $request) {
            return $other !== null
                ? new \Symfony\Component\HttpFoundation\Response(
                    PluginCustombrandingClientchoice::renderOtherClient($other, null, self::getTarget($request))
                )
                : new \Symfony\Component\HttpFoundation\RedirectResponse($url ?? self::getChoiceUrl());
        });
    }

    /**
     * Requête d'un onglet resté chez un autre client : rien n'est exécuté.
     *
     * @param \Symfony\Component\HttpKernel\Event\ControllerEvent $event
     * @param int                                                 $marker  client de l'onglet
     * @param array|null                                          $current client choisi depuis
     *
     * @return void
     */
    private static function refuseOldTab($event, int $marker, ?array $current): void
    {
        $request   = $event->getRequest();
        $is_script = $request->headers->has(self::MARKER_HEADER);
        self::respond($event, static function () use ($is_script, $marker, $current) {
            return $is_script
                ? new \Symfony\Component\HttpFoundation\JsonResponse(
                    ['client' => self::describe($current)],
                    409,
                    [self::MARKER_HEADER => (string) ($current['id'] ?? '')]
                )
                : new \Symfony\Component\HttpFoundation\Response(
                    PluginCustombrandingClientchoice::renderOldTab($marker, $current),
                    409
                );
        });
    }

    /**
     * @param \Symfony\Component\HttpKernel\Event\ControllerEvent $event
     * @param callable                                            $controller
     *
     * @return void
     */
    private static function respond($event, callable $controller): void
    {
        $event->setController($controller);
    }

    /**
     * Client de l'onglet qui envoie la requête. Le champ est retiré de ce que reçoit la page.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return int|null null si la requête ne le dit pas
     */
    private static function takeMarker($request): ?int
    {
        $marker = $request->headers->get(self::MARKER_HEADER) ?? ($_POST[self::MARKER_FIELD] ?? null);
        $request->request->remove(self::MARKER_FIELD);
        unset($_POST[self::MARKER_FIELD], $_REQUEST[self::MARKER_FIELD]);

        return is_string($marker) && ctype_digit($marker) ? (int) $marker : null;
    }

    /**
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return bool
     */
    private static function isFree($request): bool
    {
        $path = $request->getPathInfo();
        return preg_match(self::FREE_ROUTES, $path) === 1
            // « Arrêter de simuler cet utilisateur ».
            || ($path === '/front/user.form.php' && $request->isMethod('POST') && $request->request->has('impersonate'));
    }

    /**
     * Page ouverte par l'utilisateur, et non demandée par un script.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return bool
     */
    private static function isNavigation($request): bool
    {
        return $request->isMethod('GET')
            && !$request->isXmlHttpRequest()
            && !$request->headers->has(self::MARKER_HEADER)
            && strpos($request->getPathInfo(), '/ajax/') === false
            // Absent sans HTTPS ; « iframe » : fenêtre d'une page.
            && in_array($request->headers->get('Sec-Fetch-Dest', 'document'), ['document', 'iframe'], true);
    }

    /**
     * Fiche demandée qui appartient à un autre client de l'utilisateur.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     * @param int|null                                  $current_id client choisi
     *
     * @return array{client: array, item: CommonDBTM}|null
     */
    private static function findOtherClient($request, ?int $current_id): ?array
    {
        $path = PluginCustombrandingToolbox::normalizePath($request->getPathInfo());
        $id   = $request->query->get('id');
        if (!is_string($id) || !ctype_digit($id) || (int) $id <= 0 || substr($path, -9) !== '.form.php') {
            return null;
        }

        $item = getItemForItemtype((string) \Glpi\Toolbox\URL::extractItemtypeFromUrlPath($path));
        if (!$item instanceof CommonDBTM || $item instanceof Entity || !$item->isEntityAssign() || !$item->getFromDB((int) $id)) {
            return null;
        }
        if ($current_id !== null && Session::haveAccessToEntity($item->getEntityID(), $item->isRecursive())) {
            return null;
        }

        // Rien n'est dit de ce qu'il ne verra pas non plus chez ce client : GLPI refuse la page.
        $client = PluginCustombrandingClientlist::findFor((int) $item->getEntityID());
        if (
            $client === null
            || $client['id'] === $current_id
            || ($item instanceof Ticket && !PluginCustombrandingClientlist::seesTicket((int) $id))
        ) {
            return null;
        }
        return ['client' => $client, 'item' => $item];
    }

    // ---------------------------------------------------------------------------------------
    // Page en cours
    // ---------------------------------------------------------------------------------------

    /**
     * Balise lue par public/js/clientspace.js et par public/css/clientspace.css, vide
     * hors de chez un client et sur la page de choix, qui n'est à aucun d'eux.
     *
     * @return array<int, array{tag: string, properties: array<string, string>}>
     */
    public static function headerTags(): array
    {
        $path    = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $current = PluginCustombrandingFormulabadge::isPageRequest() && $path !== self::getChoiceUrl()
            ? self::getCurrent()
            : null;
        if ($current === null) {
            return [];
        }

        $name = $current['name'];
        $json = json_encode([
            'client' => self::describe($current),
            'user'   => $current['user'],
            'url'    => self::getChoiceUrl(),
            'home'   => self::getHomeUrl(),
            'header' => self::MARKER_HEADER,
            'field'  => self::MARKER_FIELD,
            'texts'  => [
                'change'   => __('Change client', 'custombranding'),
                'search'   => sprintf(__('Search at %s', 'custombranding'), $name),
                'reply'    => sprintf(__('Reply to %s', 'custombranding'), $name),
                'solution' => sprintf(__('Solution for %s', 'custombranding'), $name),
                'internal' => sprintf(__('Internal note, %s will not see it', 'custombranding'), $name),
                'send'     => sprintf(__('Send to %s', 'custombranding'), $name),
            ] + PluginCustombrandingClientchoice::oldTabTexts($name),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            return [];
        }
        $properties = ['name' => self::META_NAME, 'content' => $json];
        if (PluginCustombrandingEntitylogo::getOwner($current['id']) === $current['id']) {
            // Le logo du menu est le sien, et non celui d'une entité parente : il suffit à le nommer.
            $properties['data-logo'] = '1';
        }
        return [['tag' => 'meta', 'properties' => $properties]];
    }

    /**
     * Hook « pre_item_form » : contrat d'un ticket, en tête de ses champs. GLPI ne le montre qu'à la
     * création, puis dans un onglet.
     *
     * @param mixed $params ['item' => objet affiché, 'options' => options du formulaire]
     *
     * @return void
     */
    public static function preItemForm($params): void
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        if (!$item instanceof Ticket || $item->isNewItem() || self::getCurrent() === null) {
            return;
        }
        $id    = (int) $item->getID();
        $names = PluginCustombrandingClientlist::getTicketContracts([$id])[$id] ?? '';
        if ($names !== '') {
            echo \Glpi\Application\View\TemplateRenderer::getInstance()->renderFromStringTemplate(
                "{% import 'components/form/fields_macros.html.twig' as fields %}"
                . "{{ fields.htmlField('', names|e, label, {is_horizontal: true, full_width: true, add_field_class: 'd-flex align-items-center text-break'}) }}",
                ['names' => $names, 'label' => Contract::getTypeName(1)]
            );
        }
    }

    /**
     * @param array|null $current voir getCurrent()
     *
     * @return array{id: int, name: string, letter: string, at: int}|null
     */
    public static function describe(?array $current): ?array
    {
        return $current === null ? null : array_intersect_key($current, array_flip(['id', 'name', 'letter', 'at']));
    }

    /**
     * @return string page de choix du client
     */
    public static function getChoiceUrl(): string
    {
        return PluginCustombrandingToolbox::getFrontUrl('clientspace.php');
    }

    /**
     * @return string accueil du client
     */
    public static function getHomeUrl(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/front/central.php';
    }

    /**
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return string adresse demandée, sans l'entité ni le profil qu'elle imposait
     */
    private static function getTarget($request): string
    {
        $params = $request->query->all();
        unset($params['force_entity'], $params['force_profile']);
        $url = $request->getBaseUrl() . $request->getPathInfo();
        return $params === [] ? $url : $url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param mixed $url adresse reçue d'un formulaire
     *
     * @return string page de GLPI à ouvrir : celle-ci, ou l'accueil si elle mène ailleurs
     */
    public static function getSafeTarget($url): string
    {
        return is_string($url) && \Glpi\Toolbox\URL::isGLPIRelativeUrl($url) ? $url : self::getHomeUrl();
    }
}
