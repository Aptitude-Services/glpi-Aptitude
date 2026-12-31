<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonDBTM;
use CommonGLPI;
use CommonITILObject;
use Contract;
use Dropdown;
use Entity;
use Glpi\DBAL\QueryExpression;
use Glpi\Search\Provider\SQLProvider;
use Html;
use Log;
use NotificationEvent;
use Session;
use Ticket;
use User;

/**
 * Rapport d'intervention : curatif, préventif ou trimestriel (une seule table).
 *
 * - Ce que l'application connaît est repris automatiquement (Builder, Quarterly).
 * - Le reste est saisi par le rédacteur, rangé dans le JSON `data` (Schema).
 * - À la soumission, les données automatiques sont copiées dans `data.snapshot` : le
 *   valideur relit exactement ce que l'intervenant a soumis. À la validation, une
 *   empreinte SHA-256 est calculée et le rapport est verrouillé.
 *
 * Circuit : Brouillon → Soumis → Validé par le supérieur et envoyé aussitôt au client
 *                              ↘ À corriger (motif obligatoire).
 *
 * Rien n'attend le client : la validation du supérieur clôt le ticket résolu du rapport
 * curatif (closeSolvedTicket()), et un ticket résolu plus tard est clos aussitôt
 * (closeOnSolve()).
 *
 * Le client voit un rapport envoyé dans l'onglet « Rapport curatif » de son ticket et dans
 * son menu « Rapports », ou par son lien personnel reçu par e-mail (front/ack.php). Il peut
 * en confirmer la réception (droit ACKNOWLEDGE), sans que rien n'en dépende.
 */
class Report extends CommonDBTM
{
    public static string $rightname = 'plugin_rapport_report';

    public bool $dohistory = true;

    /** Champs volumineux ou techniques exclus de l'historique. */
    public array $history_blacklist = ['data', 'ack_token', 'date_mod'];

    // Droits spécifiques (en plus de Lire / Modifier / Créer / Supprimer / Purger).
    public const VALIDATE    = 1024; // valider ou renvoyer en correction (Managers / Admins)
    public const SEND        = 2048; // envoyer au client
    public const ACKNOWLEDGE = 4096; // confirmer la réception (utilisateurs clients)

    public const TYPE_CURATIF     = 'curatif';
    public const TYPE_PREVENTIF   = 'preventif';
    public const TYPE_TRIMESTRIEL = 'trimestriel';

    public const STATUS_DRAFT     = 1;
    public const STATUS_SUBMITTED = 2;
    public const STATUS_VALIDATED = 3;
    public const STATUS_SENT      = 4;
    public const STATUS_TO_FIX    = 6;

    /** Statuts visibles par un utilisateur client. */
    public const CLIENT_VISIBLE_STATUSES = [self::STATUS_SENT];

    /** Option de recherche « Type » (filtre des listes du menu Rapports). */
    public const SEARCH_OPTION_TYPE = 3;

    /** Codes des types dans les références. */
    private const TYPE_CODES = [
        self::TYPE_CURATIF     => 'CUR',
        self::TYPE_PREVENTIF   => 'PRV',
        self::TYPE_TRIMESTRIEL => 'TRI',
    ];

    /** Mise à jour interne du circuit : contourne le verrou de saisie. */
    private bool $workflow_update = false;

    // ------------------------------------------------------------------
    // Libellés
    // ------------------------------------------------------------------

    public static function getTypeName($nb = 0)
    {
        return _n('Rapport', 'Rapports', $nb, 'rapport');
    }

    public static function getIcon()
    {
        return 'ti ti-report';
    }

    /** @return array<string, string> */
    public static function getTypes(): array
    {
        return [
            self::TYPE_CURATIF     => __('Curatif', 'rapport'),
            self::TYPE_PREVENTIF   => __('Préventif', 'rapport'),
            self::TYPE_TRIMESTRIEL => __('Trimestriel', 'rapport'),
        ];
    }

    /** @return array<string, string> */
    public static function getDocumentTitles(): array
    {
        return [
            self::TYPE_CURATIF     => __('Rapport d\'intervention curative', 'rapport'),
            self::TYPE_PREVENTIF   => __('Rapport de maintenance préventive', 'rapport'),
            self::TYPE_TRIMESTRIEL => __('Rapport trimestriel de service', 'rapport'),
        ];
    }

    /** @return array<int, string> */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_DRAFT     => __('Brouillon', 'rapport'),
            self::STATUS_SUBMITTED => __('À valider', 'rapport'),
            self::STATUS_TO_FIX    => __('À corriger', 'rapport'),
            self::STATUS_VALIDATED => __('Validé', 'rapport'),
            self::STATUS_SENT      => __('Envoyé au client', 'rapport'),
        ];
    }

    /**
     * @param string $client_decision rapport signé par le client avant la 2.4 : sa décision
     *                                (Signature::DECISION_*), sinon ''
     */
    public static function statusBadge(int $status, bool $received = false, string $client_decision = ''): string
    {
        $colors = [
            self::STATUS_DRAFT     => 'bg-secondary',
            self::STATUS_SUBMITTED => 'bg-warning',
            self::STATUS_TO_FIX    => 'bg-danger',
            self::STATUS_VALIDATED => 'bg-info',
            self::STATUS_SENT      => 'bg-primary',
        ];
        $html = sprintf(
            '<span class="badge %s text-white">%s</span>',
            $colors[$status] ?? 'bg-secondary',
            htmlescape(self::getStatuses()[$status] ?? '')
        );
        if ($client_decision === Signature::DECISION_RESERVATIONS) {
            $html .= ' <span class="badge bg-warning text-white">' . htmlescape(__('Signé avec réserves', 'rapport')) . '</span>';
        } elseif ($client_decision !== '') {
            $html .= ' <span class="badge bg-success text-white">' . htmlescape(__('Signé par le client', 'rapport')) . '</span>';
        } elseif ($received) {
            $html .= ' <span class="badge bg-success text-white">' . htmlescape(__('Réception confirmée', 'rapport')) . '</span>';
        }
        return $html;
    }

    /** Décision du client qui a signé avant la 2.4 (Signature::DECISION_*), sinon ''. */
    public static function clientDecisionFor(int $reports_id): string
    {
        $row = Signature::active($reports_id, Signature::ROLE_CLIENT);
        return $row !== null ? (string) $row['decision'] : '';
    }

    // ------------------------------------------------------------------
    // Droits
    // ------------------------------------------------------------------

    public function getRights($interface = 'central')
    {
        if ($interface === 'helpdesk') {
            return [
                READ              => __('Read'),
                self::ACKNOWLEDGE => __('Confirmer la réception', 'rapport'),
            ];
        }
        $rights = parent::getRights($interface);
        $rights[self::VALIDATE]    = __('Valider', 'rapport');
        $rights[self::SEND]        = __('Envoyer au client', 'rapport');
        $rights[self::ACKNOWLEDGE] = __('Confirmer la réception', 'rapport');
        return $rights;
    }

    /**
     * Membre de l'équipe (rédaction, validation ou envoi) : voit tous les rapports
     * de ses entités. Sinon, c'est un utilisateur client : il ne voit que les
     * rapports envoyés (un supérieur voit aussi ceux de ses ingénieurs).
     */
    public static function isTeamMember(): bool
    {
        return Session::haveRightsOr(self::$rightname, [CREATE, UPDATE, self::VALIDATE, self::SEND]);
    }

    public function isEditableStatus(): bool
    {
        return in_array((int) ($this->fields['status'] ?? 0), [self::STATUS_DRAFT, self::STATUS_TO_FIX], true);
    }

    public function isFrozen(): bool
    {
        return in_array((int) ($this->fields['status'] ?? 0), [self::STATUS_VALIDATED, self::STATUS_SENT], true);
    }

    /** Données automatiques figées : depuis la soumission. */
    public function hasFrozenSnapshot(): bool
    {
        return in_array((int) ($this->fields['status'] ?? 0), [self::STATUS_SUBMITTED, self::STATUS_VALIDATED, self::STATUS_SENT], true);
    }

    public function isAuthor(): bool
    {
        return (int) ($this->fields['users_id'] ?? 0) === (int) Session::getLoginUserID();
    }

    public function isReceived(): bool
    {
        return !empty($this->fields['date_received']);
    }

    /** Supérieur hiérarchique du rédacteur (fiche utilisateur), 0 s'il n'est pas renseigné. */
    private function authorSupervisor(): int
    {
        $author = new User();
        return $author->getFromDB((int) $this->fields['users_id'])
            ? (int) ($author->fields['users_id_supervisor'] ?? 0)
            : 0;
    }

    /** L'utilisateur connecté est le supérieur hiérarchique du rédacteur. */
    public function isAuthorSupervisor(): bool
    {
        $supervisor = $this->authorSupervisor();
        return $supervisor > 0 && $supervisor === (int) Session::getLoginUserID();
    }

    /**
     * Un rapport n'est visible que depuis sa propre entité ou une entité parente. Celui qui n'a
     * pas de client final parle de tous les clients de l'ESN : aucun d'eux ne doit le voir. La
     * colonne « is_recursive » des rapports déjà créés n'est donc plus lue.
     */
    public function maybeRecursive()
    {
        return false;
    }

    public function canViewItem(): bool
    {
        if (!parent::canViewItem()) {
            return false;
        }
        return self::isTeamMember()
            || in_array((int) $this->fields['status'], self::CLIENT_VISIBLE_STATUSES, true)
            || $this->isAuthorSupervisor();
    }

    /** Créer / modifier : le rédacteur, ou un Manager/Admin ; seulement en Brouillon ou À corriger. */
    public function canEditContent(): bool
    {
        if (!$this->isEditableStatus() || !$this->checkEntity()) {
            return false;
        }
        return ($this->isAuthor() && Session::haveRight(self::$rightname, UPDATE))
            || Session::haveRight(self::$rightname, self::VALIDATE);
    }

    public function canUpdateItem(): bool
    {
        return $this->canEditContent();
    }

    public function canPurgeItem(): bool
    {
        return $this->isEditableStatus() && parent::canPurgeItem();
    }

    /** Valider / demander une correction : le supérieur du rédacteur, sinon un Manager/Admin ; jamais le rédacteur. */
    public function canValidate(): bool
    {
        return (int) ($this->fields['status'] ?? 0) === self::STATUS_SUBMITTED
            && !$this->isAuthor()
            && ($this->isAuthorSupervisor() || Session::haveRight(self::$rightname, self::VALIDATE))
            && $this->checkEntity();
    }

    public function canSend(): bool
    {
        return $this->isFrozen()
            && Session::haveRight(self::$rightname, self::SEND)
            && $this->checkEntity();
    }

    public function canConfirmReception(): bool
    {
        return (int) $this->fields['status'] === self::STATUS_SENT
            && !$this->isReceived()
            && Session::haveRight(self::$rightname, self::ACKNOWLEDGE)
            && $this->canViewItem();
    }

    // ------------------------------------------------------------------
    // Données
    // ------------------------------------------------------------------

    /**
     * Contenu complet du JSON `data` (saisies + éventuel figé).
     *
     * @return array<string, mixed>
     */
    public function getRawData(): array
    {
        $data = json_decode((string) ($this->fields['data'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Saisies du rédacteur (sans le figé).
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        $data = $this->getRawData();
        unset($data['snapshot']);
        return $data;
    }

    /**
     * Données automatiques : figées depuis la soumission, sinon calculées à la volée.
     *
     * @return array<string, mixed>
     */
    public function getSnapshot(): array
    {
        $data = $this->getRawData();
        if ($this->hasFrozenSnapshot() && isset($data['snapshot']) && is_array($data['snapshot'])) {
            return $data['snapshot'];
        }
        return $this->buildSnapshot();
    }

    /** @return array<string, mixed> */
    public function buildSnapshot(): array
    {
        $f        = $this->fields;
        $snapshot = Builder::commonSnapshot($this);

        switch ($f['type']) {
            case self::TYPE_CURATIF:
                $snapshot += Builder::curatifSnapshot((int) $f['tickets_id']);
                break;
            case self::TYPE_TRIMESTRIEL:
                $snapshot['quarterly'] = Quarterly::compute(
                    (int) $f['contracts_id'],
                    (int) $f['entities_id_client'],
                    (string) $f['date_begin'],
                    (string) $f['date_end'],
                    $this->getData()
                );
                break;
        }

        $snapshot['validator'] = (int) ($f['users_id_validator'] ?? 0) > 0 ? User::getFriendlyNameById((int) $f['users_id_validator']) : '';
        return $snapshot;
    }

    /**
     * Tout ce qu'il faut pour afficher ou imprimer le rapport.
     *
     * @return array<string, mixed>
     */
    public function getContent(): array
    {
        $f = $this->fields;
        return [
            'id'              => (int) $f['id'],
            'reference'       => (string) $f['reference'],
            'type'            => (string) $f['type'],
            'type_label'      => self::getTypes()[$f['type']] ?? '',
            'document_title'  => self::getDocumentTitles()[$f['type']] ?? '',
            'status'          => (int) $f['status'],
            'status_label'    => self::getStatuses()[(int) $f['status']] ?? '',
            'name'            => (string) $f['name'],
            'tickets_id'      => (int) $f['tickets_id'],
            'date_begin'      => (string) ($f['date_begin'] ?? ''),
            'date_end'        => (string) ($f['date_end'] ?? ''),
            'date_submit'     => (string) ($f['date_submit'] ?? ''),
            'date_validation' => (string) ($f['date_validation'] ?? ''),
            'date_sent'       => (string) ($f['date_sent'] ?? ''),
            'date_received'   => (string) ($f['date_received'] ?? ''),
            'received_by'     => (string) ($f['received_by'] ?? ''),
            'fingerprint'     => (string) ($f['fingerprint'] ?? ''),
            'data'            => $this->getData(),
            'snapshot'        => $this->getSnapshot(),
            'content_hash'    => $hash = $this->computeContentHash(),
            'signatures'      => array_map(
                static fn(array $row): array => ['state' => Signature::state($row, $hash)] + $row,
                Signature::forReport((int) $f['id'])
            ),
        ];
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Empreinte SHA-256 du contenu figé et des champs qui identifient le rapport. */
    public function computeFingerprint(): string
    {
        $f = $this->fields;
        return hash('sha256', self::encode([
            'reference'          => (string) $f['reference'],
            'type'               => (string) $f['type'],
            'name'               => (string) $f['name'],
            'tickets_id'         => (int) $f['tickets_id'],
            'contracts_id'       => (int) $f['contracts_id'],
            'entities_id_esn'    => (int) $f['entities_id_esn'],
            'entities_id_client' => (int) $f['entities_id_client'],
            'date_begin'         => (string) ($f['date_begin'] ?? ''),
            'date_end'           => (string) ($f['date_end'] ?? ''),
            'users_id'           => (int) $f['users_id'],
            'users_id_validator' => (int) $f['users_id_validator'],
            'date_validation'    => (string) ($f['date_validation'] ?? ''),
            'data'               => $this->getRawData(),
        ]));
    }

    public function fingerprintMatches(): bool
    {
        return !empty($this->fields['fingerprint']) && hash_equals((string) $this->fields['fingerprint'], $this->computeFingerprint());
    }

    /**
     * Empreinte SHA-256 du contenu soumis, comparée à celle des signatures d'avant la 2.4
     * (Signature::state()). Elle ne dépend ni du valideur ni de la date de validation.
     */
    public function computeContentHash(): string
    {
        $f    = $this->fields;
        $data = $this->getRawData();
        if (isset($data['snapshot']) && is_array($data['snapshot'])) {
            unset($data['snapshot']['validator']);
        }
        return hash('sha256', self::encode([
            'reference'          => (string) ($f['reference'] ?? ''),
            'type'               => (string) ($f['type'] ?? ''),
            'name'               => (string) ($f['name'] ?? ''),
            'tickets_id'         => (int) ($f['tickets_id'] ?? 0),
            'contracts_id'       => (int) ($f['contracts_id'] ?? 0),
            'entities_id_esn'    => (int) ($f['entities_id_esn'] ?? 0),
            'entities_id_client' => (int) ($f['entities_id_client'] ?? 0),
            'date_begin'         => (string) ($f['date_begin'] ?? ''),
            'date_end'           => (string) ($f['date_end'] ?? ''),
            'users_id'           => (int) ($f['users_id'] ?? 0),
            'data'               => $data,
        ]));
    }

    // ------------------------------------------------------------------
    // Références
    // ------------------------------------------------------------------

    /** Préfixe : RPT-<TYPE>-<code ESN>-<code client final ou GEN>-<année, ou 2026T3>. */
    public function referencePrefix(): string
    {
        $f      = $this->fields;
        $esn    = (int) $f['entities_id_esn'];
        $client = (int) $f['entities_id_client'];
        $date   = (string) ($f['date_begin'] ?: ($_SESSION['glpi_currenttime'] ?? date('Y-m-d')));
        $year   = substr($date, 0, 4);
        if ($f['type'] === self::TYPE_TRIMESTRIEL) {
            $year .= 'T' . (int) ceil((int) substr($date, 5, 2) / 3);
        }
        return implode('-', [
            'RPT',
            self::TYPE_CODES[$f['type']] ?? 'RPT',
            EntityConfig::code($esn > 0 ? $esn : 0),
            $client > 0 ? EntityConfig::code($client) : 'GEN',
            $year,
        ]);
    }

    /** Numéro suivant pour un préfixe (compteur atomique, un par préfixe). */
    private static function nextNumber(string $prefix): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table  = 'glpi_plugin_rapport_sequences';
        $quoted = $DB->quoteValue($prefix);
        $DB->doQuery("INSERT IGNORE INTO `$table` (`prefix`, `last_value`) VALUES ($quoted, 0)");
        $DB->doQuery("UPDATE `$table` SET `last_value` = LAST_INSERT_ID(`last_value` + 1) WHERE `prefix` = $quoted");
        $row = $DB->doQuery('SELECT LAST_INSERT_ID() AS n')->fetch_assoc();
        return (int) ($row['n'] ?? 0);
    }

    public function assignReferenceIfMissing(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!empty($this->fields['reference'])) {
            return;
        }
        $prefix = $this->referencePrefix();
        do {
            $reference = sprintf('%s-%03d', $prefix, self::nextNumber($prefix));
        } while (countElementsInTable(self::getTable(), ['reference' => $reference]) > 0);

        $DB->update(self::getTable(), ['reference' => $reference], ['id' => $this->getID()]);
        $this->fields['reference'] = $reference;
    }

    // ------------------------------------------------------------------
    // Onglets
    // ------------------------------------------------------------------

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        if (self::isTeamMember()) {
            $this->addStandardTab(Log::class, $tabs, $options);
        }
        return $tabs;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canView() || $withtemplate) {
            return '';
        }
        // Client : l'onglet n'apparaît sur son ticket qu'une fois le rapport envoyé.
        if (!self::isTeamMember()) {
            if (!$item instanceof Ticket || self::clientReportForTicket($item->getID()) === null) {
                return '';
            }
            return self::createTabEntry(__('Rapport curatif', 'rapport'), 1, $item::class, self::getIcon());
        }
        if ($item instanceof Ticket) {
            $nb = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(self::getTable(), ['type' => self::TYPE_CURATIF, 'tickets_id' => $item->getID()])
                : 0;
            return self::createTabEntry(__('Rapport curatif', 'rapport'), $nb, $item::class, self::getIcon());
        }
        if ($item instanceof Contract) {
            $nb = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(self::getTable(), self::contractReportsCriteria($item->getID()))
                : 0;
            return self::createTabEntry(self::getTypeName(2), $nb, $item::class, self::getIcon());
        }
        return '';
    }

    /**
     * GLPI affiche un onglet dont l'adresse est demandée, même s'il n'est pas proposé : les règles
     * de getTabNameForItem() sont donc reprises ici.
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!self::canView()) {
            return false;
        }
        if ($item instanceof Ticket && !self::isTeamMember()) {
            self::showForTicketClient($item);
        } elseif ($item instanceof Ticket) {
            self::showForTicket($item);
        } elseif ($item instanceof Contract && self::isTeamMember()) {
            self::showForContract($item);
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Création
    // ------------------------------------------------------------------

    public function prepareInputForAdd($input)
    {
        $type = (string) ($input['type'] ?? '');
        if (!isset(self::getTypes()[$type])) {
            Session::addMessageAfterRedirect(__('Type de rapport inconnu.', 'rapport'), false, ERROR);
            return false;
        }
        // « Contrat — ESN → client final » : valeur combinée « contrat:client ».
        if (isset($input['_contract_client'])) {
            if (!preg_match('/^(\d+):(\d+)$/', (string) $input['_contract_client'], $m)) {
                Session::addMessageAfterRedirect(__('Choisissez d\'abord le client final du rapport.', 'rapport'), false, ERROR);
                return false;
            }
            $input['contracts_id']       = (int) $m[1];
            $input['entities_id_client'] = (int) $m[2];
        }

        $base = [
            'type'     => $type,
            'status'   => self::STATUS_DRAFT,
            'users_id' => (int) Session::getLoginUserID(),
        ];

        $prepared = match ($type) {
            self::TYPE_CURATIF     => $this->prepareCuratif($input, $base),
            self::TYPE_PREVENTIF   => $this->preparePreventif($input, $base),
            default                => $this->prepareTrimestriel($input, $base),
        };
        // Un contrat visible depuis une sous-entité : son rapport « général » reste hors de portée.
        if ($prepared !== false && !Session::haveAccessToEntity($prepared['entities_id'])) {
            Session::addMessageAfterRedirect(__('Vous n\'avez pas accès à l\'entité de ce rapport : choisissez un autre client final.', 'rapport'), false, ERROR);
            return false;
        }
        return $prepared;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $base
     * @return array<string, mixed>|false
     */
    private function prepareCuratif(array $input, array $base): array|false
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) ($input['tickets_id'] ?? 0)) || !$ticket->canViewItem()) {
            Session::addMessageAfterRedirect(__('Ticket introuvable.', 'rapport'), false, ERROR);
            return false;
        }
        if ((int) $ticket->fields['status'] === CommonITILObject::INCOMING) {
            Session::addMessageAfterRedirect(__('Le ticket doit être pris en compte avant de rédiger son rapport curatif.', 'rapport'), false, ERROR);
            return false;
        }
        if (countElementsInTable(self::getTable(), ['type' => self::TYPE_CURATIF, 'tickets_id' => $ticket->getID()]) > 0) {
            Session::addMessageAfterRedirect(__('Ce ticket a déjà un rapport curatif.', 'rapport'), false, ERROR);
            return false;
        }

        $contracts_id = (int) ($input['contracts_id'] ?? 0) ?: Builder::ticketContract($ticket->getID());
        $contract     = new Contract();
        if (!$contract->getFromDB($contracts_id) || !$contract->canViewItem()) {
            Session::addMessageAfterRedirect(htmlescape(Builder::missingContractReason($ticket, $contracts_id)), false, ERROR);
            return false;
        }

        // Client final = entité du ticket si c'est une sous-entité de l'ESN.
        $parties = EntityConfig::resolveParties($contract, (int) $ticket->fields['entities_id']);
        $prefill = Builder::prefillCuratif($ticket);

        return $base + [
            'tickets_id'         => $ticket->getID(),
            'contracts_id'       => $contract->getID(),
            'entities_id'        => $parties['entities_id'],
            'entities_id_esn'    => $parties['esn'],
            'entities_id_client' => $parties['client'],
            'date_begin'         => (string) $ticket->fields['date'],
            'name'               => $prefill['name'],
            'data'               => self::encode($prefill['data']),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $base
     * @return array<string, mixed>|false
     */
    private function preparePreventif(array $input, array $base): array|false
    {
        $contract = $this->loadContract($input);
        if ($contract === null) {
            return false;
        }
        $parties = EntityConfig::resolveParties($contract, (int) ($input['entities_id_client'] ?? 0));
        $start   = Schema::normalizeDateTime((string) ($input['date_begin'] ?? '')) ?? $_SESSION['glpi_currenttime'];
        $client  = $parties['client'] > 0 ? EntityConfig::entityName($parties['client']) : '';

        return $base + [
            'contracts_id'       => $contract->getID(),
            'entities_id'        => $parties['entities_id'],
            'entities_id_esn'    => $parties['esn'],
            'entities_id_client' => $parties['client'],
            'date_begin'         => $start,
            'name'               => sprintf(
                __('Maintenance préventive – %1$s – %2$s', 'rapport'),
                $client !== '' ? $client : $contract->getName(),
                Html::convDate($start)
            ),
            'data'               => self::encode(Builder::prefillPreventif($contract, $parties['client'], $start)),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $base
     * @return array<string, mixed>|false
     */
    private function prepareTrimestriel(array $input, array $base): array|false
    {
        $contract = $this->loadContract($input);
        if ($contract === null) {
            return false;
        }
        $parties = EntityConfig::resolveParties($contract, (int) ($input['entities_id_client'] ?? 0));

        // Trimestre en cours ou l'un des 6 précédents.
        $parts   = explode('-', (string) ($input['_quarter'] ?? '')) + [0, 0];
        $year    = (int) $parts[0];
        $quarter = (int) $parts[1];
        $allowed = array_filter(Builder::selectableQuarters(), static fn($q) => $q['year'] === $year && $q['quarter'] === $quarter);
        if ($allowed === []) {
            Session::addMessageAfterRedirect(__('Trimestre invalide.', 'rapport'), false, ERROR);
            return false;
        }
        [$begin, $end] = Builder::quarterBounds($year, $quarter);
        if (
            countElementsInTable(self::getTable(), [
                'type'               => self::TYPE_TRIMESTRIEL,
                'contracts_id'       => $contract->getID(),
                'entities_id_client' => $parties['client'],
                'date_begin'         => $begin,
            ]) > 0
        ) {
            Session::addMessageAfterRedirect(__('Un rapport trimestriel existe déjà pour ce contrat, ce client final et ce trimestre.', 'rapport'), false, ERROR);
            return false;
        }
        $client = $parties['client'] > 0 ? EntityConfig::entityName($parties['client']) : $contract->getName();

        return $base + [
            'contracts_id'       => $contract->getID(),
            'entities_id'        => $parties['entities_id'],
            'entities_id_esn'    => $parties['esn'],
            'entities_id_client' => $parties['client'],
            'date_begin'         => $begin,
            'date_end'           => $end,
            'name'               => sprintf(__('Bilan trimestriel – %1$s – T%2$d %3$d', 'rapport'), $client, $quarter, $year),
            'data'               => self::encode([]),
        ];
    }

    /** @param array<string, mixed> $input */
    private function loadContract(array $input): ?Contract
    {
        $contract = new Contract();
        if (
            !$contract->getFromDB((int) ($input['contracts_id'] ?? 0))
            || !$contract->canViewItem()
            || (int) $contract->fields['is_deleted'] === 1
            || countElementsInTable(Contract::getTable(), ['id' => $contract->getID(), self::contractScope()]) === 0
        ) {
            Session::addMessageAfterRedirect(__('Contrat introuvable.', 'rapport'), false, ERROR);
            return null;
        }
        return $contract;
    }

    public function post_addItem()
    {
        $this->assignReferenceIfMissing();
    }

    // ------------------------------------------------------------------
    // Saisie
    // ------------------------------------------------------------------

    public function prepareInputForUpdate($input)
    {
        if ($this->workflow_update) {
            return $input;
        }
        if (!$this->isEditableStatus()) {
            Session::addMessageAfterRedirect(__('Ce rapport est verrouillé : seul un brouillon ou un rapport à corriger peut être modifié.', 'rapport'), false, ERROR);
            return false;
        }

        $clean = ['id' => $this->getID()];
        if (isset($input['name']) && trim((string) $input['name']) !== '') {
            $clean['name'] = mb_substr(trim((string) $input['name']), 0, 255);
        }
        if (isset($input['_data']) && is_array($input['_data'])) {
            $data          = array_merge($this->getData(), Schema::sanitize((string) $this->fields['type'], $input['_data']));
            $clean['data'] = self::encode($data);
            // La date de début d'un préventif sert au trimestriel.
            if ($this->fields['type'] === self::TYPE_PREVENTIF && !empty($data['start'])) {
                $clean['date_begin'] = $data['start'];
            }
        }
        return $clean;
    }

    /** Reprend la chronologie depuis le ticket (curatif modifiable). */
    public function refreshFromTicket(): bool
    {
        if (!$this->canEditContent() || $this->fields['type'] !== self::TYPE_CURATIF) {
            return false;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $this->fields['tickets_id'])) {
            return false;
        }
        $data             = $this->getData();
        $data['timeline'] = Builder::timeline($ticket);
        if (trim((string) ($data['equipment'] ?? '')) === '') {
            $data['equipment'] = implode(', ', Builder::ticketItems($ticket->getID()));
        }
        return $this->workflowUpdate(['data' => self::encode($data)]);
    }

    // ------------------------------------------------------------------
    // Circuit
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $fields */
    private function workflowUpdate(array $fields): bool
    {
        $this->workflow_update = true;
        try {
            return $this->update(['id' => $this->getID()] + $fields);
        } finally {
            $this->workflow_update = false;
        }
    }

    private function raise(string $event): void
    {
        try {
            NotificationEvent::raiseEvent($event, $this);
        } catch (\Throwable $e) {
            // Une notification en échec ne bloque jamais le circuit.
            trigger_error(sprintf('Rapport : notification « %s » non envoyée : %s', $event, $e->getMessage()), E_USER_WARNING);
        }
    }

    /**
     * Soumission au supérieur. Les données reprises de GLPI sont figées à ce moment : le
     * valideur relit exactement ce que l'intervenant a soumis.
     */
    public function submit(): bool
    {
        if (!$this->canEditContent()) {
            return false;
        }
        $data    = $this->getData();
        $missing = Schema::missingRequired((string) $this->fields['type'], $data);
        if ($this->fields['type'] === self::TYPE_PREVENTIF) {
            $unrated = count(array_filter((array) ($data['controls'] ?? []), static fn($c) => ($c['result'] ?? '') === ''));
            if ($unrated > 0) {
                $missing[] = sprintf(__('résultat de %d contrôle(s)', 'rapport'), $unrated);
            }
        }
        if ($missing !== []) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(__('Soumission impossible, à renseigner : %s.', 'rapport'), implode(', ', $missing))),
                false,
                ERROR
            );
            return false;
        }

        $data['snapshot'] = $this->buildSnapshot();
        if (
            !$this->workflowUpdate([
                'status'      => self::STATUS_SUBMITTED,
                'date_submit' => $_SESSION['glpi_currenttime'],
                'data'        => self::encode($data),
            ])
        ) {
            return false;
        }
        $this->raise('submit');
        return true;
    }

    /** Renvoi en correction : les données de GLPI ne sont plus figées (une signature d'avant la 2.4 est annulée). */
    public function reject(string $comment): bool
    {
        if (!$this->canValidate()) {
            return false;
        }
        if ($comment === '') {
            Session::addMessageAfterRedirect(__('Le motif de la correction est obligatoire.', 'rapport'), false, ERROR);
            return false;
        }
        if (
            !$this->workflowUpdate([
                'status'            => self::STATUS_TO_FIX,
                'rejection_comment' => mb_substr($comment, 0, 5000),
                'data'              => self::encode($this->getData()),
            ])
        ) {
            return false;
        }
        Signature::revoke($this->getID(), Signature::ROLE_AUTHOR);
        $this->raise('reject');
        return true;
    }

    /**
     * Validation par le supérieur : le contenu soumis est verrouillé (empreinte SHA-256),
     * le ticket résolu est clos et le rapport part aussitôt au client.
     *
     * @param list<string> $extra_emails adresses saisies en plus des contacts du client
     */
    public function validate(array $extra_emails = []): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$this->canValidate()) {
            Session::addMessageAfterRedirect(
                __('Validation impossible : réservée au supérieur hiérarchique du rédacteur ou à un Manager/Admin, et jamais au rédacteur lui-même.', 'rapport'),
                false,
                ERROR
            );
            return false;
        }

        $DB->beginTransaction();
        try {
            $closed = $this->closeSolvedTicket();

            $this->fields['users_id_validator'] = (int) Session::getLoginUserID();
            $this->fields['date_validation']    = $_SESSION['glpi_currenttime'];
            $this->fields['status']             = self::STATUS_VALIDATED;

            // Contenu soumis ; figé maintenant pour un rapport soumis avant la 2.2.
            $raw      = $this->getRawData();
            $snapshot = is_array($raw['snapshot'] ?? null) ? $raw['snapshot'] : $this->buildSnapshot();
            // Résolution et clôture ont pu suivre la soumission : état du ticket et respect des
            // délais. Un rapport signé avant la 2.4 garde le contenu que l'intervenant a signé.
            if (is_array($snapshot['ticket'] ?? null) && Signature::active($this->getID(), Signature::ROLE_AUTHOR) === null) {
                $snapshot['ticket'] = array_merge($snapshot['ticket'], Builder::ticketState((int) $this->fields['tickets_id']));
                $ticket             = new Ticket();
                if ($ticket->getFromDB((int) $this->fields['tickets_id'])) {
                    $snapshot['sla'] = Builder::currentSla((array) ($snapshot['sla'] ?? []), $ticket);
                }
            }
            $snapshot['validator']       = (string) User::getFriendlyNameById($this->fields['users_id_validator']);
            $this->fields['data']        = self::encode(array_replace($raw, ['snapshot' => $snapshot]));
            $this->fields['fingerprint'] = $this->computeFingerprint();

            $done = $this->workflowUpdate([
                'status'             => self::STATUS_VALIDATED,
                'users_id_validator' => $this->fields['users_id_validator'],
                'date_validation'    => $this->fields['date_validation'],
                'rejection_comment'  => '',
                'data'               => $this->fields['data'],
                'fingerprint'        => $this->fields['fingerprint'],
            ]);
            if (!$done) {
                $DB->rollBack();
                return false;
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        Session::addMessageAfterRedirect(htmlescape($closed
            ? __('Rapport validé, ticket clos.', 'rapport')
            : __('Rapport validé.', 'rapport')));
        $this->raise('validate');
        return $this->publish($extra_emails);
    }

    /**
     * Clôt le ticket résolu du rapport curatif : la validation du supérieur remplace
     * l'approbation de la solution par le client.
     *
     * @return bool le ticket vient d'être clos
     */
    private function closeSolvedTicket(): bool
    {
        $ticket = new Ticket();
        if (
            $this->fields['type'] !== self::TYPE_CURATIF
            || !$ticket->getFromDB((int) $this->fields['tickets_id'])
            || (int) $ticket->fields['status'] !== CommonITILObject::SOLVED
        ) {
            return false;
        }
        return $ticket->update([
            'id'               => $ticket->getID(),
            'status'           => CommonITILObject::CLOSED,
            '_accepted'        => true, // solution approuvée, au nom du valideur
            '_from_assignment' => true, // le supérieur n'a pas forcément le droit de modifier les tickets
        ]) && $ticket->getFromDB($ticket->getID()) && (int) $ticket->fields['status'] === CommonITILObject::CLOSED;
    }

    /**
     * Hook « pre_item_update » des tickets : un ticket résolu après la validation de son
     * rapport est clos aussitôt, sans attendre le client.
     */
    public static function closeOnSolve(Ticket $ticket): void
    {
        if (
            !is_array($ticket->input)
            || (int) ($ticket->input['status'] ?? 0) !== CommonITILObject::SOLVED
            || in_array((int) $ticket->fields['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)
            || countElementsInTable(self::getTable(), [
                'type'       => self::TYPE_CURATIF,
                'tickets_id' => $ticket->getID(),
                'status'     => [self::STATUS_VALIDATED, self::STATUS_SENT],
            ]) === 0
        ) {
            return;
        }
        $ticket->input['status']    = CommonITILObject::CLOSED;
        $ticket->input['_accepted'] = true;
    }

    /** Migration 1.x : figé reconstruit et empreinte calculée, sans notification. */
    public function freezeForMigration(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $data                        = $this->getData();
        $data['snapshot']            = $this->buildSnapshot();
        $this->fields['data']        = self::encode($data);
        $this->fields['fingerprint'] = $this->computeFingerprint();
        $DB->update(self::getTable(), [
            'data'        => $this->fields['data'],
            'fingerprint' => $this->fields['fingerprint'],
        ], ['id' => $this->getID()]);
    }

    /**
     * Renvoi au client, ou envoi d'un rapport validé avant la 2.4.
     *
     * @param list<string> $extra_emails adresses saisies en plus des contacts
     */
    public function send(array $extra_emails): bool
    {
        return $this->canSend() && $this->publish($extra_emails);
    }

    /**
     * Publication : le rapport est visible du client (statut « Envoyé ») même si l'envoi
     * des courriels échoue ; les notifications partent par la file d'attente GLPI.
     *
     * @param list<string> $extra_emails
     */
    private function publish(array $extra_emails): bool
    {
        $emails = array_values(array_unique(array_filter(
            array_map('trim', $extra_emails),
            static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false
        )));

        if (
            !$this->workflowUpdate([
                'status'          => self::STATUS_SENT,
                'date_sent'       => $_SESSION['glpi_currenttime'],
                'sent_to'         => implode("\n", $emails),
                'users_id_sender' => (int) Session::getLoginUserID(),
                'ack_token'       => $this->fields['ack_token'] ?: bin2hex(random_bytes(32)),
            ])
        ) {
            Session::addMessageAfterRedirect(__('Le rapport n\'a pas pu être envoyé.', 'rapport'), false, ERROR);
            return false;
        }
        $this->raise('send');
        if ($emails === [] && !NotificationTargetReport::hasClientAddress($this)) {
            Session::addMessageAfterRedirect(
                __('Aucune adresse e-mail pour ce client : le rapport est visible dans son espace, mais aucun e-mail n\'est parti. Ajoutez une adresse, puis cliquez sur « Renvoyer au client ».', 'rapport'),
                false,
                WARNING
            );
        } else {
            Session::addMessageAfterRedirect(__('Rapport envoyé au client.', 'rapport'));
        }
        return true;
    }

    /** Confirmation de réception par un utilisateur client connecté. */
    public function confirmReception(): bool
    {
        if (!$this->canConfirmReception()) {
            return false;
        }
        if (
            !$this->workflowUpdate([
                'date_received' => $_SESSION['glpi_currenttime'],
                'received_by'   => User::getFriendlyNameById((int) Session::getLoginUserID()),
                'users_id_ack'  => (int) Session::getLoginUserID(),
            ])
        ) {
            return false;
        }
        $this->raise('confirm');
        return true;
    }

    /**
     * Rapport et destinataire d'un lien reçu par e-mail : jeton personnel du destinataire
     * (envois depuis la 2.2), ou jeton commun du rapport (envois plus anciens).
     *
     * @return array{report: self, recipient: array<string, mixed>|null}|null
     */
    public static function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $report    = new self();
        $recipient = Signature::recipientByToken($token);
        if ($recipient !== null) {
            if (!$report->getFromDB((int) $recipient['reports_id'])) {
                return null;
            }
        } elseif (!$report->getFromDBByCrit(['ack_token' => $token])) {
            return null;
        }
        return ['report' => $report, 'recipient' => $recipient];
    }

    /** Enregistre la réception si elle ne l'est pas encore (sans session : lien reçu par e-mail). */
    private function markReceived(string $by, int $users_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($this->isReceived()) {
            return false;
        }
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $DB->update(self::getTable(), [
            'date_received' => $now,
            'received_by'   => mb_substr($by, 0, 255),
            'users_id_ack'  => $users_id,
            'date_mod'      => $now,
        ], ['id' => $this->getID(), 'date_received' => null]);
        $this->getFromDB($this->getID());
        return true;
    }

    /**
     * Confirmation par le lien reçu par courriel (page publique, sans session).
     *
     * @return self|null le rapport, ou null si le jeton est inconnu
     */
    public static function acknowledgeByToken(string $token, string $name): ?self
    {
        $found = self::findByToken($token);
        if ($found === null) {
            return null;
        }
        $report    = $found['report'];
        $recipient = $found['recipient'];
        if ((int) $report->fields['status'] === self::STATUS_SENT && !$report->isReceived()) {
            $by = trim($name) !== '' ? mb_substr(trim($name), 0, 150) : ((string) ($recipient['email'] ?? '') ?: __('client', 'rapport'));
            if ($report->markReceived(sprintf(__('%s (lien de confirmation)', 'rapport'), $by), (int) ($recipient['users_id'] ?? 0))) {
                $report->raise('confirm');
            }
        }
        return $report;
    }

    /** Purge : signatures et liens des destinataires. */
    public function cleanDBonPurge()
    {
        Signature::deleteForReport($this->getID());
    }

    // ------------------------------------------------------------------
    // Affichage
    // ------------------------------------------------------------------

    public function getPrintURL(): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/rapport/front/report.print.php?id=' . (int) $this->getID();
    }

    public function showForm($ID, array $options = [])
    {
        if ((int) $ID <= 0 || !$this->getFromDB((int) $ID)) {
            self::showCreationForm((string) ($options['type'] ?? ''));
            return true;
        }
        $this->check($ID, READ);

        echo '<div class="container-fluid p-3">';
        $this->showHeaderCard();

        if ($this->canEditContent()) {
            $this->showEditForm();
        } else {
            echo '<div class="card mb-3"><div class="card-body">' . Renderer::body($this->getContent()) . '</div></div>';
        }

        $this->showWorkflowActions();
        echo '</div>';

        return true;
    }

    private function showHeaderCard(): void
    {
        $f      = $this->fields;
        $esn    = (int) $f['entities_id_esn'];
        $client = (int) $f['entities_id_client'];
        $items  = [
            __('Référence', 'rapport')    => '<strong>' . htmlescape((string) $f['reference']) . '</strong>',
            __('Type', 'rapport')         => htmlescape(self::getTypes()[$f['type']] ?? ''),
            __('Statut', 'rapport')       => self::statusBadge((int) $f['status'], $this->isReceived(), self::clientDecisionFor($this->getID())),
            __('ESN', 'rapport')          => htmlescape($esn > 0 ? EntityConfig::entityName($esn) : __('Vente directe', 'rapport')),
            __('Client final', 'rapport') => htmlescape($client > 0 ? EntityConfig::entityName($client) : __('Général (tous)', 'rapport')),
            __('Rédacteur', 'rapport')    => htmlescape($f['users_id'] ? User::getFriendlyNameById((int) $f['users_id']) : ''),
        ];
        if ((int) $f['contracts_id'] > 0) {
            $items[Contract::getTypeName(1)] = self::isTeamMember()
                ? sprintf('<a href="%s">%s</a>', htmlescape(Contract::getFormURLWithID((int) $f['contracts_id'])), htmlescape(Builder::contractName((int) $f['contracts_id'])))
                : htmlescape(Builder::contractName((int) $f['contracts_id']));
        }
        if ((int) $f['tickets_id'] > 0) {
            $items[Ticket::getTypeName(1)] = sprintf(
                '<a href="%s">%s</a>',
                htmlescape(Ticket::getFormURLWithID((int) $f['tickets_id'])),
                htmlescape(Builder::ticketReference((int) $f['tickets_id']) ?: __('Ouvrir le ticket', 'rapport'))
            );
        }
        if ($f['type'] === self::TYPE_TRIMESTRIEL) {
            $items[__('Période', 'rapport')] = htmlescape(sprintf('%s → %s', Html::convDate($f['date_begin']), Html::convDate($f['date_end'])));
        }
        $dates = [
            'date_submit'     => __('Soumis le', 'rapport'),
            'date_validation' => __('Validé le', 'rapport'),
            'date_sent'       => __('Envoyé le', 'rapport'),
            'date_received'   => __('Réception confirmée le', 'rapport'),
        ];
        foreach ($dates as $field => $label) {
            if (!empty($f[$field])) {
                $value = (string) Html::convDateTime($f[$field]);
                if ($field === 'date_validation' && $f['users_id_validator']) {
                    $value = sprintf(__('%1$s par %2$s', 'rapport'), $value, User::getFriendlyNameById((int) $f['users_id_validator']));
                }
                if ($field === 'date_received' && $f['received_by']) {
                    $value = sprintf(__('%1$s par %2$s', 'rapport'), $value, $f['received_by']);
                }
                $items[$label] = htmlescape($value);
            }
        }
        $client = Signature::active($this->getID(), Signature::ROLE_CLIENT);
        if ($client !== null) {
            $items[__('Signé par le client le', 'rapport')] = htmlescape(sprintf(
                __('%1$s par %2$s', 'rapport'),
                Html::convDateTime($client['date_creation']),
                $client['name']
            )) . ($client['decision'] === Signature::DECISION_RESERVATIONS
                ? '<div class="text-warning small">' . htmlescape(sprintf(__('Avec réserves : %s', 'rapport'), $client['comment'])) . '</div>'
                : '');
        }
        if (!empty($f['fingerprint'])) {
            $items[__('Empreinte SHA-256', 'rapport')] = '<code class="small text-break">' . htmlescape((string) $f['fingerprint']) . '</code> '
                . ($this->fingerprintMatches()
                    ? '<span class="badge bg-success text-white">' . htmlescape(__('intègre', 'rapport')) . '</span>'
                    : '<span class="badge bg-danger text-white">' . htmlescape(__('contenu modifié depuis la validation', 'rapport')) . '</span>');
        }

        echo '<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">'
            . '<h3 class="card-title mb-0">' . htmlescape((string) $f['name']) . '</h3>'
            . '<a class="btn btn-outline-primary" target="_blank" rel="noopener" href="' . htmlescape($this->getPrintURL()) . '"><i class="ti ti-printer me-1"></i>'
            . htmlescape($this->isFrozen() ? __('Imprimer / PDF', 'rapport') : __('Aperçu avant impression', 'rapport')) . '</a></div>';
        echo '<div class="card-body"><div class="row g-2">';
        foreach ($items as $label => $value) {
            echo '<div class="col-md-3 col-sm-6"><div class="text-muted small">' . htmlescape($label) . '</div><div>' . $value . '</div></div>';
        }
        echo '</div>';
        if ((int) $f['status'] === self::STATUS_TO_FIX && !empty($f['rejection_comment'])) {
            echo '<div class="alert alert-danger mt-3 mb-0"><strong>' . htmlescape(__('À corriger – motif du valideur :', 'rapport')) . '</strong><br>'
                . nl2br(htmlescape((string) $f['rejection_comment'])) . '</div>';
        }
        echo '</div></div>';
    }

    private function showEditForm(): void
    {
        $type = (string) $this->fields['type'];

        echo '<form method="post" action="' . htmlescape(self::getFormURL()) . '" data-rapport-edit>';
        echo '<input type="hidden" name="id" value="' . (int) $this->getID() . '">';

        // Données reprises automatiquement (lecture seule).
        echo '<div class="card mb-3"><div class="card-header"><h4 class="card-title">'
            . htmlescape(__('Repris automatiquement', 'rapport'))
            . ($type === self::TYPE_PREVENTIF
                ? Hint::icon(__('Les équipements du contrat et les contrôles standard actifs ont été repris à la création du rapport ; ils restent modifiables ci-dessous.', 'rapport'))
                : '') . '</h4></div><div class="card-body">'
            . Renderer::autoBlock($this->getContent()) . '</div></div>';

        echo '<div class="card mb-3"><div class="card-body"><label class="form-label" for="rapport_name">'
            . htmlescape($type === self::TYPE_CURATIF ? __('Intitulé de l\'intervention', 'rapport') : __('Titre du rapport', 'rapport'))
            . '</label><input class="form-control" id="rapport_name" name="name" maxlength="255" required value="'
            . htmlescape((string) $this->fields['name']) . '"></div></div>';

        echo str_replace('name="data[', 'name="_data[', Schema::renderForm($type, $this->getData()));

        echo '<div class="text-end mb-3"><button type="submit" name="update" value="1" class="btn btn-primary">'
            . '<i class="ti ti-device-floppy me-1"></i>' . htmlescape(__('Enregistrer', 'rapport')) . '</button></div>';
        Html::closeForm();
    }

    /** Destinataires de l'envoi et adresses supplémentaires (validation et renvoi). */
    private function recipientFields(string $button, string $hint = ''): string
    {
        $contacts = NotificationTargetReport::describeClientContacts($this);
        return '<div class="mb-1 small text-muted">' . htmlescape(sprintf(__('Destinataires : %s', 'rapport'), $contacts !== '' ? $contacts : __('aucun contact client configuré', 'rapport')))
            . ($hint === '' ? '' : Hint::icon($hint)) . '</div>'
            . '<div class="input-group"><input class="form-control" name="emails" style="min-width:18rem" value="' . htmlescape(str_replace("\n", ', ', (string) $this->fields['sent_to'])) . '" placeholder="'
            . htmlescape(__('Adresses supplémentaires (facultatif)', 'rapport')) . '">' . $button . '</div>';
    }

    /** Qui relira le rapport : le supérieur du rédacteur, sinon les comptes ayant le droit « Valider ». */
    private function reviewerHint(): string
    {
        $supervisor = $this->authorSupervisor();
        return $supervisor > 0
            ? sprintf(__('Le rapport sera relu et validé par %s, puis envoyé au client.', 'rapport'), User::getFriendlyNameById($supervisor))
            : __('Aucun supérieur n\'est renseigné sur la fiche du rédacteur : le rapport sera relu par les comptes ayant le droit « Valider ».', 'rapport');
    }

    private function showWorkflowActions(): void
    {
        $status = (int) $this->fields['status'];
        $url    = htmlescape(self::getFormURL());
        $id     = (int) $this->getID();
        $blocks = [];

        $form = static function (string $inner, string $extra = '') use ($url, $id): string {
            return '<form method="post" action="' . $url . '" class="d-inline-block me-2 mb-2 align-top"' . $extra . '>'
                . '<input type="hidden" name="id" value="' . $id . '">' . $inner . Html::closeForm(false);
        };

        if ($this->canEditContent()) {
            if ($this->fields['type'] === self::TYPE_CURATIF) {
                $blocks[] = $form('<button class="btn btn-outline-secondary" name="refresh" value="1"><i class="ti ti-refresh me-1"></i>'
                    . htmlescape(__('Reprendre la chronologie du ticket', 'rapport')) . '</button>');
            }
            $blocks[] = $form(
                '<button class="btn btn-warning" name="submit_report" value="1"><i class="ti ti-send me-1"></i>'
                . htmlescape(__('Soumettre à validation', 'rapport')) . '</button>' . Hint::icon($this->reviewerHint()),
                ' data-rapport-unsaved="' . htmlescape(__('Vos dernières saisies ne sont pas enregistrées et seront perdues. Soumettre quand même ?', 'rapport')) . '"'
            );
            if ($this->canPurgeItem()) {
                $blocks[] = $form(
                    '<button class="btn btn-outline-danger" name="purge" value="1"><i class="ti ti-trash me-1"></i>'
                    . htmlescape(__('Supprimer', 'rapport')) . '</button>',
                    ' data-rapport-confirm="' . htmlescape(__('Supprimer définitivement ce rapport ?', 'rapport')) . '"'
                );
            }
        }

        if ($status === self::STATUS_SUBMITTED) {
            if ($this->canValidate()) {
                $blocks[] = $form($this->recipientFields(
                    '<button class="btn btn-success" name="validate_report" value="1"><i class="ti ti-check me-1"></i>'
                    . htmlescape(__('Valider et envoyer au client', 'rapport')) . '</button>',
                    $this->fields['type'] === self::TYPE_CURATIF
                        ? __('Le ticket résolu est clos en même temps, sans attendre le client.', 'rapport')
                        : ''
                ));
                $blocks[] = $form('<div class="input-group"><input class="form-control" name="rejection_comment" required style="min-width:18rem" placeholder="'
                    . htmlescape(__('Motif de la correction demandée', 'rapport')) . '"><button class="btn btn-outline-danger" name="reject_report" value="1">'
                    . htmlescape(__('Demander une correction', 'rapport')) . '</button></div>');
            } elseif ($this->isAuthor()) {
                $blocks[] = '<div class="text-muted">' . htmlescape(__('En attente de validation par votre supérieur hiérarchique ou un Manager.', 'rapport')) . '</div>';
            } else {
                $blocks[] = '<div class="text-muted">' . htmlescape(__('En attente de validation.', 'rapport')) . '</div>';
            }
        }

        if ($this->canSend()) {
            $label    = $status === self::STATUS_SENT ? __('Renvoyer au client', 'rapport') : __('Envoyer au client', 'rapport');
            $blocks[] = $form($this->recipientFields('<button class="btn btn-primary" name="send_report" value="1">'
                . '<i class="ti ti-mail me-1"></i>' . htmlescape($label) . '</button>'));
        }

        if ($this->canConfirmReception()) {
            $blocks[] = $form('<button class="btn btn-outline-success" name="confirm_reception" value="1"><i class="ti ti-circle-check me-1"></i>'
                . htmlescape(__('Je confirme avoir reçu ce rapport', 'rapport')) . '</button>');
        }

        if ($blocks === []) {
            return;
        }
        $title = $this->canConfirmReception() && !self::isTeamMember() ? __('Accusé de réception (facultatif)', 'rapport') : __('Circuit de validation', 'rapport');
        echo '<div class="card"><div class="card-header"><h4 class="card-title">' . htmlescape($title) . '</h4></div>';
        echo '<div class="card-body">' . implode('', $blocks) . '</div></div>';
        echo Html::scriptBlock(<<<'JS'
            document.querySelectorAll('form[data-rapport-confirm]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    if (!window.confirm(form.getAttribute('data-rapport-confirm'))) { event.preventDefault(); }
                });
            });
            // Rapport soumis sans avoir enregistré les dernières saisies : elles seraient perdues.
            (function () {
                var edit = document.querySelector('form[data-rapport-edit]');
                var send = document.querySelector('form[data-rapport-unsaved]');
                if (!edit || !send) { return; }
                var read = function () { return new URLSearchParams(new FormData(edit)).toString(); };
                var saved = read();
                send.addEventListener('submit', function (event) {
                    if (read() !== saved && !window.confirm(send.getAttribute('data-rapport-unsaved'))) { event.preventDefault(); }
                });
            })();
        JS);
    }

    // ------------------------------------------------------------------
    // Création (menu, onglets)
    // ------------------------------------------------------------------

    /**
     * Page de création d'un rapport du type choisi dans le menu (Curatif, Préventif
     * ou Trimestriel). Sans type valide : choix du type, sans formulaire.
     */
    public static function showCreationForm(string $type = ''): void
    {
        if (!self::canCreate()) {
            echo '<div class="alert alert-info m-3">' . htmlescape(__('Vous n\'avez pas le droit de créer des rapports.', 'rapport')) . '</div>';
            return;
        }

        if (!isset(self::getTypes()[$type])) {
            echo '<div class="container-fluid p-3"><div class="card"><div class="card-header"><h4 class="card-title">'
                . htmlescape(__('Quel rapport voulez-vous créer ?', 'rapport')) . '</h4></div><div class="card-body d-flex flex-wrap gap-2">';
            foreach (self::getDocumentTitles() as $key => $title) {
                echo '<a class="btn btn-outline-primary" href="' . htmlescape(Menu::createURL($key)) . '"><i class="' . htmlescape(Menu::typeIcon($key)) . ' me-1"></i>'
                    . htmlescape($title) . '</a>';
            }
            echo '</div></div></div>';
            return;
        }

        $titles = [
            self::TYPE_CURATIF     => __('Rapport curatif', 'rapport'),
            self::TYPE_PREVENTIF   => __('Rapport préventif', 'rapport'),
            self::TYPE_TRIMESTRIEL => __('Rapport trimestriel', 'rapport'),
        ];
        echo '<div class="container-fluid p-3"><div class="row"><div class="col-lg-8 col-xl-6"><div class="card">'
            . '<div class="card-header"><h4 class="card-title"><i class="' . htmlescape(Menu::typeIcon($type)) . ' me-2"></i>'
            . htmlescape($titles[$type]) . '</h4></div><div class="card-body">';
        echo '<form method="post" action="' . htmlescape(self::getFormURL()) . '"><input type="hidden" name="type" value="' . htmlescape($type) . '">';
        match ($type) {
            self::TYPE_CURATIF     => self::curatifCreationFields(),
            self::TYPE_PREVENTIF   => self::preventifCreationFields(),
            self::TYPE_TRIMESTRIEL => self::trimestrielCreationFields(),
        };
        Html::closeForm();
        echo '</div></div></div></div></div>';
    }

    /** Curatif : tickets pris en compte, en cours, résolus ou clos, sans rapport. */
    private static function curatifCreationFields(): void
    {
        $tickets = self::ticketsWithoutReport();
        if ($tickets === []) {
            echo '<p class="text-muted mb-0">' . htmlescape(__('Aucun ticket pris en compte sans rapport curatif.', 'rapport')) . '</p>';
            return;
        }
        echo '<label class="form-label">' . htmlescape(Ticket::getTypeName(1))
            . Hint::icon(__('Le contrat est repris automatiquement : celui du ticket, sinon celui qui couvre son équipement (onglet « Éléments » du contrat).', 'rapport')) . '</label>';
        Dropdown::showFromArray('tickets_id', $tickets, ['width' => '100%', 'display_emptychoice' => true]);
        echo self::createButton('');
    }

    /** Préventif : « Contrat — ESN → client final » + début de visite. */
    private static function preventifCreationFields(): void
    {
        echo '<label class="form-label">' . htmlescape(__('Contrat — ESN → client final', 'rapport')) . '</label>';
        Dropdown::showFromArray('_contract_client', self::contractClientChoices(), ['width' => '100%', 'display_emptychoice' => true]);
        echo '<label class="form-label mt-2">' . htmlescape(__('Début de la visite', 'rapport')) . '</label>';
        Html::showDateTimeField('date_begin', ['value' => $_SESSION['glpi_currenttime'], 'maybeempty' => false]);
        echo self::createButton('mt-2');
    }

    /** Trimestriel : contrat + client final + trimestre (précédent par défaut). */
    private static function trimestrielCreationFields(): void
    {
        echo '<label class="form-label">' . htmlescape(__('Contrat — ESN → client final', 'rapport')) . '</label>';
        Dropdown::showFromArray('_contract_client', self::contractClientChoices(), ['width' => '100%', 'display_emptychoice' => true]);
        echo self::quarterSelect();
        echo self::createButton('mt-2');
    }

    private static function createButton(string $class): string
    {
        return '<button class="btn btn-primary ' . $class . '" name="add" value="1"><i class="ti ti-plus me-1"></i>' . htmlescape(__('Créer', 'rapport')) . '</button>';
    }

    private static function quarterSelect(): string
    {
        $html = '<label class="form-label mt-2">' . htmlescape(__('Trimestre', 'rapport')) . '</label><select class="form-select" name="_quarter">';
        foreach (Builder::selectableQuarters() as $index => $q) {
            // Le trimestre précédent est proposé par défaut.
            $html .= '<option value="' . $q['year'] . '-' . $q['quarter'] . '"' . ($index === 1 ? ' selected' : '') . '>'
                . htmlescape($q['label'] . ($index === 0 ? ' (' . __('en cours', 'rapport') . ')' : '')) . '</option>';
        }
        return $html . '</select>';
    }

    /**
     * Tickets pris en compte, en cours, résolus ou clos, sans rapport curatif
     * (une entrée par ticket, avec son client final).
     *
     * @return array<int, string>
     */
    private static function ticketsWithoutReport(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $choices = [];
        foreach (
            $DB->request([
                'SELECT'    => ['glpi_tickets.id', 'glpi_tickets.name', 'glpi_tickets.entities_id'],
                'FROM'      => 'glpi_tickets',
                'LEFT JOIN' => [
                    self::getTable() => ['ON' => [
                        self::getTable() => 'tickets_id',
                        'glpi_tickets'   => 'id',
                        ['AND' => [self::getTable() . '.type' => self::TYPE_CURATIF]],
                    ]],
                ],
                'WHERE'     => [
                    'glpi_tickets.is_deleted' => 0,
                    'glpi_tickets.status'     => [CommonITILObject::ASSIGNED, CommonITILObject::PLANNED, CommonITILObject::WAITING, CommonITILObject::SOLVED, CommonITILObject::CLOSED],
                    self::getTable() . '.id'  => null,
                ] + getEntitiesRestrictCriteria('glpi_tickets'),
                'ORDER'     => ['glpi_tickets.date DESC'],
                'LIMIT'     => 300,
            ]) as $row
        ) {
            $choices[(int) $row['id']] = sprintf('#%d – %s — %s', $row['id'], $row['name'], EntityConfig::entityName((int) $row['entities_id']));
        }
        return $choices;
    }

    /**
     * Restrictions posées par les autres plugins sur la liste des contrats, par exemple un
     * ingénieur limité à ceux dont il est responsable.
     *
     * @return array<mixed>
     */
    private static function contractScope(): array
    {
        return SQLProvider::getDefaultWhereCriteria(Contract::class) ?: [new QueryExpression('true')];
    }

    /**
     * Choix « Contrat — ESN → client final » (valeur « contrat:client »).
     *
     * @return array<string, string>
     */
    public static function contractClientChoices(?int $only_contract = null): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where   = ['is_deleted' => 0, 'is_template' => 0] + getEntitiesRestrictCriteria(Contract::getTable(), '', '', true);
        $where[] = self::contractScope();
        if ($only_contract !== null) {
            $where['id'] = $only_contract;
        }
        $choices = [];
        foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => $where, 'ORDER' => ['name ASC']]) as $row) {
            $contract         = new Contract();
            $contract->fields = $row;
            $entity           = (int) $row['entities_id'];
            $name             = (string) $row['name'] . (!empty($row['num']) ? ' (' . $row['num'] . ')' : '');
            $allowed          = Session::haveAccessToEntity($entity);
            if (EntityConfig::isDirectSale($entity)) {
                if ($allowed) {
                    $choices[$row['id'] . ':' . $entity] = sprintf(__('%1$s — %2$s (vente directe)', 'rapport'), $name, EntityConfig::entityName($entity));
                }
                continue;
            }
            $esn = EntityConfig::entityName($entity);
            if ($allowed) {
                $choices[$row['id'] . ':0'] = sprintf(__('%1$s — %2$s → général', 'rapport'), $name, $esn);
            }
            foreach (EntityConfig::clientEntities($contract) as $client) {
                if (Session::haveAccessToEntity($client)) {
                    $choices[$row['id'] . ':' . $client] = sprintf('%s — %s → %s', $name, $esn, EntityConfig::entityName($client));
                }
            }
        }
        return $choices;
    }

    /** Onglet du ticket : rapport curatif existant, ou création. */
    public static function showForTicket(Ticket $ticket): void
    {
        $report = new self();
        echo '<div class="p-3">';
        if ($report->getFromDBByCrit(['type' => self::TYPE_CURATIF, 'tickets_id' => $ticket->getID()])) {
            echo '<p>' . self::statusBadge((int) $report->fields['status'], $report->isReceived(), self::clientDecisionFor($report->getID())) . ' '
                . '<a href="' . htmlescape($report->getLinkURL()) . '">' . htmlescape($report->fields['reference'] . ' – ' . $report->fields['name']) . '</a></p>';
            echo '</div>';
            return;
        }

        echo '<p class="text-muted">' . htmlescape(__('Aucun rapport curatif pour ce ticket.', 'rapport'))
            . Hint::icon(__('Un ticket n\'est compté dans le trimestriel que si son rapport curatif est validé.', 'rapport')) . '</p>';
        if (!self::canCreate()) {
            echo '</div>';
            return;
        }
        if ((int) $ticket->fields['status'] === CommonITILObject::INCOMING) {
            echo '<div class="alert alert-info">' . htmlescape(__('Le ticket doit être pris en compte avant de rédiger son rapport.', 'rapport')) . '</div></div>';
            return;
        }
        echo '<form method="post" action="' . htmlescape(self::getFormURL()) . '" class="d-flex flex-wrap gap-2 align-items-end">';
        echo '<input type="hidden" name="type" value="' . self::TYPE_CURATIF . '">';
        echo '<input type="hidden" name="tickets_id" value="' . (int) $ticket->getID() . '">';
        echo '<div><label class="form-label">' . htmlescape(Contract::getTypeName(1)) . '</label>';
        Contract::dropdown([
            'name'   => 'contracts_id',
            'value'  => Builder::ticketContract($ticket->getID()),
            'entity' => (int) $ticket->fields['entities_id'],
            'width'  => '24rem',
        ]);
        echo '</div><div><button class="btn btn-primary" name="add" value="1"><i class="ti ti-plus me-1"></i>'
            . htmlescape(__('Créer le rapport curatif', 'rapport')) . '</button></div>';
        Html::closeForm();
        echo '</div>';
    }

    /**
     * Rapport curatif d'un ticket tel que le client connecté peut le voir :
     * envoyé (statuts visibles par le client) et dans ses entités. Sinon null.
     */
    public static function clientReportForTicket(int $tickets_id): ?self
    {
        $report = new self();
        if (
            $tickets_id <= 0
            || !$report->getFromDBByCrit([
                'type'       => self::TYPE_CURATIF,
                'tickets_id' => $tickets_id,
                'status'     => self::CLIENT_VISIBLE_STATUSES,
            ] + getEntitiesRestrictCriteria(self::getTable()))
        ) {
            return null;
        }
        return $report->canViewItem() ? $report : null;
    }

    /** Onglet du ticket côté client : rapport envoyé et confirmation de réception. */
    public static function showForTicketClient(Ticket $ticket): void
    {
        $report = self::clientReportForTicket($ticket->getID());
        if ($report === null) {
            echo '<div class="p-3 text-muted">' . htmlescape(__('Aucun rapport envoyé pour ce ticket.', 'rapport')) . '</div>';
            return;
        }
        $report->showForm($report->getID());
    }

    /**
     * Rapports d'un contrat que l'utilisateur peut ouvrir : ceux de ses entités.
     *
     * @return array<mixed>
     */
    private static function contractReportsCriteria(int $contracts_id): array
    {
        return ['contracts_id' => $contracts_id] + getEntitiesRestrictCriteria(self::getTable());
    }

    /** Onglet du contrat (équipe) : rapports du contrat et création préventif / trimestriel. */
    public static function showForContract(Contract $contract): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $cid = $contract->getID();
        echo '<div class="p-3">';

        if (self::canCreate()) {
            $url     = htmlescape(self::getFormURL());
            $choices = self::contractClientChoices($cid);
            // Rien n'est choisi d'avance quand il y a un choix à faire.
            $select = ['width' => '100%', 'display_emptychoice' => count($choices) !== 1];
            echo '<div class="row g-3 mb-3">';

            echo '<div class="col-md-6"><div class="card"><div class="card-body">';
            echo '<h4>' . htmlescape(__('Nouvelle visite préventive', 'rapport')) . '</h4>';
            echo '<form method="post" action="' . $url . '"><input type="hidden" name="type" value="' . self::TYPE_PREVENTIF . '">';
            echo '<label class="form-label">' . htmlescape(__('Client final', 'rapport')) . '</label>';
            Dropdown::showFromArray('_contract_client', $choices, $select);
            echo '<label class="form-label mt-2">' . htmlescape(__('Début de la visite', 'rapport')) . '</label>';
            Html::showDateTimeField('date_begin', ['value' => $_SESSION['glpi_currenttime'], 'maybeempty' => false]);
            echo '<button class="btn btn-primary mt-2" name="add" value="1"><i class="ti ti-plus me-1"></i>' . htmlescape(__('Créer le rapport préventif', 'rapport')) . '</button>';
            Html::closeForm();
            echo '</div></div></div>';

            echo '<div class="col-md-6"><div class="card"><div class="card-body">';
            echo '<h4>' . htmlescape(__('Nouveau rapport trimestriel', 'rapport')) . '</h4>';
            echo '<form method="post" action="' . $url . '"><input type="hidden" name="type" value="' . self::TYPE_TRIMESTRIEL . '">';
            echo '<label class="form-label">' . htmlescape(__('Client final', 'rapport')) . '</label>';
            Dropdown::showFromArray('_contract_client', $choices, $select);
            echo self::quarterSelect();
            echo '<button class="btn btn-primary mt-2" name="add" value="1"><i class="ti ti-plus me-1"></i>' . htmlescape(__('Créer', 'rapport')) . '</button>';
            Html::closeForm();
            echo '</div></div></div>';

            echo '</div>';
        }

        $rows = $DB->request(['FROM' => self::getTable(), 'WHERE' => self::contractReportsCriteria($cid), 'ORDER' => ['date_begin DESC', 'id DESC']]);
        if (count($rows) === 0) {
            echo '<p class="text-muted">' . htmlescape(__('Aucun rapport pour ce contrat.', 'rapport')) . '</p></div>';
            return;
        }
        echo '<table class="table table-striped table-hover"><thead><tr>'
            . '<th>' . htmlescape(__('Référence', 'rapport')) . '</th><th>' . htmlescape(__('Rapport', 'rapport')) . '</th>'
            . '<th>' . htmlescape(__('Client final', 'rapport')) . '</th><th>' . htmlescape(__('Statut', 'rapport')) . '</th>'
            . '<th>' . htmlescape(__('Date', 'rapport')) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td><a href="' . htmlescape(self::getFormURLWithID((int) $row['id'])) . '">' . htmlescape((string) $row['reference']) . '</a></td>'
                . '<td>' . htmlescape((string) $row['name']) . '</td>'
                . '<td>' . htmlescape((int) $row['entities_id_client'] > 0 ? EntityConfig::entityName((int) $row['entities_id_client']) : __('Général', 'rapport')) . '</td>'
                . '<td>' . self::statusBadge((int) $row['status'], !empty($row['date_received']), self::clientDecisionFor((int) $row['id'])) . '</td>'
                . '<td>' . htmlescape((string) Html::convDateTime($row['date_begin'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    // ------------------------------------------------------------------
    // Recherche
    // ------------------------------------------------------------------

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();
        $t   = $this->getTable();

        $tab[] = ['id' => '2', 'table' => $t, 'field' => 'id', 'name' => __('ID'), 'datatype' => 'number', 'massiveaction' => false];
        $tab[] = ['id' => (string) self::SEARCH_OPTION_TYPE, 'table' => $t, 'field' => 'type', 'name' => __('Type', 'rapport'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '4', 'table' => $t, 'field' => 'status', 'name' => __('Statut', 'rapport'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '5', 'table' => 'glpi_tickets', 'field' => 'name', 'name' => Ticket::getTypeName(1), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '6', 'table' => 'glpi_contracts', 'field' => 'name', 'name' => Contract::getTypeName(1), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '7', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id', 'name' => __('Rédacteur', 'rapport'), 'datatype' => 'dropdown', 'right' => 'all', 'massiveaction' => false];
        $tab[] = ['id' => '8', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_validator', 'name' => __('Valideur', 'rapport'), 'datatype' => 'dropdown', 'right' => 'all', 'massiveaction' => false];
        $tab[] = ['id' => '9', 'table' => $t, 'field' => 'date_begin', 'name' => __('Date (ticket, visite ou début de période)', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '10', 'table' => $t, 'field' => 'date_validation', 'name' => __('Date de validation', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '11', 'table' => $t, 'field' => 'date_sent', 'name' => __('Date d\'envoi', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '12', 'table' => $t, 'field' => 'date_received', 'name' => __('Réception confirmée le', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '13', 'table' => $t, 'field' => 'reference', 'name' => __('Référence', 'rapport'), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '14', 'table' => 'glpi_entities', 'field' => 'name', 'linkfield' => 'entities_id_client', 'name' => __('Client final', 'rapport'), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '15', 'table' => 'glpi_entities', 'field' => 'name', 'linkfield' => 'entities_id_esn', 'name' => __('ESN', 'rapport'), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '16', 'table' => $t, 'field' => 'date_creation', 'name' => __('Creation date'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '17', 'table' => $t, 'field' => 'date_submit', 'name' => __('Soumis le', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '80', 'table' => 'glpi_entities', 'field' => 'name', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false];

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        switch ($field) {
            case 'type':
                return htmlescape(self::getTypes()[$values[$field]] ?? '');
            case 'status':
                return self::statusBadge((int) $values[$field]);
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;
        $options['value']   = $values[$field] ?? '';
        switch ($field) {
            case 'type':
                return Dropdown::showFromArray($name, self::getTypes(), $options);
            case 'status':
                return Dropdown::showFromArray($name, self::getStatuses(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
