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
use CommonITILActor;
use Config;
use Contract;
use Dropdown;
use GLPIMailer;
use GLPIPDF;
use Html;
use Log;
use Session;
use Symfony\Component\Mime\Address;
use Ticket;
use User;
use UserEmail;

/**
 * Rapport d'intervention (curatif, préventif ou trimestriel).
 *
 * Circuit : brouillon → soumis → validé → envoyé → reçu.
 *  - seul un brouillon est modifiable ;
 *  - la validation exige le droit « Valider » et n'est JAMAIS possible pour le
 *    rédacteur du rapport ;
 *  - à la validation, le contenu complet est figé dans « frozen_content » (JSON) :
 *    l'affichage, le PDF et l'envoi s'appuient ensuite uniquement sur ce figé.
 */
class Report extends CommonDBTM
{
    public static string $rightname = 'plugin_rapport_report';

    public bool $dohistory = true;

    /** Champs volumineux ou techniques exclus de l'historique. */
    public array $history_blacklist = ['frozen_content', 'chronology', 'ack_token', 'date_mod'];

    /** Droit spécifique : valider les rapports des autres. */
    public const VALIDATE = 1024;

    public const TYPE_CURATIF     = 'curatif';
    public const TYPE_PREVENTIF   = 'preventif';
    public const TYPE_TRIMESTRIEL = 'trimestriel';

    public const STATUS_DRAFT     = 1;
    public const STATUS_SUBMITTED = 2;
    public const STATUS_VALIDATED = 3;
    public const STATUS_SENT      = 4;
    public const STATUS_RECEIVED  = 5;

    public const RESULT_OK    = 1;
    public const RESULT_WATCH = 2;
    public const RESULT_KO    = 3;
    public const RESULT_NA    = 4;

    public const FIX_DONE       = 1;
    public const FIX_WORKAROUND = 2;
    public const FIX_PENDING    = 3;
    public const FIX_NA         = 4;

    public const PRIORITY_HIGH   = 1;
    public const PRIORITY_MEDIUM = 2;
    public const PRIORITY_LOW    = 3;

    /** Champs jamais modifiables par le formulaire (gérés par le circuit). */
    private const PROTECTED_FIELDS = [
        'type', 'status', 'tickets_id', 'users_id', 'users_id_validator', 'date_submit',
        'date_validation', 'rejection_comment', 'date_sent', 'sent_to', 'users_id_sender',
        'ack_token', 'date_received', 'received_by', 'frozen_content',
        'sla_tto_respected', 'sla_ttr_respected', 'entities_id', 'is_recursive',
    ];

    /** Champs que le rédacteur saisit (brouillon uniquement). */
    private const EDITABLE_FIELDS = [
        self::TYPE_CURATIF     => [
            'name', 'contracts_id', 'description', 'chronology', 'impact',
            'plugin_rapport_causecategories_id', 'cause', 'solution', 'tests',
            'follow_up_actions', 'interruption_minutes', 'fix_status',
        ],
        self::TYPE_PREVENTIF   => ['name', 'date_begin', 'conclusion'],
        self::TYPE_TRIMESTRIEL => ['name', 'action_plan', 'conclusion'],
    ];

    /** Mise à jour interne du circuit : contourne le verrou « brouillon uniquement ». */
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

    /** @return array<int, string> */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_DRAFT     => __('Brouillon', 'rapport'),
            self::STATUS_SUBMITTED => __('À valider', 'rapport'),
            self::STATUS_VALIDATED => __('Validé', 'rapport'),
            self::STATUS_SENT      => __('Envoyé au client', 'rapport'),
            self::STATUS_RECEIVED  => __('Reçu par le client', 'rapport'),
        ];
    }

    /** @return array<int, string> */
    public static function getResults(): array
    {
        return [
            self::RESULT_OK    => __('Conforme', 'rapport'),
            self::RESULT_WATCH => __('À surveiller', 'rapport'),
            self::RESULT_KO    => __('Non conforme', 'rapport'),
            self::RESULT_NA    => __('Sans objet', 'rapport'),
        ];
    }

    /** @return array<int, string> */
    public static function getFixStatuses(): array
    {
        return [
            self::FIX_DONE       => __('Correction définitive réalisée', 'rapport'),
            self::FIX_WORKAROUND => __('Contournement en place', 'rapport'),
            self::FIX_PENDING    => __('Correction définitive en cours', 'rapport'),
            self::FIX_NA         => __('Sans objet', 'rapport'),
        ];
    }

    /** @return array<int, string> */
    public static function getPriorities(): array
    {
        return [
            self::PRIORITY_HIGH   => __('Haute', 'rapport'),
            self::PRIORITY_MEDIUM => __('Moyenne', 'rapport'),
            self::PRIORITY_LOW    => __('Basse', 'rapport'),
        ];
    }

    private static function statusBadge(int $status): string
    {
        $colors = [
            self::STATUS_DRAFT     => 'bg-secondary',
            self::STATUS_SUBMITTED => 'bg-warning',
            self::STATUS_VALIDATED => 'bg-info',
            self::STATUS_SENT      => 'bg-primary',
            self::STATUS_RECEIVED  => 'bg-success',
        ];
        return sprintf(
            '<span class="badge %s text-white">%s</span>',
            $colors[$status] ?? 'bg-secondary',
            htmlescape(self::getStatuses()[$status] ?? '')
        );
    }

    // ------------------------------------------------------------------
    // Droits
    // ------------------------------------------------------------------

    public function getRights($interface = 'central')
    {
        $rights = parent::getRights($interface);
        $rights[self::VALIDATE] = __('Valider', 'rapport');
        return $rights;
    }

    public function isDraft(): bool
    {
        return (int) ($this->fields['status'] ?? 0) === self::STATUS_DRAFT;
    }

    public function isFrozen(): bool
    {
        return (int) ($this->fields['status'] ?? 0) >= self::STATUS_VALIDATED;
    }

    public function isAuthor(): bool
    {
        return (int) $this->fields['users_id'] === (int) Session::getLoginUserID();
    }

    public function canUpdateItem(): bool
    {
        return $this->isDraft() && parent::canUpdateItem();
    }

    public function canPurgeItem(): bool
    {
        return $this->isDraft() && parent::canPurgeItem();
    }

    public function canValidate(): bool
    {
        return (int) ($this->fields['status'] ?? 0) === self::STATUS_SUBMITTED
            && Session::haveRight(self::$rightname, self::VALIDATE)
            && !$this->isAuthor()
            && $this->checkEntity();
    }

    public function canSend(): bool
    {
        return in_array((int) $this->fields['status'], [self::STATUS_VALIDATED, self::STATUS_SENT], true)
            && (Session::haveRight(self::$rightname, UPDATE) || Session::haveRight(self::$rightname, self::VALIDATE))
            && $this->checkEntity();
    }

    // ------------------------------------------------------------------
    // Onglets
    // ------------------------------------------------------------------

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(Log::class, $tabs, $options);
        return $tabs;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canView() || $withtemplate) {
            return '';
        }
        if ($item instanceof Ticket) {
            $nb = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(self::getTable(), ['type' => self::TYPE_CURATIF, 'tickets_id' => $item->getID()])
                : 0;
            return self::createTabEntry(__('Rapport curatif', 'rapport'), $nb, $item::class, self::getIcon());
        }
        if ($item instanceof Contract) {
            $nb = $_SESSION['glpishow_count_on_tabs']
                ? countElementsInTable(self::getTable(), ['contracts_id' => $item->getID()])
                : 0;
            return self::createTabEntry(self::getTypeName(2), $nb, $item::class, self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Ticket) {
            self::showForTicket($item);
        } elseif ($item instanceof Contract) {
            self::showForContract($item);
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Création et mise à jour
    // ------------------------------------------------------------------

    public function prepareInputForAdd($input)
    {
        $type = (string) ($input['type'] ?? '');
        if (!isset(self::getTypes()[$type])) {
            Session::addMessageAfterRedirect(__('Type de rapport inconnu.', 'rapport'), false, ERROR);
            return false;
        }

        $base = [
            'type'     => $type,
            'status'   => self::STATUS_DRAFT,
            'users_id' => (int) Session::getLoginUserID(),
        ];

        switch ($type) {
            case self::TYPE_CURATIF:
                $ticket = new Ticket();
                if (!$ticket->getFromDB((int) ($input['tickets_id'] ?? 0)) || !$ticket->canViewItem()) {
                    Session::addMessageAfterRedirect(__('Ticket introuvable.', 'rapport'), false, ERROR);
                    return false;
                }
                if (countElementsInTable(self::getTable(), ['type' => self::TYPE_CURATIF, 'tickets_id' => $ticket->getID()]) > 0) {
                    Session::addMessageAfterRedirect(__('Ce ticket a déjà un rapport curatif.', 'rapport'), false, ERROR);
                    return false;
                }
                $data = ['tickets_id' => $ticket->getID()] + Builder::prefillCuratif($ticket);
                if ((int) $data['contracts_id'] === 0) {
                    Session::addMessageAfterRedirect(
                        __('Aucun contrat n\'est lié à ce ticket : sélectionnez-le dans le rapport, sinon il ne comptera dans aucun trimestriel.', 'rapport'),
                        false,
                        WARNING
                    );
                }
                return $base + $data;

            case self::TYPE_PREVENTIF:
                $contract = $this->loadContract($input);
                if ($contract === null) {
                    return false;
                }
                $date = self::normalizeDateTime($input['date_begin'] ?? null) ?? $_SESSION['glpi_currenttime'];
                return $base + [
                    'contracts_id' => $contract->getID(),
                    'entities_id'  => (int) $contract->fields['entities_id'],
                    'is_recursive' => (int) $contract->fields['is_recursive'],
                    'date_begin'   => $date,
                    'name'         => sprintf(
                        __('Visite préventive – %1$s – %2$s', 'rapport'),
                        $contract->getName(),
                        Html::convDate($date)
                    ),
                ];

            case self::TYPE_TRIMESTRIEL:
                $contract = $this->loadContract($input);
                if ($contract === null) {
                    return false;
                }
                $year    = max(2000, min(2100, (int) ($input['year'] ?? date('Y'))));
                $quarter = (int) ($input['quarter'] ?? (int) ceil(date('n') / 3));
                [$begin, $end] = Builder::quarterBounds($year, $quarter);
                $exists = countElementsInTable(self::getTable(), [
                    'type'         => self::TYPE_TRIMESTRIEL,
                    'contracts_id' => $contract->getID(),
                    'date_begin'   => $begin,
                ]);
                if ($exists > 0) {
                    Session::addMessageAfterRedirect(__('Un rapport trimestriel existe déjà pour ce contrat et ce trimestre.', 'rapport'), false, ERROR);
                    return false;
                }
                return $base + [
                    'contracts_id' => $contract->getID(),
                    'entities_id'  => (int) $contract->fields['entities_id'],
                    'is_recursive' => (int) $contract->fields['is_recursive'],
                    'date_begin'   => $begin,
                    'date_end'     => $end,
                    'name'         => sprintf(
                        __('Rapport trimestriel – %1$s – T%2$d %3$d', 'rapport'),
                        $contract->getName(),
                        $quarter,
                        $year
                    ),
                ];
        }

        return false;
    }

    /** Date saisie au format GLPI (Y-m-d H:i[:s]), ou null si invalide. */
    private static function normalizeDateTime(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    /**
     * Contrat utilisable pour ce rapport : visible par l'utilisateur et dans
     * l'entité du rapport (ou une entité parente si le contrat est récursif).
     */
    private function isContractAllowed(int $contracts_id): bool
    {
        $contract = new Contract();
        if (!$contract->getFromDB($contracts_id) || !$contract->canViewItem()) {
            return false;
        }
        $report_entity   = (int) $this->fields['entities_id'];
        $contract_entity = (int) $contract->fields['entities_id'];
        if ($contract_entity === $report_entity) {
            return true;
        }
        return (int) $contract->fields['is_recursive'] === 1
            && in_array($contract_entity, getAncestorsOf('glpi_entities', $report_entity), false);
    }

    /**
     * Écrit directement les indicateurs SLA : CommonDBTM::update() compare avec « != »
     * et ne verrait pas un passage de NULL (pas de SLA) à 0 (dépassé).
     */
    private function writeSlaFlags(Ticket $ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $flags = Builder::slaFlags($ticket);
        $DB->update(self::getTable(), $flags, ['id' => $this->getID()]);
        $this->fields = array_merge($this->fields, $flags);
    }

    private function loadContract(array $input): ?Contract
    {
        $contract = new Contract();
        if (!$contract->getFromDB((int) ($input['contracts_id'] ?? 0)) || !$contract->canViewItem()) {
            Session::addMessageAfterRedirect(__('Contrat introuvable.', 'rapport'), false, ERROR);
            return null;
        }
        return $contract;
    }

    public function post_addItem()
    {
        if ($this->fields['type'] === self::TYPE_PREVENTIF) {
            Builder::seedPreventif($this->getID(), (int) $this->fields['contracts_id']);
        }
    }

    public function prepareInputForUpdate($input)
    {
        if ($this->workflow_update) {
            return $input;
        }

        if (!$this->isDraft()) {
            Session::addMessageAfterRedirect(
                __('Seul un rapport en brouillon peut être modifié.', 'rapport'),
                false,
                ERROR
            );
            return false;
        }

        $allowed = self::EDITABLE_FIELDS[$this->fields['type']] ?? [];
        foreach (array_keys($input) as $key) {
            if ($key === 'id' || str_starts_with((string) $key, '_')) {
                continue;
            }
            if (in_array($key, self::PROTECTED_FIELDS, true) || !in_array($key, $allowed, true)) {
                unset($input[$key]);
            }
        }

        if (isset($input['contracts_id']) && (int) $input['contracts_id'] > 0) {
            if (!$this->isContractAllowed((int) $input['contracts_id'])) {
                Session::addMessageAfterRedirect(
                    __('Ce contrat n\'est pas accessible ou n\'appartient pas à l\'entité du rapport : il n\'a pas été enregistré.', 'rapport'),
                    false,
                    ERROR
                );
                unset($input['contracts_id']);
            }
        }
        if (array_key_exists('date_begin', $input)) {
            $date = self::normalizeDateTime($input['date_begin']);
            if ($date === null) {
                unset($input['date_begin']);
            } else {
                $input['date_begin'] = $date;
            }
        }
        if (isset($input['interruption_minutes'])) {
            $input['interruption_minutes'] = max(0, (int) $input['interruption_minutes']);
        }
        if (isset($input['fix_status']) && !isset(self::getFixStatuses()[(int) $input['fix_status']])) {
            $input['fix_status'] = 0;
        }

        return $input;
    }

    /**
     * Enregistre les lignes d'un préventif (équipements, contrôles, recommandations).
     * Brouillon uniquement ; chaque ligne est filtrée sur l'identifiant du rapport.
     */
    public function saveDetails(array $post): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!$this->isDraft() || $this->fields['type'] !== self::TYPE_PREVENTIF) {
            return;
        }

        $id      = $this->getID();
        $results = self::getResults();

        foreach (['_controls' => 'glpi_plugin_rapport_controls', '_equipments' => 'glpi_plugin_rapport_equipments'] as $key => $table) {
            foreach ((array) ($post[$key] ?? []) as $row_id => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $result = (int) ($row['result'] ?? 0);
                $DB->update($table, [
                    'result'  => isset($results[$result]) ? $result : 0,
                    'comment' => trim((string) ($row['comment'] ?? '')),
                ], [
                    'id'                        => (int) $row_id,
                    'plugin_rapport_reports_id' => $id,
                ]);
            }
        }

        $priorities = self::getPriorities();
        foreach ((array) ($post['_recommendations'] ?? []) as $row_id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $where   = ['id' => (int) $row_id, 'plugin_rapport_reports_id' => $id];
            $content = trim((string) ($row['content'] ?? ''));
            if (!empty($row['delete']) || $content === '') {
                $DB->delete('glpi_plugin_rapport_recommendations', $where);
                continue;
            }
            $priority = (int) ($row['priority'] ?? self::PRIORITY_MEDIUM);
            $DB->update('glpi_plugin_rapport_recommendations', [
                'content'  => $content,
                'priority' => isset($priorities[$priority]) ? $priority : self::PRIORITY_MEDIUM,
            ], $where);
        }
        foreach ((array) ($post['_new_recommendations'] ?? []) as $row) {
            $content = is_array($row) ? trim((string) ($row['content'] ?? '')) : '';
            if ($content === '') {
                continue;
            }
            $priority = (int) ($row['priority'] ?? self::PRIORITY_MEDIUM);
            $DB->insert('glpi_plugin_rapport_recommendations', [
                'plugin_rapport_reports_id' => $id,
                'content'                   => $content,
                'priority'                  => isset($priorities[$priority]) ? $priority : self::PRIORITY_MEDIUM,
            ]);
        }
    }

    public function cleanDBonPurge()
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (['glpi_plugin_rapport_controls', 'glpi_plugin_rapport_equipments', 'glpi_plugin_rapport_recommendations'] as $table) {
            $DB->delete($table, ['plugin_rapport_reports_id' => $this->getID()]);
        }
    }

    // ------------------------------------------------------------------
    // Circuit
    // ------------------------------------------------------------------

    private function workflowUpdate(array $fields): bool
    {
        $this->workflow_update = true;
        try {
            return $this->update(['id' => $this->getID()] + $fields);
        } finally {
            $this->workflow_update = false;
        }
    }

    /** Actualise les données reprises du ticket (curatif, brouillon). */
    public function refreshFromTicket(): bool
    {
        if (!$this->isDraft() || $this->fields['type'] !== self::TYPE_CURATIF) {
            return false;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $this->fields['tickets_id'])) {
            return false;
        }
        $this->writeSlaFlags($ticket);
        return $this->workflowUpdate(['chronology' => Builder::chronology($ticket)]);
    }

    public function submit(): bool
    {
        if (!$this->canUpdateItem() || !self::canUpdate()) {
            return false;
        }

        // Champs comptables obligatoires (le trimestriel en dépend).
        $missing = [];
        if ($this->fields['type'] === self::TYPE_CURATIF) {
            if (trim((string) $this->fields['description']) === '') {
                $missing[] = __('Description de l\'incident', 'rapport');
            }
            if ((int) $this->fields['plugin_rapport_causecategories_id'] === 0) {
                $missing[] = CauseCategory::getTypeName(1);
            }
            if ((int) $this->fields['fix_status'] === 0) {
                $missing[] = __('Correction définitive', 'rapport');
            }
        } elseif ($this->fields['type'] === self::TYPE_PREVENTIF) {
            $unrated = countElementsInTable('glpi_plugin_rapport_controls', [
                'plugin_rapport_reports_id' => $this->getID(),
                'result'                    => 0,
            ]);
            if ($unrated > 0) {
                $missing[] = sprintf(__('Résultat de %d contrôle(s)', 'rapport'), $unrated);
            }
        }
        if ($missing !== []) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(
                    __('Soumission impossible, à renseigner : %s.', 'rapport'),
                    implode(', ', $missing)
                )),
                false,
                ERROR
            );
            return false;
        }
        if ($this->fields['type'] === self::TYPE_CURATIF && (int) $this->fields['contracts_id'] === 0) {
            Session::addMessageAfterRedirect(
                __('Attention : sans contrat, ce curatif ne sera compté dans aucun rapport trimestriel.', 'rapport'),
                false,
                WARNING
            );
        }
        return $this->workflowUpdate([
            'status'            => self::STATUS_SUBMITTED,
            'date_submit'       => $_SESSION['glpi_currenttime'],
            'rejection_comment' => '',
        ]);
    }

    public function reject(string $comment): bool
    {
        if (
            (int) $this->fields['status'] !== self::STATUS_SUBMITTED
            || !Session::haveRight(self::$rightname, self::VALIDATE)
            || $this->isAuthor()
            || !$this->checkEntity()
        ) {
            return false;
        }
        if ($comment === '') {
            Session::addMessageAfterRedirect(__('Le motif du renvoi est obligatoire.', 'rapport'), false, ERROR);
            return false;
        }
        return $this->workflowUpdate([
            'status'            => self::STATUS_DRAFT,
            'rejection_comment' => $comment,
        ]);
    }

    /**
     * Validation : recalcule une dernière fois les données automatiques, puis fige
     * l'intégralité du rapport.
     */
    public function validate(): bool
    {
        if (!$this->canValidate()) {
            Session::addMessageAfterRedirect(
                __('Validation impossible : droit « Valider » requis, et le rédacteur ne peut pas valider son propre rapport.', 'rapport'),
                false,
                ERROR
            );
            return false;
        }

        if ($this->fields['type'] === self::TYPE_CURATIF) {
            $ticket = new Ticket();
            if ($ticket->getFromDB((int) $this->fields['tickets_id'])) {
                $this->writeSlaFlags($ticket);
            }
        }

        $this->fields['users_id_validator'] = (int) Session::getLoginUserID();
        $this->fields['date_validation']    = $_SESSION['glpi_currenttime'];

        return $this->workflowUpdate([
            'status'             => self::STATUS_VALIDATED,
            'users_id_validator' => $this->fields['users_id_validator'],
            'date_validation'    => $this->fields['date_validation'],
            'frozen_content'     => json_encode($this->buildSnapshot(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /** Envoi du PDF au client, avec un lien de confirmation de réception. */
    public function send(string $email): bool
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (!$this->canSend()) {
            return false;
        }
        if (!GLPIMailer::validateAddress($email)) {
            Session::addMessageAfterRedirect(__('Adresse e-mail invalide.', 'rapport'), false, ERROR);
            return false;
        }

        $token = $this->fields['ack_token'] ?: bin2hex(random_bytes(32));
        $link  = rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/rapport/front/ack.php?token=' . $token;

        try {
            $mailer = new GLPIMailer();
        } catch (\Throwable $e) {
            Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
            return false;
        }

        $sender = Config::getEmailSender((int) $this->fields['entities_id']);
        if (empty($sender['email'])) {
            Session::addMessageAfterRedirect(
                __('Aucune adresse d\'expéditeur n\'est configurée (Configuration > Notifications > Configuration des suivis par courriels).', 'rapport'),
                false,
                ERROR
            );
            return false;
        }
        $mail   = $mailer->getEmail();
        $mail->from(new Address((string) $sender['email'], (string) ($sender['name'] ?? '')));
        $mail->to(new Address($email));
        $mail->subject((string) $this->fields['name']);
        $mail->text(sprintf(
            __("Bonjour,\n\nVeuillez trouver ci-joint le rapport « %1\$s ».\n\nMerci de confirmer sa réception en ouvrant ce lien :\n%2\$s\n\nCordialement,\nAptitude Support", 'rapport'),
            $this->fields['name'],
            $link
        ));
        $mail->attach($this->generatePdf(), $this->getPdfFilename(), 'application/pdf');

        if (!$mailer->send()) {
            Session::addMessageAfterRedirect(
                sprintf(__('Échec de l\'envoi : %s', 'rapport'), htmlescape((string) $mailer->getError())),
                false,
                ERROR
            );
            return false;
        }

        return $this->workflowUpdate([
            'status'          => self::STATUS_SENT,
            'date_sent'       => $_SESSION['glpi_currenttime'],
            'sent_to'         => $email,
            'users_id_sender' => (int) Session::getLoginUserID(),
            'ack_token'       => $token,
        ]);
    }

    /** Réception confirmée (par le client via son lien, ou saisie par l'équipe). */
    public function markReceived(string $by): bool
    {
        if ((int) $this->fields['status'] !== self::STATUS_SENT) {
            return false;
        }
        return $this->workflowUpdate([
            'status'        => self::STATUS_RECEIVED,
            'date_received' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
            'received_by'   => mb_substr($by, 0, 255),
        ]);
    }

    /**
     * Confirmation par le client via le lien reçu par e-mail (aucune session GLPI).
     * Écriture directe en base : le circuit standard suppose un utilisateur connecté.
     *
     * @return self|null Le rapport concerné, ou null si le jeton est inconnu.
     */
    public static function acknowledgeByToken(string $token, string $name): ?self
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $report = new self();
        if (!$report->getFromDBByCrit(['ack_token' => $token])) {
            return null;
        }
        if ((int) $report->fields['status'] === self::STATUS_SENT) {
            $by  = trim($name) !== '' ? mb_substr(trim($name), 0, 150) : __('client', 'rapport');
            $now = date('Y-m-d H:i:s');
            $DB->update(self::getTable(), [
                'status'        => self::STATUS_RECEIVED,
                'date_received' => $now,
                'received_by'   => sprintf(__('%s (lien de confirmation)', 'rapport'), $by),
                'date_mod'      => $now,
            ], ['id' => $report->getID(), 'status' => self::STATUS_SENT]);
            $report->getFromDB($report->getID());
        }
        return $report;
    }

    /** Destinataire proposé : premier demandeur du ticket ayant une adresse. */
    public function getDefaultRecipient(): string
    {
        if ($this->fields['sent_to']) {
            return (string) $this->fields['sent_to'];
        }
        if ($this->fields['type'] !== self::TYPE_CURATIF) {
            return '';
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $this->fields['tickets_id'])) {
            return '';
        }
        foreach ($ticket->getUsers(CommonITILActor::REQUESTER) as $actor) {
            if (!empty($actor['alternative_email'])) {
                return (string) $actor['alternative_email'];
            }
            $email = UserEmail::getDefaultForUser((int) $actor['users_id']);
            if ($email) {
                return (string) $email;
            }
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Contenu (figé ou calculé à la volée)
    // ------------------------------------------------------------------

    /**
     * Contenu complet du rapport, avec tous les libellés résolus.
     * Pour un rapport validé, c'est le JSON figé qui fait foi.
     *
     * @return array<string, mixed>
     */
    public function getContent(): array
    {
        if ($this->isFrozen() && !empty($this->fields['frozen_content'])) {
            $content = json_decode((string) $this->fields['frozen_content'], true);
            if (is_array($content)) {
                return $content;
            }
        }
        return $this->buildSnapshot();
    }

    /** @return array<string, mixed> */
    public function buildSnapshot(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $f    = $this->fields;
        $snap = [
            'version'         => 1,
            'type'            => $f['type'],
            'type_label'      => self::getTypes()[$f['type']] ?? '',
            'name'            => (string) $f['name'],
            'entity'          => Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id'], false, true, false),
            'contract'        => Builder::contractName((int) $f['contracts_id']),
            'author'          => $f['users_id'] ? User::getFriendlyNameById((int) $f['users_id']) : '',
            'validator'       => !empty($f['users_id_validator']) ? User::getFriendlyNameById((int) $f['users_id_validator']) : '',
            'date_validation' => (string) ($f['date_validation'] ?? ''),
        ];

        switch ($f['type']) {
            case self::TYPE_CURATIF:
                $ticket = new Ticket();
                $has    = $ticket->getFromDB((int) $f['tickets_id']);
                $snap['ticket'] = [
                    'id'       => (int) $f['tickets_id'],
                    'title'    => $has ? (string) $ticket->fields['name'] : '',
                    'date'     => $has ? (string) $ticket->fields['date'] : '',
                    'solved'   => $has ? (string) ($ticket->fields['solvedate'] ?? '') : '',
                    'priority' => $has ? Ticket::getPriorityName((int) $ticket->fields['priority']) : '',
                    'tto_due'  => $has ? (string) ($ticket->fields['time_to_own'] ?? '') : '',
                    'ttr_due'  => $has ? (string) ($ticket->fields['time_to_resolve'] ?? '') : '',
                ];
                $snap['curatif'] = [
                    'description'          => (string) $f['description'],
                    'chronology'           => (string) $f['chronology'],
                    'impact'               => (string) $f['impact'],
                    'cause_category'       => (int) $f['plugin_rapport_causecategories_id'] > 0
                        ? Dropdown::getDropdownName(CauseCategory::getTable(), (int) $f['plugin_rapport_causecategories_id'], false, true, false)
                        : '',
                    'cause'                => (string) $f['cause'],
                    'solution'             => (string) $f['solution'],
                    'tests'                => (string) $f['tests'],
                    'follow_up_actions'    => (string) $f['follow_up_actions'],
                    'interruption_minutes' => (int) $f['interruption_minutes'],
                    'fix_status'           => self::getFixStatuses()[(int) $f['fix_status']] ?? '',
                    'sla_tto_respected'    => $f['sla_tto_respected'] === null ? null : (int) $f['sla_tto_respected'],
                    'sla_ttr_respected'    => $f['sla_ttr_respected'] === null ? null : (int) $f['sla_ttr_respected'],
                ];
                break;

            case self::TYPE_PREVENTIF:
                $results = self::getResults();
                $snap['preventif'] = [
                    'visit_date'      => (string) $f['date_begin'],
                    'conclusion'      => (string) $f['conclusion'],
                    'equipments'      => [],
                    'controls'        => [],
                    'recommendations' => [],
                ];
                foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_equipments', 'WHERE' => ['plugin_rapport_reports_id' => $this->getID()], 'ORDER' => ['name ASC']]) as $row) {
                    $snap['preventif']['equipments'][] = [
                        'name'    => (string) $row['name'],
                        'serial'  => (string) $row['serial'],
                        'result'  => $results[(int) $row['result']] ?? '',
                        'comment' => (string) $row['comment'],
                    ];
                }
                foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controls', 'WHERE' => ['plugin_rapport_reports_id' => $this->getID()], 'ORDER' => ['ranking ASC', 'id ASC']]) as $row) {
                    $snap['preventif']['controls'][] = [
                        'name'    => (string) $row['name'],
                        'result'  => $results[(int) $row['result']] ?? '',
                        'comment' => (string) $row['comment'],
                    ];
                }
                foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_recommendations', 'WHERE' => ['plugin_rapport_reports_id' => $this->getID()], 'ORDER' => ['priority ASC', 'id ASC']]) as $row) {
                    $snap['preventif']['recommendations'][] = [
                        'priority' => self::getPriorities()[(int) $row['priority']] ?? '',
                        'content'  => (string) $row['content'],
                    ];
                }
                break;

            case self::TYPE_TRIMESTRIEL:
                $stats = Builder::periodStats((int) $f['contracts_id'], (string) $f['date_begin'], (string) $f['date_end']);
                unset($stats['missing']); // information interne, jamais transmise au client
                $snap['trimestriel'] = [
                    'stats'       => $stats,
                    'action_plan' => (string) $f['action_plan'],
                    'conclusion'  => (string) $f['conclusion'],
                ];
                break;
        }

        return $snap;
    }

    public function generatePdf(): string
    {
        $pdf = new GLPIPDF(['font_size' => 9], null, (string) $this->fields['name']);
        $pdf->writeHTML(Renderer::html($this->getContent(), true), true, false, true);
        return $pdf->Output('', 'S');
    }

    public function getPdfFilename(): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) \Toolbox::slugify((string) $this->fields['name']));
        return ($name ?: 'rapport-' . $this->getID()) . '.pdf';
    }

    // ------------------------------------------------------------------
    // Affichage
    // ------------------------------------------------------------------

    public function showForm($ID, array $options = [])
    {
        if (!$this->getFromDB((int) $ID)) {
            echo '<div class="alert alert-info m-3">'
                . htmlescape(__('Un rapport se crée depuis l\'onglet « Rapport curatif » d\'un ticket, ou depuis l\'onglet « Rapports » d\'un contrat (préventif, trimestriel).', 'rapport'))
                . '</div>';
            return true;
        }
        $this->check($ID, READ);

        echo '<div class="container-fluid p-3">';
        $this->showHeaderCard();

        if ($this->canUpdateItem() && self::canUpdate()) {
            $this->showEditForm();
        } else {
            echo '<div class="card mb-3"><div class="card-body">';
            echo Renderer::html($this->getContent(), false);
            echo '</div></div>';
        }

        $this->showWorkflowActions();
        echo '</div>';

        return true;
    }

    private function showHeaderCard(): void
    {
        $f     = $this->fields;
        $items = [
            __('Type', 'rapport')      => htmlescape(self::getTypes()[$f['type']] ?? ''),
            __('Statut', 'rapport')    => self::statusBadge((int) $f['status']),
            __('Rédacteur', 'rapport') => htmlescape($f['users_id'] ? User::getFriendlyNameById((int) $f['users_id']) : ''),
        ];
        if ((int) $f['tickets_id'] > 0) {
            $items[Ticket::getTypeName(1)] = sprintf(
                '<a href="%s">%s</a>',
                htmlescape(Ticket::getFormURLWithID((int) $f['tickets_id'])),
                htmlescape(sprintf(__('Ticket %s', 'rapport'), $f['tickets_id']))
            );
        }
        if ((int) $f['contracts_id'] > 0) {
            $items[Contract::getTypeName(1)] = sprintf(
                '<a href="%s">%s</a>',
                htmlescape(Contract::getFormURLWithID((int) $f['contracts_id'])),
                htmlescape(Builder::contractName((int) $f['contracts_id']))
            );
        }
        if ($f['date_submit']) {
            $items[__('Soumis le', 'rapport')] = htmlescape(Html::convDateTime($f['date_submit']));
        }
        if ($f['date_validation']) {
            $items[__('Validé le', 'rapport')] = htmlescape(sprintf(
                __('%1$s par %2$s', 'rapport'),
                Html::convDateTime($f['date_validation']),
                User::getFriendlyNameById((int) $f['users_id_validator'])
            ));
        }
        if ($f['date_sent']) {
            $items[__('Envoyé le', 'rapport')] = htmlescape(sprintf(
                __('%1$s à %2$s', 'rapport'),
                Html::convDateTime($f['date_sent']),
                $f['sent_to']
            ));
        }
        if ($f['date_received']) {
            $items[__('Reçu le', 'rapport')] = htmlescape(sprintf(
                __('%1$s (%2$s)', 'rapport'),
                Html::convDateTime($f['date_received']),
                $f['received_by']
            ));
        }

        echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title">' . htmlescape((string) $f['name']) . '</h3></div>';
        echo '<div class="card-body"><div class="row g-2">';
        foreach ($items as $label => $value) {
            echo '<div class="col-md-3 col-sm-6"><div class="text-muted small">' . htmlescape($label) . '</div><div>' . $value . '</div></div>';
        }
        echo '</div>';
        if ($this->isDraft() && !empty($f['rejection_comment'])) {
            echo '<div class="alert alert-warning mt-3 mb-0"><strong>' . htmlescape(__('Renvoyé en brouillon par le valideur :', 'rapport')) . '</strong><br>'
                . nl2br(htmlescape((string) $f['rejection_comment'])) . '</div>';
        }
        echo '</div></div>';
    }

    private static function textarea(string $name, ?string $value, string $label, int $rows = 4): string
    {
        $id = 'rapport_' . $name;
        return '<div class="mb-3"><label class="form-label" for="' . $id . '">' . htmlescape($label) . '</label>'
            . '<textarea class="form-control" id="' . $id . '" name="' . htmlescape($name) . '" rows="' . $rows . '">'
            . htmlescape((string) $value) . '</textarea></div>';
    }

    private static function input(string $name, ?string $value, string $label, string $type = 'text'): string
    {
        $id = 'rapport_' . $name;
        return '<div class="mb-3"><label class="form-label" for="' . $id . '">' . htmlescape($label) . '</label>'
            . '<input class="form-control" type="' . $type . '" id="' . $id . '" name="' . htmlescape($name) . '" value="' . htmlescape((string) $value) . '"></div>';
    }

    private static function resultSelect(string $name, int $value): string
    {
        $html = '<select class="form-select form-select-sm" name="' . htmlescape($name) . '">';
        $html .= '<option value="0">—</option>';
        foreach (self::getResults() as $key => $label) {
            $html .= '<option value="' . $key . '"' . ($key === $value ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
        }
        return $html . '</select>';
    }

    private static function prioritySelect(string $name, int $value): string
    {
        $html = '<select class="form-select form-select-sm" name="' . htmlescape($name) . '">';
        foreach (self::getPriorities() as $key => $label) {
            $html .= '<option value="' . $key . '"' . ($key === $value ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
        }
        return $html . '</select>';
    }

    private function showEditForm(): void
    {
        $f = $this->fields;

        echo '<form method="post" action="' . htmlescape(self::getFormURL()) . '">';
        echo '<input type="hidden" name="id" value="' . (int) $this->getID() . '">';
        echo '<div class="card mb-3"><div class="card-body">';
        echo self::input('name', $f['name'], __('Titre du rapport', 'rapport'));

        switch ($f['type']) {
            case self::TYPE_CURATIF:
                $this->showCuratifFields();
                break;
            case self::TYPE_PREVENTIF:
                $this->showPreventifFields();
                break;
            case self::TYPE_TRIMESTRIEL:
                $this->showTrimestrielFields();
                break;
        }

        echo '</div><div class="card-footer text-end">';
        echo '<button type="submit" name="update" value="1" class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>'
            . htmlescape(__('Enregistrer le brouillon', 'rapport')) . '</button>';
        echo '</div></div>';
        Html::closeForm();
    }

    private function showCuratifFields(): void
    {
        $f = $this->fields;

        $sla = static function ($value): string {
            if ($value === null) {
                return '<span class="badge bg-secondary text-white">' . htmlescape(__('Pas de SLA', 'rapport')) . '</span>';
            }
            return (int) $value === 1
                ? '<span class="badge bg-success text-white">' . htmlescape(__('Tenu', 'rapport')) . '</span>'
                : '<span class="badge bg-danger text-white">' . htmlescape(__('Dépassé', 'rapport')) . '</span>';
        };

        echo '<div class="row">';
        echo '<div class="col-md-4 mb-3"><label class="form-label">' . htmlescape(Contract::getTypeName(1)) . '</label>';
        Contract::dropdown([
            'name'   => 'contracts_id',
            'value'  => (int) $f['contracts_id'],
            'entity' => (int) $f['entities_id'],
            'entity_sons' => true,
        ]);
        echo '</div>';
        echo '<div class="col-md-4 mb-3"><div class="form-label">' . htmlescape(__('Délai de prise en charge (TTO)', 'rapport')) . '</div>' . $sla($f['sla_tto_respected']) . '</div>';
        echo '<div class="col-md-4 mb-3"><div class="form-label">' . htmlescape(__('Délai de résolution (TTR)', 'rapport')) . '</div>' . $sla($f['sla_ttr_respected']) . '</div>';
        echo '</div>';

        echo '<h4 class="mt-2">' . htmlescape(__('Repris du ticket', 'rapport')) . '</h4>';
        echo self::textarea('description', $f['description'], __('Description de l\'incident', 'rapport'), 4);
        echo self::textarea('chronology', $f['chronology'], __('Chronologie', 'rapport'), 8);

        echo '<h4 class="mt-2">' . htmlescape(__('Analyse de l\'ingénieur', 'rapport')) . '</h4>';
        echo self::textarea('impact', $f['impact'], __('Impact', 'rapport'));

        echo '<div class="row">';
        echo '<div class="col-md-4 mb-3"><label class="form-label">' . htmlescape(CauseCategory::getTypeName(1)) . ' *</label>';
        CauseCategory::dropdown([
            'name'  => 'plugin_rapport_causecategories_id',
            'value' => (int) $f['plugin_rapport_causecategories_id'],
        ]);
        echo '</div>';
        echo '<div class="col-md-4">' . self::input('interruption_minutes', (string) (int) $f['interruption_minutes'], __('Durée d\'interruption de service (minutes)', 'rapport'), 'number') . '</div>';
        echo '<div class="col-md-4 mb-3"><label class="form-label">' . htmlescape(__('Correction définitive', 'rapport')) . ' *</label>';
        Dropdown::showFromArray('fix_status', [0 => '—'] + self::getFixStatuses(), ['value' => (int) $f['fix_status']]);
        echo '</div>';
        echo '</div>';

        echo self::textarea('cause', $f['cause'], __('Cause', 'rapport'));
        echo self::textarea('solution', $f['solution'], __('Solution apportée', 'rapport'));
        echo self::textarea('tests', $f['tests'], __('Tests réalisés', 'rapport'));
        echo self::textarea('follow_up_actions', $f['follow_up_actions'], __('Actions de suivi', 'rapport'));
    }

    private function showPreventifFields(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $f  = $this->fields;
        $id = $this->getID();

        echo '<div class="row"><div class="col-md-4 mb-3"><label class="form-label">' . htmlescape(__('Date de la visite', 'rapport')) . '</label>';
        Html::showDateTimeField('date_begin', ['value' => $f['date_begin'], 'maybeempty' => false]);
        echo '</div></div>';

        echo '<h4 class="mt-2">' . htmlescape(__('Équipements du contrat', 'rapport')) . '</h4>';
        $equipments = $DB->request(['FROM' => 'glpi_plugin_rapport_equipments', 'WHERE' => ['plugin_rapport_reports_id' => $id], 'ORDER' => ['name ASC']]);
        if (count($equipments) === 0) {
            echo '<div class="alert alert-info">' . htmlescape(__('Aucun équipement n\'est rattaché à ce contrat (onglet « Éléments » du contrat).', 'rapport')) . '</div>';
        } else {
            echo '<div class="table-responsive"><table class="table table-sm table-striped align-middle"><thead><tr>'
                . '<th>' . htmlescape(__('Équipement', 'rapport')) . '</th><th>' . htmlescape(__('N° de série', 'rapport')) . '</th>'
                . '<th style="width:12rem">' . htmlescape(__('État', 'rapport')) . '</th><th>' . htmlescape(__('Commentaire', 'rapport')) . '</th></tr></thead><tbody>';
            foreach ($equipments as $row) {
                $rid = (int) $row['id'];
                echo '<tr><td>' . htmlescape((string) $row['name']) . '</td><td>' . htmlescape((string) $row['serial']) . '</td>'
                    . '<td>' . self::resultSelect("_equipments[$rid][result]", (int) $row['result']) . '</td>'
                    . '<td><input class="form-control form-control-sm" name="_equipments[' . $rid . '][comment]" value="' . htmlescape((string) $row['comment']) . '"></td></tr>';
            }
            echo '</tbody></table></div>';
        }

        echo '<h4 class="mt-3">' . htmlescape(__('Contrôles', 'rapport')) . '</h4>';
        echo '<div class="table-responsive"><table class="table table-sm table-striped align-middle"><thead><tr><th>#</th>'
            . '<th>' . htmlescape(__('Contrôle', 'rapport')) . '</th><th style="width:12rem">' . htmlescape(__('Résultat', 'rapport')) . '</th>'
            . '<th>' . htmlescape(__('Commentaire', 'rapport')) . '</th></tr></thead><tbody>';
        foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_controls', 'WHERE' => ['plugin_rapport_reports_id' => $id], 'ORDER' => ['ranking ASC', 'id ASC']]) as $row) {
            $rid = (int) $row['id'];
            echo '<tr><td>' . (int) $row['ranking'] . '</td><td>' . htmlescape((string) $row['name']) . '</td>'
                . '<td>' . self::resultSelect("_controls[$rid][result]", (int) $row['result']) . '</td>'
                . '<td><input class="form-control form-control-sm" name="_controls[' . $rid . '][comment]" value="' . htmlescape((string) $row['comment']) . '"></td></tr>';
        }
        echo '</tbody></table></div>';

        echo '<h4 class="mt-3">' . htmlescape(__('Recommandations', 'rapport')) . '</h4>';
        echo '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr>'
            . '<th style="width:10rem">' . htmlescape(__('Priorité', 'rapport')) . '</th><th>' . htmlescape(__('Recommandation', 'rapport')) . '</th>'
            . '<th style="width:6rem">' . htmlescape(__('Supprimer', 'rapport')) . '</th></tr></thead><tbody>';
        foreach ($DB->request(['FROM' => 'glpi_plugin_rapport_recommendations', 'WHERE' => ['plugin_rapport_reports_id' => $id], 'ORDER' => ['priority ASC', 'id ASC']]) as $row) {
            $rid = (int) $row['id'];
            echo '<tr><td>' . self::prioritySelect("_recommendations[$rid][priority]", (int) $row['priority']) . '</td>'
                . '<td><textarea class="form-control form-control-sm" rows="2" name="_recommendations[' . $rid . '][content]">' . htmlescape((string) $row['content']) . '</textarea></td>'
                . '<td class="text-center"><input class="form-check-input" type="checkbox" name="_recommendations[' . $rid . '][delete]" value="1"></td></tr>';
        }
        for ($i = 0; $i < 3; $i++) {
            echo '<tr><td>' . self::prioritySelect("_new_recommendations[$i][priority]", self::PRIORITY_MEDIUM) . '</td>'
                . '<td><textarea class="form-control form-control-sm" rows="2" name="_new_recommendations[' . $i . '][content]" placeholder="'
                . htmlescape(__('Nouvelle recommandation', 'rapport')) . '"></textarea></td><td></td></tr>';
        }
        echo '</tbody></table></div>';

        echo self::textarea('conclusion', $f['conclusion'], __('Conclusion de la visite', 'rapport'));
    }

    private function showTrimestrielFields(): void
    {
        $f     = $this->fields;
        $stats = Builder::periodStats((int) $f['contracts_id'], (string) $f['date_begin'], (string) $f['date_end']);

        if ($stats['missing'] !== []) {
            echo '<div class="alert alert-warning"><strong>'
                . htmlescape(sprintf(
                    _n(
                        '%d ticket du contrat sur la période n\'a pas de rapport curatif validé : il n\'apparaît pas dans ce bilan.',
                        '%d tickets du contrat sur la période n\'ont pas de rapport curatif validé : ils n\'apparaissent pas dans ce bilan.',
                        count($stats['missing']),
                        'rapport'
                    ),
                    count($stats['missing'])
                ))
                . '</strong><ul class="mb-0">';
            foreach ($stats['missing'] as $ticket) {
                echo '<li><a href="' . htmlescape(Ticket::getFormURLWithID($ticket['ticket'])) . '">'
                    . htmlescape(sprintf('#%d – %s (%s)', $ticket['ticket'], $ticket['title'], Html::convDate($ticket['date'])))
                    . '</a></li>';
            }
            echo '</ul></div>';
        }

        echo '<div class="alert alert-info">' . htmlescape(__('Les indicateurs ci-dessous sont recalculés à chaque affichage tant que le rapport est en brouillon, puis figés à la validation.', 'rapport')) . '</div>';

        unset($stats['missing']);
        echo '<div class="border rounded p-3 mb-3">';
        echo Renderer::trimestrielStats($stats, false);
        echo '</div>';

        echo self::textarea('action_plan', $f['action_plan'], __('Plan d\'action (commentaires et engagements)', 'rapport'), 6);
        echo self::textarea('conclusion', $f['conclusion'], __('Synthèse du trimestre', 'rapport'), 5);
    }

    private function showWorkflowActions(): void
    {
        $status = (int) $this->fields['status'];
        $url    = htmlescape(self::getFormURL());
        $id     = (int) $this->getID();
        $blocks = [];

        $form = static function (string $inner) use ($url, $id): string {
            return '<form method="post" action="' . $url . '" class="d-inline-block me-2 mb-2">'
                . '<input type="hidden" name="id" value="' . $id . '">' . $inner . Html::closeForm(false);
        };

        if ($status === self::STATUS_DRAFT && $this->canUpdateItem() && self::canUpdate()) {
            if ($this->fields['type'] === self::TYPE_CURATIF) {
                $blocks[] = $form('<button class="btn btn-outline-secondary" name="refresh" value="1"><i class="ti ti-refresh me-1"></i>'
                    . htmlescape(__('Actualiser depuis le ticket (chronologie, SLA)', 'rapport')) . '</button>');
            }
            $blocks[] = $form('<button class="btn btn-warning" name="submit_report" value="1"><i class="ti ti-send me-1"></i>'
                . htmlescape(__('Soumettre à validation', 'rapport')) . '</button>');
        }

        if ($status === self::STATUS_SUBMITTED) {
            if ($this->canValidate()) {
                $blocks[] = $form('<button class="btn btn-success" name="validate_report" value="1"><i class="ti ti-lock-check me-1"></i>'
                    . htmlescape(__('Valider et figer', 'rapport')) . '</button>');
                $blocks[] = $form('<div class="input-group"><input class="form-control" name="rejection_comment" required placeholder="'
                    . htmlescape(__('Motif du renvoi', 'rapport')) . '"><button class="btn btn-outline-danger" name="reject_report" value="1">'
                    . htmlescape(__('Renvoyer en brouillon', 'rapport')) . '</button></div>');
            } elseif ($this->isAuthor()) {
                $blocks[] = '<div class="text-muted">' . htmlescape(__('En attente de validation par un responsable (vous ne pouvez pas valider votre propre rapport).', 'rapport')) . '</div>';
            } else {
                $blocks[] = '<div class="text-muted">' . htmlescape(__('En attente de validation.', 'rapport')) . '</div>';
            }
        }

        if ($status >= self::STATUS_VALIDATED) {
            /** @var array $CFG_GLPI */
            global $CFG_GLPI;
            $blocks[] = '<a class="btn btn-outline-primary me-2 mb-2" href="' . htmlescape($CFG_GLPI['root_doc'] . '/plugins/rapport/front/report.pdf.php?id=' . $id) . '">'
                . '<i class="ti ti-file-type-pdf me-1"></i>' . htmlescape(__('Télécharger le PDF', 'rapport')) . '</a>';
        }

        if ($this->canSend()) {
            $label = $status === self::STATUS_SENT ? __('Renvoyer au client', 'rapport') : __('Envoyer au client', 'rapport');
            $blocks[] = $form('<div class="input-group"><input class="form-control" type="email" name="email" required value="'
                . htmlescape($this->getDefaultRecipient()) . '" placeholder="client@exemple.fr"><button class="btn btn-primary" name="send_report" value="1">'
                . '<i class="ti ti-mail me-1"></i>' . htmlescape($label) . '</button></div>');
        }

        if ($status === self::STATUS_SENT && (Session::haveRight(self::$rightname, UPDATE) || Session::haveRight(self::$rightname, self::VALIDATE))) {
            $blocks[] = $form('<div class="input-group"><input class="form-control" name="received_by" required placeholder="'
                . htmlescape(__('Confirmé par (nom du contact)', 'rapport')) . '"><button class="btn btn-outline-success" name="mark_received" value="1">'
                . htmlescape(__('Marquer comme reçu', 'rapport')) . '</button></div>');
        }

        if ($blocks === []) {
            return;
        }
        echo '<div class="card"><div class="card-header"><h4 class="card-title">' . htmlescape(__('Circuit de validation', 'rapport')) . '</h4></div>';
        echo '<div class="card-body">' . implode('', $blocks) . '</div></div>';
    }

    /** Onglet du ticket : rapport curatif existant, ou bouton de création. */
    public static function showForTicket(Ticket $ticket): void
    {
        $report = new self();
        if ($report->getFromDBByCrit(['type' => self::TYPE_CURATIF, 'tickets_id' => $ticket->getID()])) {
            echo '<div class="p-3">';
            echo '<p>' . self::statusBadge((int) $report->fields['status']) . ' '
                . '<a href="' . htmlescape($report->getLinkURL()) . '">' . htmlescape((string) $report->fields['name']) . '</a></p>';
            echo '</div>';
            return;
        }

        echo '<div class="p-3">';
        echo '<p class="text-muted">' . htmlescape(__('Aucun rapport curatif pour ce ticket. Rappel : un ticket sans rapport curatif validé n\'apparaît pas dans le bilan trimestriel.', 'rapport')) . '</p>';
        if (self::canCreate()) {
            echo '<form method="post" action="' . htmlescape(self::getFormURL()) . '">';
            echo '<input type="hidden" name="type" value="' . self::TYPE_CURATIF . '">';
            echo '<input type="hidden" name="tickets_id" value="' . (int) $ticket->getID() . '">';
            echo '<button class="btn btn-primary" name="add" value="1"><i class="ti ti-plus me-1"></i>'
                . htmlescape(__('Créer le rapport curatif', 'rapport')) . '</button>';
            Html::closeForm();
        }
        echo '</div>';
    }

    /** Onglet du contrat : liste des rapports et création préventif / trimestriel. */
    public static function showForContract(Contract $contract): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $cid = $contract->getID();
        echo '<div class="p-3">';

        if (self::canCreate()) {
            $url = htmlescape(self::getFormURL());
            echo '<div class="row g-3 mb-3">';

            echo '<div class="col-md-6"><div class="card"><div class="card-body">';
            echo '<h4>' . htmlescape(__('Nouvelle visite préventive', 'rapport')) . '</h4>';
            echo '<form method="post" action="' . $url . '">';
            echo '<input type="hidden" name="type" value="' . self::TYPE_PREVENTIF . '">';
            echo '<input type="hidden" name="contracts_id" value="' . (int) $cid . '">';
            echo '<div class="mb-2">';
            Html::showDateTimeField('date_begin', ['value' => $_SESSION['glpi_currenttime'], 'maybeempty' => false]);
            echo '</div>';
            echo '<button class="btn btn-primary" name="add" value="1"><i class="ti ti-plus me-1"></i>' . htmlescape(__('Créer le rapport préventif', 'rapport')) . '</button>';
            Html::closeForm();
            echo '</div></div></div>';

            $year    = (int) date('Y');
            $quarter = (int) ceil(date('n') / 3);
            echo '<div class="col-md-6"><div class="card"><div class="card-body">';
            echo '<h4>' . htmlescape(__('Nouveau rapport trimestriel', 'rapport')) . '</h4>';
            echo '<form method="post" action="' . $url . '" class="d-flex flex-wrap gap-2 align-items-end">';
            echo '<input type="hidden" name="type" value="' . self::TYPE_TRIMESTRIEL . '">';
            echo '<input type="hidden" name="contracts_id" value="' . (int) $cid . '">';
            echo '<div><label class="form-label">' . htmlescape(__('Trimestre', 'rapport')) . '</label><select class="form-select" name="quarter">';
            for ($q = 1; $q <= 4; $q++) {
                echo '<option value="' . $q . '"' . ($q === $quarter ? ' selected' : '') . '>T' . $q . '</option>';
            }
            echo '</select></div>';
            echo '<div><label class="form-label">' . htmlescape(__('Année', 'rapport')) . '</label><input class="form-control" type="number" name="year" min="2000" max="2100" value="' . $year . '"></div>';
            echo '<div><button class="btn btn-primary" name="add" value="1"><i class="ti ti-plus me-1"></i>' . htmlescape(__('Créer', 'rapport')) . '</button></div>';
            Html::closeForm();
            echo '</div></div></div>';

            echo '</div>';
        }

        $rows = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['contracts_id' => $cid],
            'ORDER' => ['date_creation DESC'],
        ]);
        if (count($rows) === 0) {
            echo '<p class="text-muted">' . htmlescape(__('Aucun rapport pour ce contrat.', 'rapport')) . '</p></div>';
            return;
        }
        echo '<table class="table table-striped table-hover"><thead><tr>'
            . '<th>' . htmlescape(__('Rapport', 'rapport')) . '</th><th>' . htmlescape(__('Type', 'rapport')) . '</th>'
            . '<th>' . htmlescape(__('Statut', 'rapport')) . '</th><th>' . htmlescape(__('Créé le', 'rapport')) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td><a href="' . htmlescape(self::getFormURLWithID((int) $row['id'])) . '">' . htmlescape((string) $row['name']) . '</a></td>'
                . '<td>' . htmlescape(self::getTypes()[$row['type']] ?? '') . '</td>'
                . '<td>' . self::statusBadge((int) $row['status']) . '</td>'
                . '<td>' . htmlescape(Html::convDateTime($row['date_creation'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    // ------------------------------------------------------------------
    // Recherche
    // ------------------------------------------------------------------

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = ['id' => '2', 'table' => $this->getTable(), 'field' => 'id', 'name' => __('ID'), 'datatype' => 'number', 'massiveaction' => false];
        $tab[] = ['id' => '3', 'table' => $this->getTable(), 'field' => 'type', 'name' => __('Type', 'rapport'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '4', 'table' => $this->getTable(), 'field' => 'status', 'name' => __('Statut', 'rapport'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '5', 'table' => 'glpi_tickets', 'field' => 'name', 'name' => Ticket::getTypeName(1), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '6', 'table' => 'glpi_contracts', 'field' => 'name', 'name' => Contract::getTypeName(1), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '7', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id', 'name' => __('Rédacteur', 'rapport'), 'datatype' => 'dropdown', 'right' => 'all', 'massiveaction' => false];
        $tab[] = ['id' => '8', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_validator', 'name' => __('Valideur', 'rapport'), 'datatype' => 'dropdown', 'right' => 'all', 'massiveaction' => false];
        $tab[] = ['id' => '9', 'table' => $this->getTable(), 'field' => 'date_begin', 'name' => __('Date de visite / début de période', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '10', 'table' => $this->getTable(), 'field' => 'date_validation', 'name' => __('Date de validation', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '11', 'table' => $this->getTable(), 'field' => 'date_sent', 'name' => __('Date d\'envoi', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '12', 'table' => $this->getTable(), 'field' => 'date_received', 'name' => __('Date de réception', 'rapport'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '13', 'table' => CauseCategory::getTable(), 'field' => 'name', 'name' => CauseCategory::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '14', 'table' => $this->getTable(), 'field' => 'interruption_minutes', 'name' => __('Durée d\'interruption (min)', 'rapport'), 'datatype' => 'number', 'massiveaction' => false];
        $tab[] = ['id' => '15', 'table' => $this->getTable(), 'field' => 'fix_status', 'name' => __('Correction définitive', 'rapport'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '16', 'table' => $this->getTable(), 'field' => 'date_creation', 'name' => __('Creation date'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename', 'name' => \Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false];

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
            case 'fix_status':
                return htmlescape(self::getFixStatuses()[(int) $values[$field]] ?? '');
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
            case 'fix_status':
                return Dropdown::showFromArray($name, self::getFixStatuses(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
