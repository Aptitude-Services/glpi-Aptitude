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
 * Pages de « Un client à la fois » (PluginCustombrandingClientspace) :
 *  - « Chez quel client allez-vous ? », une grande porte par client, sans le menu de GLPI ;
 *  - « Ce ticket est chez… », quand un lien mène à la fiche d'un autre client ;
 *  - « Vous travaillez maintenant chez… », réponse à un onglet resté chez un autre client. Le même
 *    message est posé par public/js/clientspace.js sur l'onglet lui-même.
 */
class PluginCustombrandingClientchoice
{
    /**
     * Page de choix (front/clientspace.php).
     *
     * @return string page complète
     */
    public static function render(): string
    {
        $clients = PluginCustombrandingClientlist::getAll();
        $counts  = PluginCustombrandingClientlist::getTicketCounts();
        $closed  = self::renderUnreachable();

        $html = '<div class="cb-doors__band">' . self::renderTopbar()
            . '<div class="cb-doors__head"><div class="cb-doors__intro">'
            . '<h1>' . self::e(__('Which client are you going to?', 'custombranding')) . '</h1>'
            . '<p>' . self::e(__('Once you are in, your whole screen is about this client only.', 'custombranding')) . '</p></div>';
        if ($clients !== []) {
            $find  = self::e(__('Find a client', 'custombranding'));
            $html .= '<label class="cb-doors__find"><i class="ti ti-search" aria-hidden="true"></i>'
                . '<input type="search" autocomplete="off" aria-label="' . $find . '" placeholder="' . $find . '" data-cb-doors-find></label>';
        }
        $html .= '</div></div><main class="cb-doors__main">';

        if ($clients === [] && $closed === '') {
            $html .= '<p class="cb-doors__empty">'
                . self::e(__('You are not in charge of any client yet. An administrator can add you to the "Person in charge" field of a contract.', 'custombranding'))
                . '</p>';
        } elseif ($clients !== []) {
            $html .= '<div class="cb-doors__grid">';
            foreach ($clients as $id => $client) {
                $html .= self::renderDoor($client, $counts[$id] ?? ['open' => 0, 'late' => 0]);
            }
            $html .= '</div><p class="cb-doors__empty" role="status" hidden data-cb-doors-none>'
                . self::e(__('No client has this name.', 'custombranding')) . '</p>';
        }
        $html .= $closed . '</main>';

        return self::renderBare(__('My clients', 'custombranding'), $html);
    }

    /**
     * Clients confiés à l'utilisateur, mais fermés à son profil : quoi demander à l'administrateur.
     *
     * @return string vide s'il n'y en a pas
     */
    private static function renderUnreachable(): string
    {
        $lines = '';
        foreach (PluginCustombrandingClientlist::getUnreachable() as $client) {
            $names  = self::otherNames($client['contracts'], $client['name']);
            $lines .= '<li>' . self::e($names === [] ? $client['name'] : sprintf(__('%1$s (%2$s)'), $client['name'], implode(', ', $names))) . '</li>';
        }
        if ($lines === '') {
            return '';
        }
        $profile = (string) ($_SESSION['glpiactiveprofile']['name'] ?? '');
        return '<section class="cb-doors__closed"><h2>'
            . self::e(sprintf(__('Your "%s" profile has no access to these clients', 'custombranding'), $profile)) . '</h2>'
            . '<ul>' . $lines . '</ul><p>'
            . self::e(__('You are in charge of their contract. In the "Authorizations" tab of your account, an administrator must add this profile on the client, or on the root entity with "Recursive" set to Yes.', 'custombranding'))
            . '</p></section>';
    }

    /**
     * @param array                      $client voir PluginCustombrandingClientlist::getAll()
     * @param array{open: int, late: int} $counts
     *
     * @return string
     */
    private static function renderDoor(array $client, array $counts): string
    {
        $pills = '';
        if ($counts['late'] > 0) {
            $pills .= '<span class="cb-door__pill cb-door__pill--late">'
                . self::e(sprintf(__('%d late', 'custombranding'), $counts['late'])) . '</span>';
        }
        $days = PluginCustombrandingClientlist::getEndingDays($client['contracts']);
        if ($days !== null) {
            $ending = $days < 0
                ? __('Contract ended', 'custombranding')
                : ($days === 0 ? __('Contract ends today', 'custombranding') : sprintf(__('Contract: ends in %d d', 'custombranding'), $days));
            $pills .= '<span class="cb-door__pill">' . self::e($ending) . '</span>';
        }

        $lines = '';
        foreach (self::otherNames(array_column($client['contracts'], 'name'), $client['name']) as $name) {
            $lines .= '<span>' . self::e($name) . '</span>';
        }

        return self::openForm($client['id'], '', 'cb-door__form')
            . '<button type="submit" class="cb-door" data-cb-door="' . self::e($client['name'] . ' ' . implode(' ', array_column($client['contracts'], 'name'))) . '">'
            . '<span class="cb-door__top">' . self::renderBadge($client, 'cb-door__letter')
            . ($pills !== '' ? '<span class="cb-door__pills">' . $pills . '</span>' : '') . '</span>'
            . '<span class="cb-door__name">' . self::e($client['name']) . '</span>'
            . ($lines !== '' ? '<span class="cb-door__contracts">' . $lines . '</span>' : '')
            . '<span class="cb-door__bottom"><span class="cb-door__count"><strong>' . $counts['open'] . '</strong> '
            . self::e(_n('open ticket', 'open tickets', $counts['open'], 'custombranding')) . '</span>'
            . '<span class="cb-door__go"><i class="ti ti-arrow-right" aria-hidden="true"></i></span></span>'
            . '</button></form>';
    }

    /**
     * Contrats à nommer sous le client : pas ceux qui portent son nom, il serait écrit deux fois.
     *
     * @param string[] $contracts noms des contrats
     * @param string   $client    nom du client
     *
     * @return string[]
     */
    private static function otherNames(array $contracts, string $client): array
    {
        $client = mb_strtolower(trim($client));
        return array_filter($contracts, static function (string $name) use ($client): bool {
            return mb_strtolower(trim($name)) !== $client;
        });
    }

    /**
     * Logo déposé sur l'entité du client, à défaut son initiale.
     *
     * @param array  $client
     * @param string $class
     *
     * @return string
     */
    private static function renderBadge(array $client, string $class): string
    {
        $url = PluginCustombrandingEntitylogo::getOwner($client['id']) === $client['id']
            ? PluginCustombrandingEntitylogo::getImageUrl('logo_reduced', $client['id'])
            : null;

        return '<span class="' . $class . '" aria-hidden="true">'
            . ($url !== null ? '<img src="' . self::e($url) . '" alt="">' : self::e($client['letter'])) . '</span>';
    }

    /**
     * Bandeau de la page de choix : logo de l'entité de l'utilisateur, jamais celui du client d'où il
     * vient, et menu de l'utilisateur (autres profils, déconnexion), à la place de l'en-tête de GLPI.
     *
     * @return string
     */
    private static function renderTopbar(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $root    = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/');
        $active  = (int) $_SESSION['glpiactiveprofile']['id'];
        $name    = getUserName((int) Session::getLoginUserID());
        $entries = '';
        foreach ($_SESSION['glpiprofiles'] ?? [] as $id => $profile) {
            if ((int) $id !== $active) {
                $entries .= '<form method="post" action="' . self::e($root . '/Session/ChangeProfile') . '">'
                    . '<input type="hidden" name="id" value="' . (int) $id . '">'
                    . '<button type="submit" class="dropdown-item"><i class="ti ti-user-check" aria-hidden="true"></i> '
                    . self::e($profile['name'] ?? '') . '</button></form>';
            }
        }
        if ($entries !== '') {
            $entries = '<span class="dropdown-header">' . self::e(__('Change profile')) . '</span>' . $entries . '<div class="dropdown-divider"></div>';
        }
        $logo   = PluginCustombrandingEntitylogo::getHomeLogoUrl() ?? $root . '/pics/logos/logo-GLPI-100-white.png';
        $logout = $root . '/front/logout.php' . (!empty($_SESSION['glpiextauth']) ? '?noAUTO=1' : '');

        return '<header class="cb-doors__topbar"><img class="cb-doors__logo" src="' . self::e($logo) . '" alt="">'
            . '<div class="dropdown"><button type="button" class="cb-doors__user" data-bs-toggle="dropdown" aria-expanded="false">'
            . '<span>' . self::e($name) . '<small>' . self::e($_SESSION['glpiactiveprofile']['name'] ?? '') . '</small></span>'
            . '<i class="ti ti-chevron-down" aria-hidden="true"></i></button>'
            . '<div class="dropdown-menu dropdown-menu-end">' . $entries
            . '<a class="dropdown-item" href="' . self::e($logout) . '"><i class="ti ti-logout" aria-hidden="true"></i> ' . self::e(__('Logout')) . '</a>'
            . '</div></div></header>';
    }

    // ---------------------------------------------------------------------------------------
    // Pages de blocage
    // ---------------------------------------------------------------------------------------

    /**
     * Fiche d'un autre client de l'utilisateur.
     *
     * @param array{client: array, item: CommonDBTM} $other
     * @param array|null                             $current client choisi
     * @param string                                 $url     adresse de la fiche
     *
     * @return string page complète
     */
    public static function renderOtherClient(array $other, ?array $current, string $url): string
    {
        $client = $other['client'];
        $id     = (int) $other['item']->getID();
        $ticket = $other['item'] instanceof Ticket;
        $name   = $client['name'];
        $title  = sprintf($ticket ? __('This ticket is at %s', 'custombranding') : __('This item is at %s', 'custombranding'), $name);

        if ($current === null) {
            $text = $ticket
                ? sprintf(__('To open ticket %1$d, you have to go to %2$s.', 'custombranding'), $id, $name)
                : sprintf(__('To open it, you have to go to %s.', 'custombranding'), $name);
            $stay = [__('My clients', 'custombranding'), PluginCustombrandingClientspace::getChoiceUrl()];
        } else {
            $text = $ticket
                ? sprintf(__('You are working at %1$s. To open ticket %2$d, you have to leave %1$s and go to %3$s.', 'custombranding'), $current['name'], $id, $name)
                : sprintf(__('You are working at %1$s. To open it, you have to leave %1$s and go to %2$s.', 'custombranding'), $current['name'], $name);
            $stay = [sprintf(__('Stay at %s', 'custombranding'), $current['name']), PluginCustombrandingClientspace::getHomeUrl()];
        }

        $box = self::renderGuard(
            $client,
            $title,
            $text,
            self::openForm($client['id'], $url)
                . '<button type="submit" class="cb-guard__go">' . self::e(sprintf(__('Go to %s', 'custombranding'), $name)) . '</button></form>'
                . '<a class="cb-guard__stay" href="' . self::e($stay[1]) . '">' . self::e($stay[0]) . '</a>'
        );
        return $current === null
            ? self::renderBare($title, '<div class="cb-doors__band">' . self::renderTopbar() . '</div><main class="cb-doors__main">' . $box . '</main>')
            : self::renderInside($title, $box);
    }

    /**
     * Formulaire envoyé par un onglet resté chez un autre client.
     *
     * @param int        $old_id  client de l'onglet
     * @param array|null $current client choisi depuis
     *
     * @return string page complète
     */
    public static function renderOldTab(int $old_id, ?array $current): string
    {
        $old   = PluginCustombrandingClientlist::getAll()[$old_id] ?? null;
        $texts = self::oldTabTexts($old['name'] ?? '');
        $back  = $old === null ? '' : self::openForm($old_id, '')
            . '<button type="submit" class="cb-guard__stay">' . self::e($texts['old_back']) . '</button></form>';

        if ($current === null) {
            $title = $old === null ? __('Choose a client again', 'custombranding') : $texts['none_title'];
            $go    = '<a class="cb-guard__go" href="' . self::e(PluginCustombrandingClientspace::getChoiceUrl()) . '">'
                . self::e($texts['none_go']) . '</a>';
            return self::renderBare(
                $title,
                '<div class="cb-doors__band">' . self::renderTopbar() . '</div><main class="cb-doors__main">'
                . self::renderGuard($old, $title, __('Nothing was sent.', 'custombranding'), $go . $back) . '</main>'
            );
        }

        $title = sprintf($texts['old_title'], $current['name']);
        $text  = $old === null
            ? __('Nothing was sent.', 'custombranding')
            : sprintf(__('This tab was still on %s. Nothing was sent.', 'custombranding'), $old['name']);
        $go    = '<a class="cb-guard__go" href="' . self::e(PluginCustombrandingClientspace::getHomeUrl()) . '">'
            . self::e(sprintf($texts['old_go'], $current['name'])) . '</a>';
        return self::renderInside($title, self::renderGuard($current, $title, $text, $go . $back));
    }

    /**
     * Textes du blocage d'un onglet ; « %s » : nom du client choisi depuis.
     *
     * @param string $name client de l'onglet
     *
     * @return array<string, string>
     */
    public static function oldTabTexts(string $name): array
    {
        return [
            'old_title'  => __('You are now working at %s', 'custombranding'),
            'old_text'   => sprintf(__('This tab is still on %s. Nothing can be sent from here.', 'custombranding'), $name),
            'old_go'     => __('Continue at %s', 'custombranding'),
            'old_back'   => sprintf(__('Back to %s', 'custombranding'), $name),
            'none_title' => sprintf(__('You are no longer at %s', 'custombranding'), $name),
            'none_text'  => __('Nothing can be sent from here until you choose a client again.', 'custombranding'),
            'none_go'    => __('My clients', 'custombranding'),
        ];
    }

    /**
     * @param array|null $client  client dont le message porte l'initiale
     * @param string     $title
     * @param string     $text
     * @param string     $actions HTML
     *
     * @return string
     */
    private static function renderGuard(?array $client, string $title, string $text, string $actions): string
    {
        return '<section class="cb-guard">'
            . ($client === null ? '' : '<span class="cb-guard__letter" aria-hidden="true">' . self::e($client['letter']) . '</span>')
            . '<h1>' . self::e($title) . '</h1><p>' . self::e($text) . '</p>'
            . '<div class="cb-guard__actions">' . $actions . '</div></section>';
    }

    // ---------------------------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------------------------

    /**
     * Formulaire qui entre chez un client (front/clientspace.php), à refermer.
     *
     * @param int    $id
     * @param string $url   page à ouvrir ensuite, accueil si vide
     * @param string $class
     *
     * @return string
     */
    private static function openForm(int $id, string $url, string $class = ''): string
    {
        return '<form method="post"' . ($class !== '' ? ' class="' . $class . '"' : '')
            . ' action="' . self::e(PluginCustombrandingClientspace::getChoiceUrl()) . '">'
            . '<input type="hidden" name="client" value="' . $id . '">'
            . ($url !== '' ? '<input type="hidden" name="redirect" value="' . self::e($url) . '">' : '');
    }

    /**
     * Page sans l'en-tête ni le menu de GLPI : aucun client n'est choisi.
     *
     * @param string $title
     * @param string $html
     *
     * @return string
     */
    private static function renderBare(string $title, string $html): string
    {
        ob_start();
        Html::popHeader($title);
        if (Session::isImpersonateActive()) {
            \Glpi\Application\View\TemplateRenderer::getInstance()->display('layout/parts/impersonate_banner.html.twig', [
                'is_impersonate_active' => true,
                'user'                  => User::getById((int) Session::getLoginUserID()),
            ]);
        }
        echo '<div class="cb-doors">' . $html . '</div>';
        Html::popFooter();
        return (string) ob_get_clean();
    }

    /**
     * Page chez le client choisi, avec son menu.
     *
     * @param string $title
     * @param string $html
     *
     * @return string
     */
    private static function renderInside(string $title, string $html): string
    {
        ob_start();
        Html::header($title, '', 'helpdesk', 'ticket');
        echo $html;
        Html::footer();
        return (string) ob_get_clean();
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
