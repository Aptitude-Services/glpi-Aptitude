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
 * Marque blanche (espace client, GLPI 12) : un compte client ne voit pas les identifiants
 * internes, dont la numérotation renseigne sur notre activité. Un ticket porte à la place une
 * référence propre à l'entité (PluginCustombrandingTicketref).
 *
 *  - recherche, listes, exports : la colonne « ID » des tickets devient « Référence », celle des
 *    autres types est retirée ;
 *  - titres et fiches : « Titre - ID 42 » devient « Titre - T-00042 » pour un ticket, « Titre »
 *    pour le reste ; tableaux de tickets liés, liens et listes déroulantes de même ;
 *  - historique : sans identifiants, à l'écran comme dans l'export ;
 *  - courriels : « [GLPI T-00042] » en objet au lieu de « [GLPI #0000042] ».
 *
 * L'identifiant reste dans les adresses des pages (« …?id=42 ») : GLPI en a besoin.
 * Notre équipe voit l'identifiant et la référence, « Titre (42 · T-00042) » sur la fiche.
 */
class PluginCustombrandingIdprivacy
{
    /** Option de recherche « Référence client » des tickets, pour notre équipe. */
    public const REFERENCE_OPTION = 7321;

    private const SESSION_KEY = 'custombranding_ids_visible';

    private const TICKET_PAGE = '#/front/ticket\.form\.php$#';

    /** Texte de GLPI pour « nom - ID identifiant ». */
    private const GLPI_TITLE = '%1$s - ID %2$d';

    /** @var bool|null */
    private static $active = null;

    public static function isActive(): bool
    {
        if (self::$active === null) {
            self::$active = PluginCustombrandingToolbox::isGlpi12OrLater()
                && PluginCustombrandingClientaccount::isClient();
        }
        return self::$active;
    }

    /**
     * À chaque page et au changement de profil : préférence « Afficher les ID » sans effet.
     *
     * @return void
     */
    public static function applyToSession(): void
    {
        self::$active = null;

        if (self::isActive()) {
            if (!isset($_SESSION[self::SESSION_KEY])) {
                $_SESSION[self::SESSION_KEY] = $_SESSION['glpiis_ids_visible'] ?? 0;
            }
            $_SESSION['glpiis_ids_visible'] = 0;
        } elseif (isset($_SESSION[self::SESSION_KEY])) {
            $_SESSION['glpiis_ids_visible'] = $_SESSION[self::SESSION_KEY];
            unset($_SESSION[self::SESSION_KEY]);
        }
    }

    /**
     * Hook « post_init ».
     *
     * @return void
     */
    public static function postInit(): void
    {
        global $kernel;

        if (Session::getLoginUserID() === false) {
            return;
        }
        self::adaptTitles();

        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (self::isActive()) {
            $types = PluginCustombrandingSearchoptions::getListedTypes();
            if ($types !== null) {
                self::replaceOptions($types);
            }
        } elseif (preg_match(self::TICKET_PAGE, $path) !== 1) {
            return;
        }
        if ($kernel instanceof \Glpi\Kernel\Kernel) {
            $kernel->getContainer()->get('event_dispatcher')->addListener('kernel.response', [self::class, 'onResponse'], 10);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Titres
    // ---------------------------------------------------------------------------------------

    /**
     * Titre des fiches : GLPI l'écrit avec un texte traduit, remplacé le temps de la page.
     *
     * @return void
     */
    private static function adaptTitles(): void
    {
        global $TRANSLATE;

        $path      = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $id        = $_GET['id'] ?? null;
        $reference = preg_match(self::TICKET_PAGE, $path) === 1 && is_numeric($id)
            ? PluginCustombrandingTicketref::get((int) $id)
            : '';
        if ($reference === '' && !self::isActive()) {
            return;
        }

        try {
            $title    = self::isActive() ? '%1$s' : __(self::GLPI_TITLE);
            $messages = $TRANSLATE->getAllMessages('glpi', $TRANSLATE->getLocale());
            if ($messages instanceof ArrayObject) {
                $messages[self::GLPI_TITLE] = $title . ($reference !== '' ? ' - ' . $reference : '');
            }
        } catch (\Throwable $e) {
            trigger_error(sprintf('Custom Branding : titre des fiches non adapté : %s', $e->getMessage()), E_USER_WARNING);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Recherche
    // ---------------------------------------------------------------------------------------

    /**
     * Options d'identifiant d'un type. Un type sans nom garde la sienne : sa liste n'aurait plus
     * de première colonne.
     *
     * @param string $itemtype
     * @param array  $options
     *
     * @return int[]
     */
    private static function idOptions(string $itemtype, array $options): array
    {
        $table    = $itemtype === 'AllAssets' ? 'asset_types' : $itemtype::getTable();
        $ids      = [];
        $has_name = false;
        foreach ($options as $id => $option) {
            if (!is_numeric($id) || !is_array($option) || ($option['table'] ?? '') !== $table) {
                continue;
            }
            if (($option['field'] ?? '') === 'id' && !isset($option['computation'])) {
                $ids[] = (int) $id;
            }
            $has_name = $has_name || in_array($option['field'] ?? '', ['name', 'completename'], true);
        }
        return $has_name ? $ids : [];
    }

    /**
     * GLPI construit les options d'un type (fonction « getAddSearchOptionsNew ») : celle de
     * l'identifiant n'est plus proposée.
     *
     * @param mixed $itemtype
     *
     * @return void
     */
    public static function excludeOptions($itemtype): void
    {
        if (
            is_string($itemtype)
            && $itemtype !== Ticket::class
            && is_a($itemtype, CommonDBTM::class, true)
            && self::isActive()
        ) {
            PluginCustombrandingSearchoptions::exclude($itemtype, self::idOptions($itemtype, (new $itemtype())->searchOptions()));
        }
    }

    /**
     * Option « Référence client » des tickets pour notre équipe.
     *
     * @param mixed $itemtype
     *
     * @return array
     */
    public static function addedOptions($itemtype): array
    {
        if ($itemtype !== Ticket::class || self::isActive() || !PluginCustombrandingTicketref::isReady()) {
            return [];
        }
        return [
            [
                'id'            => self::REFERENCE_OPTION,
                'table'         => Ticket::getTable(),
                'field'         => 'id',
                'name'          => __('Client reference', 'custombranding'),
                'datatype'      => 'string',
                'searchtype'    => ['contains', 'notcontains'],
                'massiveaction' => false,
                'computation'   => PluginCustombrandingTicketref::getComputation(),
            ],
        ];
    }

    /**
     * Hook « pre_item_list » : page de liste.
     *
     * @param mixed $params ['itemtype' => type listé]
     *
     * @return void
     */
    public static function preItemList($params): void
    {
        $itemtype = is_array($params) ? ($params['itemtype'] ?? null) : null;
        if (is_string($itemtype) && self::isActive()) {
            self::replaceOptions([$itemtype]);
        }
    }

    /**
     * Options de l'identifiant retirées ; celle des tickets devient leur référence. Les tickets,
     * changements et problèmes sont toujours adaptés : ils servent de critères dans les listes
     * de matériels.
     *
     * @param string[] $itemtypes
     *
     * @return void
     */
    private static function replaceOptions(array $itemtypes): void
    {
        foreach (array_unique(array_merge($itemtypes, [Ticket::class, Change::class, Problem::class])) as $itemtype) {
            PluginCustombrandingSearchoptions::edit($itemtype, static function (array $options) use ($itemtype): array {
                foreach (self::idOptions($itemtype, $options) as $id) {
                    if ($itemtype === Ticket::class && PluginCustombrandingTicketref::isReady()) {
                        $options[$id]['name']        = __('Reference', 'custombranding');
                        $options[$id]['datatype']    = 'string';
                        $options[$id]['searchtype']  = ['contains', 'notcontains'];
                        $options[$id]['computation'] = PluginCustombrandingTicketref::getComputation();
                    } else {
                        unset($options[$id]);
                    }
                }
                return $options;
            });
        }
    }

    // ---------------------------------------------------------------------------------------
    // Réponse envoyée au navigateur
    // ---------------------------------------------------------------------------------------

    /**
     * Page, onglet, liste déroulante ou export demandés par un compte client ; fiche d'un
     * ticket pour notre équipe.
     *
     * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
     *
     * @return void
     */
    public static function onResponse($event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        $content  = $response->getContent();
        if (!is_string($content) || $content === '') {
            return; // fichier, réponse en flux
        }

        try {
            $request = $event->getRequest();
            $query   = $request->query->all();
            $input   = $request->request->all() + $query;
            $id      = $query['id'] ?? null;
            $type    = strtolower((string) $response->headers->get('Content-Type', 'text/html'));
            if (!self::isActive()) {
                $clean = is_numeric($id) && strpos($type, 'text/html') !== false
                    ? self::cleanTicketName($content, (int) $id, $id . ' · ')
                    : $content;
            } elseif ($request->getPathInfo() === '/front/log/export.php') {
                $clean = self::cleanHistoryExport($content);
            } elseif (strpos($type, 'json') !== false) {
                $clean = self::cleanJson($content, is_string($input['itemtype'] ?? null) ? $input['itemtype'] : '');
            } elseif (strpos($type, 'text/html') !== false) {
                $clean = self::cleanHtml($content, $id);
                if (
                    is_numeric($id)
                    && ($request->getPathInfo() === '/front/ticket.form.php' || ($query['_itemtype'] ?? null) === Ticket::class)
                ) {
                    $clean = self::cleanTicketName($clean, (int) $id);
                }
            } else {
                return;
            }
            if ($clean !== $content) {
                $response->setContent($clean);
                if ($response->headers->has('Content-Length')) {
                    $response->headers->set('Content-Length', (string) strlen($clean));
                }
            }
        } catch (\Throwable $e) {
            trigger_error(sprintf('Custom Branding : identifiants non retirés de la page : %s', $e->getMessage()), E_USER_WARNING);
        }
    }

    /**
     * @param string $html
     * @param mixed  $id   identifiant dans l'adresse de la page
     *
     * @return string
     */
    public static function cleanHtml(string $html, $id = null): string
    {
        // Titre de l'onglet du navigateur : GLPI y ajoute l'identifiant de l'adresse.
        if (is_numeric($id)) {
            $html = self::replace(
                '#(<title>[^<]*?) - ' . (int) $id . '(?=\s*(?: - [^<]*)?</title>)#',
                static function (array $m): string {
                    return $m[1];
                },
                $html
            );
        }

        $html = self::cleanLinks($html);

        // Tableaux de tickets, changements et problèmes (onglets « Tickets » d'une fiche…) :
        // la première colonne est l'identifiant, repris dans le lien de la ligne.
        $html = self::cleanItilTables($html);

        return self::cleanHistory($html);
    }

    /** Chaque tableau est découpé sans expression : un grand tableau dépasse les limites de PCRE. */
    private static function cleanItilTables(string $html): string
    {
        $result = '';
        $offset = 0;
        while (preg_match('#<table\b#', $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $end   = strpos($html, '</table>', $start);
            if ($end === false) {
                break;
            }
            $end   += strlen('</table>');
            $table  = substr($html, $start, $end - $start);
            if (preg_match('#/(?:ticket|change|problem)\.form\.php\?id=\d#', $table) === 1) {
                $table = self::cleanItilTable($table);
            }
            $result .= substr($html, $offset, $start - $offset) . $table;
            $offset  = $end;
        }
        return $result . substr($html, $offset);
    }

    /**
     * Fiche d'un ticket : « Titre (42) » dans l'en-tête.
     *
     * @param string $html
     * @param int    $tickets_id
     * @param string $prefix     texte avant la référence
     *
     * @return string
     */
    public static function cleanTicketName(string $html, int $tickets_id, string $prefix = ''): string
    {
        $reference = PluginCustombrandingTicketref::get($tickets_id);
        if ($prefix !== '' && $reference === '') {
            return $html;
        }
        return self::replace(
            '#\s*\(' . $tickets_id . '\)(?=\s*<)#',
            static function () use ($reference, $prefix): string {
                return $reference !== '' ? ' (' . $prefix . $reference . ')' : '';
            },
            $html
        );
    }

    /**
     * Liens « Titre (42) » vers la fiche 42, et tickets liés (sans lien si le compte n'y a pas
     * accès).
     *
     * @param string $html
     *
     * @return string
     */
    private static function cleanLinks(string $html): string
    {
        $html = self::replace(
            '#(<span class="col-9 overflow-hidden text-nowrap text-muted">(?:(?!\(\d+\)\s*</span>\s*</div>).)*?)\(\d+\)(?=\s*</span>\s*</div>)#s',
            static function (array $m): string {
                return $m[1];
            },
            $html
        );
        return self::replace(
            '#(<a\b[^>]*?/(\w+)\.form\.php\?id=(\d+)\b[^>]*>(?:(?!</a>|\(\3\)).)*?)\s*\(\3\)(\s*</a>)#s',
            static function (array $m): string {
                $reference = $m[2] === 'ticket' ? PluginCustombrandingTicketref::get((int) $m[3]) : '';
                return $m[1] . ($reference !== '' ? ' (' . $reference . ')' : '') . $m[4];
            },
            $html
        );
    }

    private static function cleanItilTable(string $table): string
    {
        $has_ids = false;
        $table   = self::replace(
            '#(<tr\b[^>]*>(?:\s*<td style="width: 10px">(?:(?!</td>).)*</td>)?\s*<td\b[^>]*>\s*)(\d+)(\s*</td>(?:(?!</tr>).)*?/(ticket|change|problem)\.form\.php\?id=\2\b)#s',
            static function (array $m) use (&$has_ids): string {
                $has_ids = true;
                return $m[1] . ($m[4] === 'ticket' ? PluginCustombrandingTicketref::get((int) $m[2]) : '') . $m[3];
            },
            $table
        );
        if ($has_ids) {
            $table = self::replace(
                '#(<th\b[^>]*>(?:\s|<(?!/th)[^>]*>)*)' . preg_quote(htmlescape(__('ID')), '#') . '(?=\s*<)#',
                static function (array $m): string {
                    return $m[1] . htmlescape(__('Reference', 'custombranding'));
                },
                $table
            );
        }
        return $table;
    }

    /**
     * Onglet « Historique » : numéro de chaque ligne, et identifiant que GLPI ajoute aux noms
     * (« Dupont Marie (43) »). Les lignes qui citent une entité, ou le
     * coût, le fournisseur ou le responsable d'un contrat, sont retirées.
     *
     * @param string $html
     *
     * @return string
     */
    private static function cleanHistory(string $html): string
    {
        $count = 0;
        $html  = self::replace(
            '#(<tr>\s*)<td>\d+</td>(\s*<td>[^<]*</td>\s*<td>)([^<]*)(</td>\s*<td>)([^<]*)(</td>\s*<td colspan="2" style="width: 60%">)(.*?)(</td>\s*</tr>)#s',
            static function (array $m) use (&$count): string {
                $count++;
                $field = self::toText($m[5]);
                if (
                    PluginCustombrandingEntityprivacy::isEntityHistory($field, self::toText($m[7]))
                    || PluginCustombrandingContractprivacy::isClosedHistory($field, self::toText($m[7]))
                ) {
                    return '';
                }
                return $m[1] . '<td></td>' . $m[2] . self::removeIds($m[3]) . $m[4] . $m[5] . $m[6]
                    . self::removeIds($m[7]) . $m[8];
            },
            $html
        );
        if ($count > 0) {
            $html = str_replace('<th>' . htmlescape(__('ID')) . '</th>', '<th></th>', $html);
        }
        return $html;
    }

    private static function toText(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Identifiants entre parenthèses dans un texte de l'historique (« Salle A (3) » → « Salle A »). */
    private static function removeIds(string $text): string
    {
        return preg_replace('#\s*\(\d+\)#', '', $text) ?? $text;
    }

    /**
     * Export de l'historique : comme l'onglet, sans la colonne « ID ».
     *
     * @param string $csv
     *
     * @return string
     */
    public static function cleanHistoryExport(string $csv): string
    {
        $bom       = strncmp($csv, "\xEF\xBB\xBF", 3) === 0 ? "\xEF\xBB\xBF" : '';
        $delimiter = $_SESSION['glpicsv_delimiter'] ?? ';';
        $input     = fopen('php://temp', 'r+');
        $output    = fopen('php://temp', 'r+');
        fwrite($input, substr($csv, strlen($bom)));
        rewind($input);
        while (($row = fgetcsv($input, 0, $delimiter, '"', '')) !== false) {
            array_shift($row);
            $row = array_map('strval', $row);
            // Date, utilisateur, champ, modification.
            if (
                PluginCustombrandingEntityprivacy::isEntityHistory($row[2] ?? '', self::toText($row[3] ?? ''))
                || PluginCustombrandingContractprivacy::isClosedHistory($row[2] ?? '', self::toText($row[3] ?? ''))
            ) {
                continue;
            }
            $row = array_map(static function ($cell): string {
                return self::removeIds($cell);
            }, $row);
            fputcsv($output, $row, $delimiter, '"', '');
        }
        rewind($output);
        return $bom . (string) stream_get_contents($output);
    }

    /**
     * Listes déroulantes (« Titre - 42 ») et réponses qui contiennent des liens.
     *
     * @param string $json
     * @param string $itemtype type des éléments d'une liste déroulante
     *
     * @return string
     */
    public static function cleanJson(string $json, string $itemtype): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $clean = self::cleanJsonValue($data, $itemtype);
        // Décodé en tableaux, un objet JSON vide deviendrait une liste : inchangé, rien n'est réécrit.
        return $clean === $data ? $json : (string) json_encode($clean);
    }

    /**
     * @param mixed  $value
     * @param string $itemtype
     *
     * @return mixed
     */
    private static function cleanJsonValue($value, string $itemtype)
    {
        if (is_string($value)) {
            return strpos($value, '.form.php?id=') !== false ? self::cleanLinks($value) : $value;
        }
        if (!is_array($value)) {
            return $value;
        }

        $id = $value['id'] ?? null;
        if (isset($value['text']) && is_scalar($id) && (int) $id > 0 && (string) (int) $id === (string) $id) {
            $reference = $itemtype === Ticket::class ? PluginCustombrandingTicketref::get((int) $id) : '';
            foreach (['text', 'title', 'selection_text'] as $key) {
                if (isset($value[$key]) && is_string($value[$key])) {
                    $value[$key] = preg_replace(
                        '#\s*(?: - ' . (int) $id . '|\(' . (int) $id . '\))$#',
                        $reference !== '' ? ' - ' . $reference : '',
                        $value[$key]
                    ) ?? $value[$key];
                }
            }
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::cleanJsonValue($child, $itemtype);
        }
        return $value;
    }

    private static function replace(string $pattern, callable $callback, string $subject): string
    {
        $result = preg_replace_callback($pattern, $callback, $subject);
        if ($result === null) {
            trigger_error('Custom Branding : identifiants non retirés : ' . preg_last_error_msg(), E_USER_WARNING);
            return $subject;
        }
        return $result;
    }

    // ---------------------------------------------------------------------------------------
    // Courriels
    // ---------------------------------------------------------------------------------------

    /**
     * Hook « item_get_datas » : balise « ##ticket.reference## » pour tous ; pour un destinataire
     * client, « ##ticket.id## » donne la référence et les autres identifiants sont vides.
     *
     * @param mixed $target
     *
     * @return void
     */
    public static function cleanNotification($target): void
    {
        if (!$target instanceof NotificationTarget || !$target->obj instanceof CommonITILObject) {
            return;
        }
        if ($target->obj instanceof Ticket && !$target->obj->isNewItem()) {
            $target->data['##ticket.reference##']      = PluginCustombrandingTicketref::get((int) $target->obj->getID());
            $target->data['##lang.ticket.reference##'] = __('Reference', 'custombranding');
        }
        if (PluginCustombrandingClientaccount::isClientRecipient($target)) {
            self::replaceIdTags($target->data);
        }
    }

    private static function replaceIdTags(array &$data): void
    {
        foreach ($data as $tag => &$value) {
            if (is_array($value)) {
                self::replaceIdTags($value);
            } elseif (preg_match('/^##(?!lang\.)(?:[a-z_]+\.)*?([a-z_]+)\.id##$/i', (string) $tag, $match) === 1) {
                $value = in_array(strtolower($match[1]), ['ticket', 'linkedticket'], true)
                    ? PluginCustombrandingTicketref::get((int) $value)
                    : '';
            } elseif (preg_match('/^##lang\.(?:linked)?ticket\.id##$/i', (string) $tag) === 1) {
                $value = __('Reference', 'custombranding');
            }
        }
    }

    /**
     * Hook « pre_item_add » sur QueuedNotification : préfixe de l'objet, « [GLPI #0000042] »
     * pour notre équipe et « [GLPI T-00042] » pour un client.
     *
     * Une réponse est rattachée à son ticket par les en-têtes du courriel (« In-Reply-To »,
     * « References »), que GLPI lit avant l'objet. La référence n'a volontairement pas la forme
     * « #0000042 » : GLPI la prendrait pour l'identifiant d'un autre ticket.
     *
     * @param mixed $item
     *
     * @return void
     */
    public static function cleanSubject($item): void
    {
        $input = $item instanceof QueuedNotification ? $item->input : null;
        if (
            !is_array($input)
            || !is_string($input['itemtype'] ?? null)
            || !is_a($input['itemtype'], CommonITILObject::class, true)
            || !PluginCustombrandingTicketref::isReady()
            || preg_match('/^(\[[^\]]*?)\s#\d{7,}\]/', (string) ($input['name'] ?? ''), $match) !== 1
            || !PluginCustombrandingClientaccount::isClientAddress((string) ($input['recipient'] ?? ''))
        ) {
            return;
        }

        $reference = is_a($input['itemtype'], Ticket::class, true)
            ? PluginCustombrandingTicketref::get((int) ($input['items_id'] ?? 0))
            : '';
        $prefix = $match[1] . ($reference !== '' ? ' ' . $reference : '') . ']';

        $item->input['name'] = $prefix . substr($input['name'], strlen($match[0]));
        if (is_string($input['body_html'] ?? null)) {
            // L'objet est repris dans la balise <title> du message.
            $item->input['body_html'] = str_replace(htmlescape($match[0]), htmlescape($prefix), $input['body_html']);
        }
    }
}
