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
 * Génération de la feuille de style dynamique.
 *
 * Principes :
 *  - seules les personnalisations réellement configurées produisent des règles ;
 *  - une image n'est référencée que si son fichier existe : aucune URL cassée ;
 *  - sans aucune personnalisation, la feuille est vide (apparence native de GLPI).
 *
 * Sélecteurs vérifiés sur les sources de GLPI 10.0, 11.0 et 12.0 :
 *  - logo principal  : « .page .glpi-logo » (image de fond) ;
 *  - logo réduit     : « body.navbar-collapsed .navbar-brand .glpi-logo » (écrans ≥ 992 px) ;
 *  - page connexion  : « body.welcome-anonymous », logo « .page-anonymous .glpi-logo » (propriété content) ;
 *  - lien « Aide »   : bloc « .text-center » enfant de « .page-anonymous .container-tight »
 *                      contenant l'icône « .ti-help » (ajouté en GLPI 12.0, absent de 10 et 11) ;
 *  - copyright       : lien « a.copyright » (Html::getCopyrightMessage()) dans le pied du cadre de connexion ;
 *  - deux colonnes   : cadre « .page-anonymous .container-tight » qui contient « #login_name »
 *                      (resources/login-split.css) ;
 *  - tableau de bord plein écran / intégré : « .dashboard.fullscreen .glpi_logo » (vérifié sur GLPI 12) ;
 *  - portail self-service moderne : « body.helpdesk », « header.topbar », « .helpdesk-home-container »
 *                      (resources/portal.css, vérifié sur GLPI 12) ;
 *  - couleurs        : variables CSS de GLPI 11/12 (--tblr-primary, --glpi-mainmenu-bg…) ;
 *                      GLPI 10 (Bootstrap 5.1) compile ses couleurs : surcharges explicites en complément.
 */
class PluginCustombrandingStylesheet
{
    /**
     * Envoie la feuille de style au navigateur.
     *
     * @return void
     */
    public static function send(): void
    {
        $css  = self::build();
        $etag = '"' . md5($css) . '"';

        header('Content-Type: text/css; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique : une modification est visible immédiatement,
        // et le navigateur reçoit un « 304 Not Modified » tant que rien ne change.
        // « private » : le contenu dépend de la session (logo de l'entité active, portail),
        // un cache partagé ne doit pas le garder.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'private, no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $css;
    }

    /**
     * Construit le contenu CSS.
     *
     * @return string
     */
    public static function build(): string
    {
        $version = defined('PLUGIN_CUSTOMBRANDING_VERSION') ? PLUGIN_CUSTOMBRANDING_VERSION : '';
        $header  = '/* Custom Branding ' . $version . ' - feuille de style générée dynamiquement. */' . "\n";

        $blocks = array_filter(
            [
                self::buildLogoRules(),
                self::buildLoginRules(),
                self::buildColorRules(),
                self::buildFontRules(),
                self::buildPortalRules(),
                PluginCustombrandingHometabs::getCssRules(),
                PluginCustombrandingUserfields::getCssRules(),
                PluginCustombrandingUsertabs::getCssRules(),
                PluginCustombrandingContractfields::getCssRules(),
                PluginCustombrandingContracttabs::getCssRules(),
                PluginCustombrandingAssettabs::getCssRules(),
                PluginCustombrandingComputerfields::getCssRules(),
                PluginCustombrandingNetworkfields::getCssRules(),
                PluginCustombrandingSoftwarefields::getCssRules(),
                PluginCustombrandingSoftwaretabs::getCssRules(),
                PluginCustombrandingTicketfields::getCssRules(),
            ],
            static function ($block) {
                return $block !== '';
            }
        );

        if (count($blocks) === 0) {
            return $header . '/* Aucune personnalisation active : apparence native de GLPI. */' . "\n";
        }
        return $header . "\n" . implode("\n", $blocks);
    }

    /**
     * Logos de la barre latérale (dépliée et repliée).
     *
     * Utilisateur connecté : logos de l'entité active ou de son parent le plus proche qui en a
     * (onglet « Logo » des entités) ; à défaut, et sur les pages anonymes, logos généraux.
     * La feuille est revalidée à chaque page : son ETag change avec l'entité active.
     *
     * @return string
     */
    private static function buildLogoRules(): string
    {
        $entity_logos = self::getEntityLogoUrls();
        if ($entity_logos !== null) {
            [$main, $reduced] = $entity_logos;
        } else {
            $main    = PluginCustombrandingConfig::getImageUrl('logo_main');
            // Sans logo réduit, le logo principal est réutilisé (plutôt que le « G » de GLPI).
            $reduced = PluginCustombrandingConfig::getImageUrl('logo_reduced') ?? $main;
        }

        $css = '';

        if ($main !== null) {
            $url = self::cssUrl($main);
            $css .= <<<CSS
                /* Logo principal : barre latérale dépliée et menu horizontal */
                :root {
                    --glpi-logo: {$url} !important;
                }
                .page .glpi-logo {
                    background-image: {$url} !important;
                    background-repeat: no-repeat !important;
                    background-position: center center !important;
                    background-size: contain !important;
                }

                CSS;
        }

        if ($reduced !== null) {
            $url = self::cssUrl($reduced);
            $css .= <<<CSS
                /* Logo réduit : barre latérale repliée (écrans larges, comme GLPI) */
                :root {
                    --glpi-logo-reduced: {$url} !important;
                }
                @media (min-width: 992px) {
                    body.navbar-collapsed .navbar-brand .glpi-logo {
                        background-image: {$url} !important;
                        background-repeat: no-repeat !important;
                        background-position: center center !important;
                        background-size: contain !important;
                    }
                }

                CSS;
        }

        return $css . self::buildDashboardLogoRules($main, $entity_logos !== null);
    }

    /**
     * URL des logos principal et réduit de l'entité active, ou null si aucun logo d'entité
     * ne s'applique (page anonyme, aucune entité de la branche n'a de logo).
     *
     * @return array{0: string, 1: string}|null
     */
    private static function getEntityLogoUrls(): ?array
    {
        // Une erreur ici ne doit pas priver les pages des logos généraux.
        try {
            $active = PluginCustombrandingEntitylogo::getActiveEntity();
            if ($active === null) {
                return null;
            }
            $main    = PluginCustombrandingEntitylogo::getImageUrl('logo_main', $active);
            $reduced = PluginCustombrandingEntitylogo::getImageUrl('logo_reduced', $active);
        } catch (\Throwable $e) {
            return null;
        }
        return $main !== null && $reduced !== null ? [$main, $reduced] : null;
    }

    /**
     * Tableau de bord en plein écran ou intégré : logo en haut à gauche
     * (« .dashboard.fullscreen .glpi_logo », image GLPI fixe dans dashboard.css).
     *
     * Fond blanc : logo de la page de connexion (fait pour la carte blanche),
     * à défaut le logo principal ; thème sombre : l'inverse.
     * Logo d'entité : le logo principal de l'entité dans les deux cas.
     *
     * @param string|null $main        URL du logo principal
     * @param bool        $entity_logo Le logo principal est celui d'une entité
     *
     * @return string
     */
    private static function buildDashboardLogoRules(?string $main, bool $entity_logo = false): string
    {
        $login = $entity_logo ? null : PluginCustombrandingConfig::getImageUrl('login_logo');
        $light = $login ?? $main;
        $dark  = $main ?? $login;
        if ($light === null || $dark === null) {
            return '';
        }
        $light = self::cssUrl($light);
        $dark  = self::cssUrl($dark);

        return <<<CSS
            /* Tableau de bord plein écran / intégré : logo */
            .dashboard.fullscreen .glpi_logo,
            .dashboard.embed .glpi_logo {
                background-image: {$light} !important;
                background-repeat: no-repeat !important;
                background-position: left center !important;
                background-size: contain !important;
                width: 140px !important;
            }
            .dashboard.theme-dark.fullscreen .glpi_logo,
            .dashboard.theme-dark.embed .glpi_logo,
            .theme-dark .dashboard.fullscreen .glpi_logo,
            .theme-dark .dashboard.embed .glpi_logo {
                background-image: {$dark} !important;
            }

            CSS;
    }

    /**
     * Page de connexion (et autres pages anonymes) : logo, arrière-plan, lien « Aide », texte
     * sous le logo et copyright.
     *
     * @return string
     */
    private static function buildLoginRules(): string
    {
        $logo       = PluginCustombrandingConfig::getImageUrl('login_logo');
        $background = PluginCustombrandingConfig::getImageUrl('login_background');
        $bg_color   = PluginCustombrandingConfig::getColor('color_login_bg');
        // Deux colonnes : la carte, le fond et la taille du logo de la page de connexion
        // viennent de resources/login-split.css (voir buildLoginSplitRules()).
        $split      = PluginCustombrandingLogin::isEnabled();

        $css = '';

        if ($logo !== null) {
            $url = self::cssUrl($logo);
            // GLPI affiche ce logo via la propriété « content » (et non une image de fond).
            $css .= <<<CSS
                /* Page de connexion : logo */
                .page-anonymous .glpi-logo {
                    content: {$url} !important;
                    width: auto !important;
                    height: 70px !important;
                    max-width: 100% !important;
                    object-fit: contain;
                    margin-bottom: 0 !important;
                }

                CSS;
        }

        if ($logo !== null && !$split) {
            $css .= <<<CSS
                /* Le bloc du logo et la carte du formulaire forment un seul cadre. */
                .page-anonymous .container-tight > .text-center:first-child {
                    background: var(--tblr-card-bg, var(--tblr-bg-surface));
                    border: var(--tblr-card-border-width, 1px) solid var(--tblr-card-border-color, var(--tblr-border-color-translucent));
                    border-bottom: 0;
                    border-radius: var(--tblr-card-border-radius, 4px) var(--tblr-card-border-radius, 4px) 0 0;
                    padding: 1.25rem 1.5rem 0;
                }

                /* Hauteur réduite : la page de connexion tient sans zoom arrière. */
                /* Cadre centré horizontalement et verticalement. */
                .page-anonymous {
                    min-height: 100vh;
                    display: flex;
                    flex-direction: column;
                }
                .page-anonymous > .flex-fill {
                    flex: 1 0 auto;
                    display: flex !important;
                    flex-direction: column !important;
                    justify-content: center !important;
                    padding-top: 1rem !important;
                    padding-bottom: 1rem !important;
                    margin-top: 0 !important;
                }
                .page-anonymous .container-tight {
                    width: 100%;
                    margin-left: auto !important;
                    margin-right: auto !important;
                    padding-top: 0 !important;
                    padding-bottom: 0 !important;
                }
                .page-anonymous .container-tight > .text-center:first-child .glpi-logo {
                    display: block;
                    margin-left: auto !important;
                    margin-right: auto !important;
                }
                .page-anonymous .main-content-card > .card-body {
                    padding-top: 1rem;
                    padding-bottom: 1.25rem;
                }
                .page-anonymous .container-tight > main > .main-content-card {
                    border-top: 0;
                    border-top-left-radius: 0;
                    border-top-right-radius: 0;
                }

                /* Connexion : cadre étroit (sauf si un plugin ajoute un panneau à droite). */
                .page-anonymous .container-tight:has(#login_name):not(:has(.col-auto)) {
                    max-width: 22rem !important;
                }
                .page-anonymous .main-content-card > .card-body {
                    padding-left: 1.25rem !important;
                    padding-right: 1.25rem !important;
                }
                /* Connexion : titre « Connexion à votre compte » masqué (le logo suffit). */
                .page-anonymous .container-tight:has(#login_name) .main-content-card .card-header.mb-4 {
                    display: none !important;
                }
                .page-anonymous .container-tight:has(#login_name):not(:has(.col-auto)) .col-md-5 {
                    flex: 0 0 100%;
                    max-width: 100%;
                }

                CSS;
        }

        if (!$split && ($background !== null || $bg_color !== '')) {
            $rules = [];
            if ($bg_color !== '') {
                $rules[] = 'background-color: ' . $bg_color . ' !important;';
            }
            if ($background !== null) {
                $rules[] = 'background-image: ' . self::cssUrl($background) . ' !important;';
                $rules[] = 'background-repeat: no-repeat !important;';
                $rules[] = 'background-position: center center !important;';
                $rules[] = 'background-size: cover !important;';
            }
            $css .= "/* Page de connexion : arrière-plan */\n"
                . "body.welcome-anonymous {\n    " . implode("\n    ", $rules) . "\n}\n"
                . "body.welcome-anonymous .page-anonymous {\n    background: transparent !important;\n}\n";
        }

        if (PluginCustombrandingConfig::isHelpLinkHidden()) {
            // Ciblé par son icône : le pied de page (copyright) et le bouton FAQ restent visibles.
            $css .= <<<CSS
                /* Pages anonymes : lien « Aide » masqué */
                .page-anonymous .container-tight > .text-center:has(> a > .ti-help) {
                    display: none !important;
                }

                CSS;
        }

        $tagline = PluginCustombrandingConfig::getLoginTagline();
        if ($tagline !== '') {
            // Ajouté au bloc du logo, dont la marge basse passe sous le texte. En deux colonnes,
            // taille, couleur et marges viennent de resources/login-split.css.
            $content = self::cssString($tagline);
            $css .= <<<CSS
                /* Page de connexion : texte sous le logo */
                .page-anonymous .container-tight:has(#login_name) > .text-center:first-child .glpi-logo {
                    margin-bottom: 0 !important;
                }
                .page-anonymous .container-tight:has(#login_name) > .text-center:first-child::after {
                    content: {$content};
                    display: block;
                    /* Espace intérieur : une marge basse sortirait du bloc et couperait le cadre. */
                    padding: 0.5rem 0 1rem;
                    font-weight: 500;
                    text-wrap: balance;
                }

                CSS;
        }

        $hide_copyright = PluginCustombrandingConfig::isCopyrightHidden();
        $footer         = $hide_copyright ? '' : PluginCustombrandingConfig::getLoginFooterText();
        if ($hide_copyright || $footer !== '') {
            // Seul le lien est masqué, jamais le bloc qui le contient : ce bloc porte aussi l'appel
            // du cron de GLPI (image de fond « front/cron.php »), qu'un « display: none » bloquerait.
            $css .= <<<CSS
                /* Page de connexion : copyright de GLPI masqué */
                .page-anonymous .container-tight > .text-center > a.copyright {
                    display: none !important;
                }

                CSS;
        }
        if ($footer !== '') {
            // Texte affiché par le bloc du lien masqué (même couleur atténuée et même taille
            // que le pied de page natif). Navigateur sans « :has() » : aucun copyright affiché.
            $content = self::cssString($footer);
            $css .= <<<CSS
                /* Page de connexion : copyright de l'entreprise à la place de celui de GLPI */
                .page-anonymous .container-tight > .text-center:has(> a.copyright)::before {
                    content: {$content};
                }

                CSS;
        }

        if ($split) {
            $css .= self::buildLoginSplitRules();
        }

        return $css;
    }

    /**
     * Page de connexion en deux colonnes : règles de resources/login-split.css et illustration.
     * Les autres pages anonymes ne sont pas concernées (règles limitées au cadre de « #login_name »).
     *
     * @return string
     */
    private static function buildLoginSplitRules(): string
    {
        $css = PluginCustombrandingLogin::getStylesheet();
        if ($css === '') {
            return '';
        }

        $illustration = PluginCustombrandingLogin::getIllustrationUrl();
        if ($illustration !== null) {
            $url  = self::cssUrl($illustration);
            $css .= <<<CSS

                /* Page de connexion en deux colonnes : illustration */
                body.welcome-anonymous .page-anonymous .container-tight:has(#login_name) {
                    --cb-login-illustration: {$url};
                }

                CSS;
        }

        return $css;
    }

    /**
     * Portail self-service moderne : règles de resources/portal.css, seulement pour un utilisateur
     * connecté sur l'interface simplifiée (la feuille est revalidée à chaque page : son ETag
     * change avec l'interface de la session).
     *
     * @return string
     */
    private static function buildPortalRules(): string
    {
        // Une erreur ici ne doit pas priver les autres pages de leurs logos et couleurs.
        try {
            return PluginCustombrandingPortal::isActive() ? PluginCustombrandingPortal::getStylesheet() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Chaîne CSS sûre pour la propriété « content » : tout caractère autre qu'une lettre
     * ASCII, un chiffre ou une espace est écrit en échappement hexadécimal sur 6 chiffres
     * (aucun guillemet, antislash, retour à la ligne ou commentaire ne peut sortir de la chaîne).
     * Chaque échappement est suivi d'une espace : le navigateur la consomme comme terminateur,
     * une vraie espace qui suit (« © 2026 ») est donc conservée.
     *
     * @param string $text texte UTF-8
     *
     * @return string
     */
    private static function cssString(string $text): string
    {
        $out   = '';
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        foreach (is_array($chars) ? $chars : [] as $char) {
            $out .= preg_match('/^[A-Za-z0-9 ]$/', $char) === 1
                ? $char
                : sprintf('\\%06X ', mb_ord($char, 'UTF-8'));
        }
        return '"' . $out . '"';
    }

    /**
     * Police de l'interface (fichiers embarqués dans public/fonts/<clé>/).
     *
     * @return string
     */
    private static function buildFontRules(): string
    {
        $font = PluginCustombrandingFont::getFont();
        if ($font === '') {
            return '';
        }
        $family = PluginCustombrandingFont::FONTS[$font]['name'];
        $css    = "/* Police de l'interface */\n" . PluginCustombrandingFont::getFontFaces($font);
        $stack  = '"' . $family . '", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';

        // Les icônes gardent leur police (« ti ti-… » de Tabler, « fa-… » de Font Awesome) :
        // GLPI pose parfois la classe « btn » sur l'icône elle-même (<i class="btn … ti ti-copy">,
        // barre du tableau de bord), qui s'afficherait sinon en rectangle vide.
        $not_icon = ':not(.ti):not([class*="fa-"])';
        $targets  = ['body', '.btn', '.form-control', '.form-select', '.dropdown-menu', '.select2-container', '.tooltip', '.popover'];
        $selector = implode(', ', array_map(static fn(string $target): string => $target . $not_icon, $targets));

        $css  .= ":root, [data-bs-theme], [data-glpi-theme] {\n"
            . "    --tblr-font-sans-serif: {$stack} !important;\n"
            . "    --tblr-body-font-family: {$stack} !important;\n"
            . "}\n"
            . "{$selector} {\n"
            . "    font-family: {$stack} !important;\n"
            . "}\n";

        return $css;
    }

    /**
     * Palette de couleurs.
     *
     * @return string
     */
    private static function buildColorRules(): string
    {
        $primary    = PluginCustombrandingConfig::getColor('color_primary');
        $primary_fg = PluginCustombrandingConfig::getColor('color_primary_fg');
        $link       = PluginCustombrandingConfig::getColor('color_link');
        $menu_bg    = PluginCustombrandingConfig::getColor('color_menu_bg');
        $menu_fg    = PluginCustombrandingConfig::getColor('color_menu_fg');

        if ($primary !== '' && $primary_fg === '') {
            // Texte lisible calculé automatiquement sur la couleur primaire.
            $primary_fg = PluginCustombrandingToolbox::getContrastColor($primary);
        }

        // Variables CSS (GLPI 11/12 : elles pilotent toute l'interface).
        // « !important » sur :root l'emporte sur les palettes « :root[data-glpi-theme=…] ».
        $vars = [];
        if ($primary !== '') {
            $vars[] = '--tblr-primary-rgb: ' . PluginCustombrandingToolbox::rgbTriplet($primary) . ' !important;';
            $vars[] = '--tblr-primary: ' . $primary . ' !important;';
            $vars[] = '--tblr-primary-darken: ' . PluginCustombrandingToolbox::adjustBrightness($primary, -10) . ' !important;';
        }
        if ($primary_fg !== '') {
            $vars[] = '--tblr-primary-fg: ' . $primary_fg . ' !important;';
        }
        if ($link !== '') {
            $link_hover = PluginCustombrandingToolbox::adjustBrightness($link, -20);
            $vars[] = '--tblr-link-color-rgb: ' . PluginCustombrandingToolbox::rgbTriplet($link) . ' !important;';
            $vars[] = '--tblr-link-color: ' . $link . ' !important;';
            $vars[] = '--tblr-link-hover-color-rgb: ' . PluginCustombrandingToolbox::rgbTriplet($link_hover) . ' !important;';
            $vars[] = '--tblr-link-hover-color: ' . $link_hover . ' !important;';
        }
        if ($menu_bg !== '') {
            $vars[] = '--glpi-mainmenu-bg: ' . $menu_bg . ' !important;';
        }
        if ($menu_fg !== '') {
            $vars[] = '--glpi-mainmenu-fg: ' . $menu_fg . ' !important;';
        }

        if (count($vars) === 0) {
            return '';
        }

        $css = "/* Palette de couleurs */\n:root {\n    " . implode("\n    ", $vars) . "\n}\n";

        if (!PluginCustombrandingToolbox::isGlpi11OrLater()) {
            $css .= self::buildGlpi10ColorRules($primary, $primary_fg, $link, $menu_bg, $menu_fg);
        }

        return $css;
    }

    /**
     * GLPI 10 s'appuie sur Bootstrap 5.1 : les couleurs des composants y sont
     * compilées et n'utilisent pas les variables CSS. On surcharge donc les
     * composants principaux (boutons, badges, liens, menu).
     *
     * @param string $primary
     * @param string $primary_fg
     * @param string $link
     * @param string $menu_bg
     * @param string $menu_fg
     *
     * @return string
     */
    private static function buildGlpi10ColorRules(
        string $primary,
        string $primary_fg,
        string $link,
        string $menu_bg,
        string $menu_fg
    ): string {
        $css = "/* GLPI 10 : surcharges des composants compilés */\n";

        if ($primary !== '') {
            $dark = PluginCustombrandingToolbox::adjustBrightness($primary, -10);
            $css .= <<<CSS
                .btn-primary {
                    color: {$primary_fg} !important;
                    background-color: {$primary} !important;
                    border-color: {$primary} !important;
                }
                .btn-primary:hover,
                .btn-primary:focus,
                .btn-primary:active,
                .btn-primary.active,
                .show > .btn-primary.dropdown-toggle {
                    color: {$primary_fg} !important;
                    background-color: {$dark} !important;
                    border-color: {$dark} !important;
                }
                .btn-outline-primary {
                    color: {$primary} !important;
                    border-color: {$primary} !important;
                }
                .btn-outline-primary:hover,
                .btn-outline-primary:active,
                .btn-outline-primary.active {
                    color: {$primary_fg} !important;
                    background-color: {$primary} !important;
                }
                .bg-primary {
                    background-color: {$primary} !important;
                    color: {$primary_fg} !important;
                }
                .text-primary {
                    color: {$primary} !important;
                }
                .border-primary {
                    border-color: {$primary} !important;
                }
                .form-check-input:checked {
                    background-color: {$primary} !important;
                    border-color: {$primary} !important;
                }

                CSS;
        }

        if ($link !== '') {
            $hover = PluginCustombrandingToolbox::adjustBrightness($link, -20);
            // Même spécificité que la règle native « a » : les composants gardent leurs couleurs.
            $css .= <<<CSS
                a {
                    color: {$link};
                }
                a:hover {
                    color: {$hover};
                }

                CSS;
        }

        if ($menu_bg !== '' || $menu_fg !== '') {
            $rules = [];
            if ($menu_bg !== '') {
                $rules[] = 'background-color: ' . $menu_bg . ' !important;';
            }
            if ($menu_fg !== '') {
                $rules[] = 'color: ' . $menu_fg . ' !important;';
            }
            $css .= ".sidebar,\n.topbar {\n    " . implode("\n    ", $rules) . "\n}\n";
            if ($menu_fg !== '') {
                $css .= ".sidebar .nav-link,\n.topbar .nav-link,\n.navbar .navbar-toggler {\n    color: " . $menu_fg . " !important;\n}\n";
            }
        }

        return $css;
    }

    /**
     * Valeur CSS url("…") sûre.
     *
     * @param string $url
     *
     * @return string
     */
    public static function cssUrl(string $url): string
    {
        return 'url("' . addcslashes(str_replace(["\r", "\n"], '', $url), "\"\\") . '")';
    }
}
