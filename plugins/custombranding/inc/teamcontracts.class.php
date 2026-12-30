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
 * « Ses contrats seulement » (GLPI 12, plugin formule) : un profil de l'équipe ne voit que les
 * contrats dont l'utilisateur est responsable (champ « Responsable » de la fiche contrat). Réglage par profil : PluginCustombrandingTeamprofiles.
 *
 *  - liste des contrats, recherche et API (hooks « add_default_where » et « redefine_api_schemas ») ;
 *  - fiche d'un contrat : lecture et modification refusées (hook « item_can ») ;
 *  - création d'un contrat refusée : désigner ses responsables est réservé à un profil qui voit
 *    tous les tickets, le contrat créé serait donc invisible pour son auteur ;
 *  - onglets « Contrats » (matériel, ticket, fournisseur, utilisateur), listes déroulantes de
 *    contrats et compteurs de l'accueil : GLPI n'a pas de point d'accroche pour ces écrans, les
 *    contrats des autres sont retirés de la page envoyée.
 *
 * Les droits du profil ne changent pas : sans le droit de lire les contrats, il n'en voit aucun.
 * Sans le plugin formule, un contrat n'a pas de responsable : le réglage est sans effet.
 */
class PluginCustombrandingTeamcontracts
{
    /** Classe du plugin formule : responsables d'un contrat. */
    private const ENGINEER_CLASS = 'GlpiPlugin\\Formule\\ContractEngineer';

    /** Liens vers un contrat, listés dans l'onglet « Contrats » d'une fiche. */
    private const LINKS = ['Contract_Item', 'Contract_Supplier', 'Contract_User', 'Ticket_Contract'];

    /** Pages qui affichent un onglet (fiches, nouveau ticket, accueil) ou une action groupée. */
    private const TAB_PAGES = ['/ajax/common.tabs.php', '/ajax/dropdownMassiveAction.php'];

    /** Pages qui affichent les critères d'une recherche : les listes, et leur mise à jour. */
    private const SEARCH_PAGES = '#^/(?:ajax/search|front/[a-z_]+)\.php$#';

    /** Champs qui proposent un contrat : ajout à une fiche, nouveau ticket, action groupée. */
    private const FIELDS = '(?:_|peer_)?contracts_id';

    /** Valeur d'un critère de recherche, de n'importe quel type. */
    private const CRITERIA = '(?:meta)?criteria[^"\']*\[value\]';

    /** Marque d'une ligne retirée, le temps du nettoyage de la page. */
    private const REMOVED = '<!--custombranding:contract-->';

    /**
     * @return bool le plugin formule est là pour dire qui est responsable d'un contrat
     */
    public static function isAvailable(): bool
    {
        return Plugin::isPluginActive('formule') && class_exists(self::ENGINEER_CLASS);
    }

    /**
     * @return bool l'utilisateur connecté ne voit que ses contrats
     */
    public static function isLimited(): bool
    {
        return PluginCustombrandingTeamprofiles::hasOwnContractsOnly() && self::isAvailable();
    }

    /**
     * @return string table des responsables de contrat (plugin formule)
     */
    public static function getEngineersTable(): string
    {
        return (string) constant(self::ENGINEER_CLASS . '::TABLE');
    }

    /**
     * @return array requête : contrats dont l'utilisateur connecté est responsable
     */
    private static function ownContracts(): array
    {
        return [
            'SELECT' => 'contracts_id',
            'FROM'   => self::getEngineersTable(),
            'WHERE'  => ['users_id' => (int) Session::getLoginUserID()],
        ];
    }

    /**
     * @return array<int, true> contrats dont l'utilisateur connecté est responsable
     */
    private static function getOwnIds(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request(self::ownContracts()) as $row) {
            $ids[(int) $row['contracts_id']] = true;
        }
        return $ids;
    }

    // ---------------------------------------------------------------------------------------
    // Liste, fiche, API
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « add_default_where » : critère ajouté à la recherche des contrats.
     *
     * @param array $params [itemtype, critères]
     *
     * @return array [itemtype, critères]
     */
    public static function addDefaultWhere(array $params): array
    {
        [$itemtype, $criteria] = $params;
        if ($itemtype === 'Contract' && self::isLimited()) {
            $criteria[] = ['glpi_contracts.id' => new \Glpi\DBAL\QuerySubQuery(self::ownContracts())];
        }
        return [$itemtype, $criteria];
    }

    /**
     * Hook « redefine_api_schemas » (API v2).
     *
     * @param array $data ['controller' => …, 'schemas' => …]
     *
     * @return array
     */
    public static function redefineApiSchemas(array $data): array
    {
        if (isset($data['schemas']['Contract']['properties']) && !isset($data['schemas']['Contract']['x-rights-conditions'])) {
            // « _ » : nom donné par l'API à la table de l'objet demandé.
            $data['schemas']['Contract']['x-rights-conditions'] = [
                'read' => static function () {
                    return self::isLimited()
                        ? ['WHERE' => ['_.id' => new \Glpi\DBAL\QuerySubQuery(self::ownContracts())]]
                        : true;
                },
            ];
        }
        return $data;
    }

    /**
     * Hook « item_can » sur Contract.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function itemCan($contract): void
    {
        if (
            $contract instanceof Contract
            && !$contract->isNewItem()
            && self::isLimited()
            && !isset(self::getOwnIds()[(int) $contract->getID()])
        ) {
            // Valeur différente du droit demandé : GLPI refuse.
            $contract->right = 0;
        }
    }

    /**
     * Hook « pre_item_add » sur Contract.
     *
     * @param Contract $contract
     *
     * @return void
     */
    public static function preAdd($contract): void
    {
        if ($contract instanceof Contract && $contract->input !== false && self::isLimited()) {
            Session::addMessageAfterRedirect(__('Your profile only sees the contracts you are in charge of: ask an administrator to create this one.', 'custombranding'), false, ERROR);
            $contract->input = false;
        }
    }

    // ---------------------------------------------------------------------------------------
    // Écrans sans point d'accroche
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « post_init » : écoute la réponse des pages qui nomment des contrats.
     *
     * @return void
     */
    public static function postInit(): void
    {
        /** @var \Glpi\Kernel\Kernel|null $kernel */
        global $kernel;

        if (PHP_SAPI !== 'cli' && is_object($kernel) && self::isLimited()) {
            $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.response', [self::class, 'onResponse']);
        }
    }

    /**
     * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
     *
     * @return void
     */
    public static function onResponse($event): void
    {
        $path   = PluginCustombrandingToolbox::normalizePath($event->getRequest()->getPathInfo());
        $is_tab = in_array($path, self::TAB_PAGES, true);
        if (!$event->isMainRequest() || (!$is_tab && preg_match(self::SEARCH_PAGES, $path) !== 1)) {
            return;
        }

        $response = $event->getResponse();
        $html     = $response->getContent();
        if (is_string($html) && $html !== '') {
            $response->setContent($is_tab ? self::filterPage($html) : self::filterCriteria($html));
        }
    }

    /**
     * Onglet ou action groupée, sans les contrats des autres.
     *
     * @param string $html
     *
     * @return string
     */
    public static function filterPage(string $html): string
    {
        $own  = null;
        $html = self::filterRows(self::removeHomeCounters($html));
        return self::replaceSelects($html, self::FIELDS, static function (string $select) use (&$own): string {
            $own = $own ?? self::getOwnIds();
            return self::filterSelect($select, $own, true);
        });
    }

    /**
     * Page de recherche : critère « Contrat » sans les contrats des autres.
     *
     * @param string $html
     *
     * @return string
     */
    public static function filterCriteria(string $html): string
    {
        return self::replaceSelects($html, self::CRITERIA, static function (string $select): string {
            return self::isContractList($select) ? self::filterSelect($select, self::getOwnIds(), false) : $select;
        });
    }

    /**
     * Onglets « Contrats » : lignes des contrats des autres retirées.
     *
     * @param string $html
     *
     * @return string
     */
    private static function filterRows(string $html): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $pattern = '#<tr\b(?=[^>]*\bdata-itemtype="(' . implode('|', self::LINKS) . ')")(?=[^>]*\bdata-id="(\d+)")[^>]*>.*?</tr>#s';
        if (!preg_match_all($pattern, $html, $rows, PREG_SET_ORDER)) {
            return $html;
        }

        $links = [];
        foreach ($rows as [, $class, $id]) {
            $links[$class][] = (int) $id;
        }
        $kept = [];
        foreach ($links as $class => $ids) {
            $found = $DB->request([
                'SELECT' => 'id',
                'FROM'   => $class::getTable(),
                'WHERE'  => ['id' => $ids, 'contracts_id' => new \Glpi\DBAL\QuerySubQuery(self::ownContracts())],
            ]);
            foreach ($found as $row) {
                $kept[$class][(int) $row['id']] = true;
            }
        }

        $html = (string) preg_replace_callback($pattern, static function (array $row) use ($kept): string {
            return isset($kept[$row[1]][(int) $row[2]]) ? $row[0] : self::REMOVED;
        }, $html);
        return self::cleanTables($html);
    }

    /**
     * Tableau dont toutes les lignes ont été retirées : remplacé par le message de GLPI.
     *
     * @param string $html
     *
     * @return string
     */
    private static function cleanTables(string $html): string
    {
        while (($mark = strpos($html, self::REMOVED)) !== false) {
            $start = strrpos(substr($html, 0, $mark), '<table');
            $end   = strpos($html, '</table>', $mark);
            if ($start === false || $end === false) {
                return str_replace(self::REMOVED, '', $html);
            }
            $end  += strlen('</table>');
            $table = str_replace(self::REMOVED, '', substr($html, $start, $end - $start));
            if (strpos($table, 'data-itemtype="') === false) {
                $table = '<div class="alert alert-info">' . PluginCustombrandingToolbox::e(__('No results found')) . '</div>';
            }
            $html = substr($html, 0, $start) . $table . substr($html, $end);
        }
        return $html;
    }

    /**
     * @param string   $html
     * @param string   $name    nom des listes déroulantes visées (expression régulière)
     * @param callable $replace liste (HTML) => liste à afficher
     *
     * @return string
     */
    private static function replaceSelects(string $html, string $name, callable $replace): string
    {
        return (string) preg_replace_callback(
            '#<select\b[^>]*\bname=(["\'])' . $name . '\1[^>]*>.*?</select>#s',
            static function (array $select) use ($replace): string {
                return $replace($select[0]);
            },
            $html
        );
    }

    /**
     * Liste déroulante sans les contrats des autres.
     *
     * @param string           $html
     * @param array<int, true> $own
     * @param bool             $keep_selected garder le contrat déjà choisi, fixé par un gabarit de ticket
     *
     * @return string
     */
    private static function filterSelect(string $html, array $own, bool $keep_selected): string
    {
        $html = (string) preg_replace_callback(
            '#<option\b([^>]*)>.*?</option>#s',
            static function (array $option) use ($own, $keep_selected): string {
                $is_other = preg_match('#\bvalue=["\'](\d+)["\']#', $option[1], $id) === 1
                    && (int) $id[1] > 0
                    && !isset($own[(int) $id[1]])
                    && !($keep_selected && preg_match('#\bselected\b#', $option[1]) === 1);
                return $is_other ? '' : $option[0];
            },
            $html
        );
        // Entités qui n'ont plus de contrat à proposer.
        return (string) preg_replace('#<optgroup\b[^>]*>\s*</optgroup>#', '', $html);
    }

    /**
     * La valeur d'un critère porte le même nom de champ pour tous les types : une liste de
     * contrats se reconnaît à ses choix, tous au nom du contrat de même identifiant.
     *
     * @param string $select
     *
     * @return bool
     */
    private static function isContractList(string $select): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $labels = [];
        preg_match_all('#<option\b[^>]*\bvalue=["\'](\d+)["\'][^>]*>(.*?)</option>#s', $select, $options, PREG_SET_ORDER);
        foreach ($options as [, $id, $label]) {
            if ((int) $id > 0) {
                $labels[(int) $id] = trim(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        if ($labels === []) {
            return false;
        }

        $names = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Contract::getTable(), 'WHERE' => ['id' => array_keys($labels)]]) as $row) {
            $names[(int) $row['id']] = trim((string) $row['name']);
        }
        foreach ($labels as $id => $label) {
            // Un contrat sans nom est affiché avec son identifiant : « (12) ».
            $start = ($names[$id] ?? '') !== '' ? $names[$id] : '(' . $id . ')';
            if (!isset($names[$id]) || strpos($label, $start) !== 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * Accueil, « Vue globale » : les contrats qui expirent y sont comptés sans la restriction.
     * La carte est retirée, la liste des contrats donne les mêmes informations.
     *
     * @param string $html
     *
     * @return string
     */
    private static function removeHomeCounters(string $html): string
    {
        $link = strpos($html, '/front/contract.php?reset=reset"');
        if ($link === false) {
            return $html;
        }
        $start = strrpos(substr($html, 0, $link), '<div class="card">');
        $end   = strpos($html, '</ul>', $link);
        $end   = $end === false ? false : strpos($html, '</div>', $end);
        return $start === false || $end === false
            ? $html
            : substr($html, 0, $start) . substr($html, $end + strlen('</div>'));
    }
}
