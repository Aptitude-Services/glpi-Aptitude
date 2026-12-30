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
 * Types proposés pour rattacher un élément à un contrat : sans ceux dont l'entrée est masquée
 * du menu (carte « Menu », PluginCustombrandingMenu::visibleTypes()), pour tous les profils.
 *
 *  - onglet « Éléments affectés » d'un contrat ;
 *  - action groupée « Ajouter un élément » de la liste des contrats (GLPI 12).
 *
 * GLPI lit ces types dans $CFG_GLPI['contract_types'], qui sert aussi à afficher l'onglet
 * « Contrats » d'un matériel, à l'API, aux transferts… : la liste n'est donc réduite que pour
 * ces deux affichages. Les éléments déjà rattachés restent affichés et peuvent être retirés.
 *
 * Limite : « Utilisateur », que GLPI ajoute lui-même à la liste, y reste toujours.
 */
class PluginCustombrandingContracttypes
{
    /** @var array<int, array<int, string>> listes d'origine, à rétablir après l'onglet */
    private static $original = [];

    /**
     * Hook « pre_show_tab ».
     *
     * @param mixed $params ['item' => objet affiché, 'options' => ['itemtype' => …, 'tabnum' => …]]
     *
     * @return void
     */
    public static function preShowTab($params): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (self::isItemsTab($params)) {
            self::$original[]           = $CFG_GLPI['contract_types'];
            $CFG_GLPI['contract_types'] = PluginCustombrandingMenu::visibleTypes($CFG_GLPI['contract_types']);
        }
    }

    /**
     * Hook « post_show_tab ».
     *
     * @param mixed $params voir preShowTab()
     *
     * @return void
     */
    public static function postShowTab($params): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (self::isItemsTab($params) && count(self::$original) > 0) {
            $CFG_GLPI['contract_types'] = array_pop(self::$original);
        }
    }

    /**
     * @param mixed $params
     *
     * @return bool onglet « Éléments affectés » d'un contrat
     */
    private static function isItemsTab($params): bool
    {
        return is_array($params)
            && ($params['item'] ?? null) instanceof Contract
            && ($params['options']['itemtype'] ?? null) === Contract_Item::class;
    }

    /**
     * Hook « post_init » (GLPI 12) : écoute l'ouverture de l'action groupée. Les matériels
     * personnalisés s'ajoutent à la liste après ce hook : elle est réduite plus tard, juste
     * avant l'affichage.
     *
     * @return void
     */
    public static function postInit(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        if (PHP_SAPI === 'cli' || !is_object($kernel) || Session::getCurrentInterface() !== 'central') {
            return;
        }
        $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.controller', [self::class, 'onController'], -10);
    }

    /**
     * Fenêtre de l'action groupée « Ajouter un élément », sur des contrats. « Retirer un
     * élément » garde tous les types.
     *
     * @param \Symfony\Component\HttpKernel\Event\ControllerEvent $event
     *
     * @return void
     */
    public static function onController($event): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (!$event->isMainRequest() || PluginCustombrandingToolbox::normalizePath($event->getRequest()->getPathInfo()) !== '/ajax/dropdownMassiveAction.php') {
            return;
        }
        $input = $event->getRequest()->request->all();
        if (
            ($input['action'] ?? null) === Contract_Item::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'add'
            && isset($input['items'][Contract::class])
        ) {
            $CFG_GLPI['contract_types'] = PluginCustombrandingMenu::visibleTypes($CFG_GLPI['contract_types']);
        }
    }
}
