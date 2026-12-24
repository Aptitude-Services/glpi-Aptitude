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
 * Frise d'étapes d'un ticket, vue par le client (GLPI 12) :
 * Reçu → [Validation] → Pris en charge → Résolu → Clos.
 *
 * Chaque étape est « faite » (coche et date), « en cours » (bleu, précision dessous),
 * « en attente » (orange, motif) ou « à venir » (grise). L'étape Validation n'apparaît
 * que si une validation a été demandée sur le ticket. Rien n'est stocké : tout se lit
 * dans le ticket à chaque affichage. Style : public/css/progress.css.
 */
class PluginCustombrandingTicketprogress
{
    /**
     * Hook « pre_show_item » : la frise au-dessus de l'onglet principal d'un ticket, pour
     * un client (interface simplifiée ou compte sans accès à la racine).
     *
     * @param mixed $params ['item' => objet affiché, 'options' => options du formulaire]
     *
     * @return void
     */
    public static function preShowItem($params): void
    {
        $item = is_array($params) ? ($params['item'] ?? null) : null;
        if (
            !$item instanceof Ticket
            || $item->isNewItem()
            || !empty($item->fields['is_deleted'])
            || !empty($params['options']['withtemplate'])
            || !PluginCustombrandingClientaccount::seesClientView()
        ) {
            return;
        }

        echo self::render($item);
    }

    /**
     * Étapes à afficher.
     *
     * @param Ticket $ticket
     *
     * @return array{
     *     steps: list<array{key: string, label: string, icon: string, kind: string, sub: string}>,
     *     detail: string,
     *     waiting: bool
     * }
     */
    public static function compute(Ticket $ticket): array
    {
        $fields         = $ticket->fields;
        $status         = (int) $fields['status'];
        $validation     = (int) ($fields['global_validation'] ?? CommonITILValidation::NONE);
        $has_validation = $validation !== CommonITILValidation::NONE;

        $steps = [
            'recu' => ['label' => __('Received', 'custombranding'), 'icon' => 'ti-inbox', 'date' => $fields['date'] ?? null],
        ];
        if ($has_validation) {
            $steps['validation'] = [
                'label' => __('Approval', 'custombranding'),
                'icon'  => 'ti-user-check',
                'date'  => self::getValidationDate($ticket),
            ];
        }
        $steps['prise']  = ['label' => __('Taken into account', 'custombranding'), 'icon' => 'ti-tool', 'date' => $fields['takeintoaccountdate'] ?? null];
        $steps['resolu'] = ['label' => __('Solved', 'custombranding'), 'icon' => 'ti-circle-check', 'date' => $fields['solvedate'] ?? null];
        $steps['clos']   = ['label' => __('Closed', 'custombranding'), 'icon' => 'ti-lock', 'date' => $fields['closedate'] ?? null];

        // Étape où se trouve le ticket.
        if ($status === CommonITILObject::CLOSED) {
            $current = 'clos';
        } elseif ($status === CommonITILObject::SOLVED) {
            $current = 'resolu';
        } elseif (self::isTaken($status, (int) ($fields['takeintoaccount_delay_stat'] ?? 0))) {
            $current = 'prise';
        } elseif ($has_validation) {
            // Nouveau ou « Validation » : la validation est l'étape du moment.
            $current = 'validation';
        } else {
            $current = 'recu';
        }

        $keys     = array_keys($steps);
        $position = (int) array_search($current, $keys, true);
        $result   = [];
        $detail   = '';
        $waiting  = false;

        foreach ($keys as $index => $key) {
            if ($index < $position || $status === CommonITILObject::CLOSED) {
                $kind = 'done';
            } elseif ($index > $position) {
                $kind = 'todo';
            } else {
                $kind = 'current';
            }

            // L'attente se montre sur l'étape où elle se produit.
            if ($key === 'prise' && $kind === 'current' && $status === CommonITILObject::WAITING) {
                $kind = 'waiting';
            }
            if ($key === 'validation') {
                if ($validation === CommonITILValidation::REFUSED) {
                    $kind = 'waiting';
                } elseif ($validation === CommonITILValidation::WAITING && $kind === 'done') {
                    // Ticket attribué sans attendre la validation : elle reste à faire.
                    $kind = 'waiting';
                }
            }

            if ($kind === 'done') {
                $sub = self::formatDateTime($steps[$key]['date']);
            } elseif ($kind === 'todo') {
                $sub = '';
            } else {
                $sub = self::describeCurrent($ticket, $key, $validation);
            }

            $result[] = [
                'key'   => $key,
                'label' => $steps[$key]['label'],
                'icon'  => $steps[$key]['icon'],
                'kind'  => $kind,
                'sub'   => $sub,
            ];

            if ($key === $current) {
                $waiting = $kind === 'waiting';
                if ($status === CommonITILObject::CLOSED) {
                    $closed = self::formatDay($steps['clos']['date']);
                    $detail = $closed !== ''
                        ? sprintf(__('Ticket closed on %s', 'custombranding'), $closed)
                        : __('Ticket closed', 'custombranding');
                } else {
                    $detail = $steps[$key]['label'] . ($sub !== '' ? ' · ' . $sub : '');
                }
            }
        }

        return ['steps' => $result, 'detail' => $detail, 'waiting' => $waiting];
    }

    /**
     * Ticket non résolu déjà pris en charge ? Assigné d'office à l'ingénieur responsable du contrat
     * (plugin formule) ou par une règle, un ticket est « En cours (attribué) » avant que quelqu'un
     * n'y ait touché : GLPI n'a alors pas de délai de prise en charge.
     *
     * @param int $status
     * @param int $delay  délai de prise en charge, en secondes (0 : pas encore pris en charge)
     *
     * @return bool
     */
    public static function isTaken(int $status, int $delay): bool
    {
        return in_array($status, [CommonITILObject::PLANNED, CommonITILObject::WAITING], true)
            || ($status === CommonITILObject::ASSIGNED && $delay > 0);
    }

    /**
     * HTML de la frise. Sous 560 px de large, elle se resserre : les précisions
     * disparaissent sous les étapes et l'étape en cours est décrite en dessous.
     *
     * @param Ticket $ticket
     *
     * @return string
     */
    public static function render(Ticket $ticket): string
    {
        $data  = self::compute($ticket);
        $state = [
            'done'    => __('done', 'custombranding'),
            'current' => __('current step', 'custombranding'),
            'waiting' => __('on hold', 'custombranding'),
            'todo'    => __('upcoming', 'custombranding'),
        ];
        $icons = ['done' => 'ti-check', 'waiting' => 'ti-player-pause'];

        $html = '<div class="ec-progress' . ($data['waiting'] ? ' ec-progress--waiting' : '') . '">'
            . '<div class="ec-progress__card">'
            . '<ol class="ec-steps" aria-label="' . PluginCustombrandingToolbox::e(__('Ticket progress', 'custombranding')) . '">';

        foreach ($data['steps'] as $step) {
            $icon   = $icons[$step['kind']] ?? $step['icon'];
            $is_now = $step['kind'] === 'current' || $step['kind'] === 'waiting';

            $html .= '<li class="ec-step ec-step--' . $step['kind'] . '"' . ($is_now ? ' aria-current="step"' : '') . '>'
                . '<span class="ec-step__dot" aria-hidden="true"><i class="ti ' . $icon . '"></i></span>'
                . '<span class="ec-step__label">' . PluginCustombrandingToolbox::e($step['label'])
                . '<span class="visually-hidden"> (' . PluginCustombrandingToolbox::e($state[$step['kind']]) . ')</span></span>'
                . ($step['sub'] !== '' ? '<span class="ec-step__sub">' . PluginCustombrandingToolbox::e($step['sub']) . '</span>' : '')
                . '</li>';
        }

        $html .= '</ol>';
        if ($data['detail'] !== '') {
            $html .= '<p class="ec-progress__detail" aria-hidden="true">' . PluginCustombrandingToolbox::e($data['detail']) . '</p>';
        }

        return $html . '</div></div>';
    }

    /**
     * Mêmes conditions que l'encart de GLPI (approbation_form.html.twig) : ticket résolu,
     * compte demandeur, passage de Résolu à Clos permis par le profil (onglet Cycles de vie).
     *
     * @param Ticket $ticket
     *
     * @return bool l'utilisateur peut approuver ou refuser la solution
     */
    private static function canConfirm(Ticket $ticket): bool
    {
        return $ticket->isSolved()
            && $ticket->canApprove()
            && Ticket::isAllowedStatus((int) $ticket->fields['status'], CommonITILObject::CLOSED);
    }

    /**
     * Précision sous l'étape en cours (ou en attente).
     *
     * @param Ticket $ticket
     * @param string $key
     * @param int    $validation
     *
     * @return string
     */
    private static function describeCurrent(Ticket $ticket, string $key, int $validation): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $status = (int) $ticket->fields['status'];

        switch ($key) {
            case 'recu':
                return __('Waiting to be taken into account', 'custombranding');

            case 'validation':
                if ($validation === CommonITILValidation::REFUSED) {
                    return __('Approval refused', 'custombranding');
                }
                if ($validation === CommonITILValidation::ACCEPTED) {
                    return __('Approved · waiting to be taken into account', 'custombranding');
                }
                return __('Waiting for approval', 'custombranding');

            case 'prise':
                if ($status === CommonITILObject::WAITING) {
                    $reason = self::getPendingReason($ticket);
                    return $reason !== null ? $reason : __('Pending', 'custombranding');
                }
                if ($status === CommonITILObject::PLANNED) {
                    $next = self::getNextIntervention($ticket);
                    if ($next !== null) {
                        $ts = strtotime($next);
                        return sprintf(
                            __('Intervention on %1$s at %2$s', 'custombranding'),
                            self::formatDay($next),
                            date('H:i', $ts !== false ? $ts : time())
                        );
                    }
                    return __('Intervention scheduled', 'custombranding');
                }
                // Nom de l'application (« Aptitude », réglé par ce plugin) ; sans nom propre, texte neutre.
                $app = trim((string) ($CFG_GLPI['app_name'] ?? ''));
                return ($app !== '' && $app !== 'GLPI')
                    ? sprintf(__('By the %s support team', 'custombranding'), $app)
                    : __('A technician is on it', 'custombranding');

            case 'resolu':
                // « À confirmer » : seulement pour qui a l'encart d'approbation.
                $text  = self::canConfirm($ticket) ? __('To be confirmed', 'custombranding') : '';
                $close = self::getAutoCloseDate($ticket);
                if ($close === null) {
                    return $text;
                }
                $closing = sprintf(__('automatic closure on %s', 'custombranding'), $close);
                return $text !== '' ? $text . ' · ' . $closing : Toolbox::ucfirst($closing);
        }

        return '';
    }

    /**
     * @param Ticket $ticket
     *
     * @return string|null motif d'attente choisi par le technicien
     */
    private static function getPendingReason(Ticket $ticket): ?string
    {
        $pending = PendingReason_Item::getForItem($ticket);
        if (!$pending instanceof PendingReason_Item) {
            return null;
        }

        $reason = new PendingReason();
        $id     = (int) ($pending->fields['pendingreasons_id'] ?? 0);
        if ($id <= 0 || !$reason->getFromDB($id)) {
            return null;
        }

        $name = trim((string) $reason->fields['name']);
        return $name !== '' ? $name : null;
    }

    /**
     * @param Ticket $ticket
     *
     * @return string|null début de la prochaine tâche planifiée que l'utilisateur peut voir
     */
    private static function getNextIntervention(Ticket $ticket): ?string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = [
            'tickets_id' => $ticket->getID(),
            ['begin' => ['>=', $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s')]],
        ];
        if (!Session::haveRight(TicketTask::$rightname, CommonITILTask::SEEPRIVATE)) {
            $where['is_private'] = 0;
        }

        $row = $DB->request([
            'SELECT' => ['begin'],
            'FROM'   => TicketTask::getTable(),
            'WHERE'  => $where,
            'ORDER'  => 'begin ASC',
            'LIMIT'  => 1,
        ])->current();

        return $row['begin'] ?? null;
    }

    /**
     * @param Ticket $ticket
     *
     * @return string|null date de la dernière validation acceptée
     */
    private static function getValidationDate(Ticket $ticket): ?string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['MAX' => 'validation_date AS last'],
            'FROM'   => 'glpi_ticketvalidations',
            'WHERE'  => [
                'tickets_id' => $ticket->getID(),
                'status'     => CommonITILValidation::ACCEPTED,
            ],
        ])->current();

        return $row['last'] ?? null;
    }

    /**
     * @param Ticket $ticket
     *
     * @return string|null jour de la clôture automatique d'un ticket résolu (délai de l'entité)
     */
    private static function getAutoCloseDate(Ticket $ticket): ?string
    {
        $solved = $ticket->fields['solvedate'] ?? null;
        if (empty($solved)) {
            return null;
        }

        $delay = (int) Entity::getUsedConfig(
            'autoclose_delay',
            (int) $ticket->fields['entities_id'],
            '',
            Entity::CONFIG_NEVER
        );
        $ts = strtotime((string) $solved);
        if ($delay <= 0 || $ts === false) {
            return null;
        }

        // Date passée : la tâche automatique de GLPI va clore le ticket à son prochain passage.
        $close = $ts + $delay * 86400;
        if ($close <= time()) {
            return null;
        }

        return self::formatDay(date('Y-m-d H:i:s', $close));
    }

    /**
     * @param string|null $value
     *
     * @return string « 11/12 · 14:00 » ; l'année est ajoutée si ce n'est pas l'année en cours
     */
    private static function formatDateTime(?string $value): string
    {
        $ts = empty($value) ? false : strtotime($value);
        return $ts === false ? '' : self::formatDay($value) . ' · ' . date('H:i', $ts);
    }

    /**
     * @param string|null $value
     *
     * @return string « 11/12 » (ou « 12/11 » si l'utilisateur affiche les dates en mois-jour)
     */
    private static function formatDay(?string $value): string
    {
        $ts = empty($value) ? false : strtotime($value);
        if ($ts === false) {
            return '';
        }

        // Préférence « Format des dates » : 2 = mm-jj-aaaa ; sinon le jour en premier.
        $day = date((int) ($_SESSION['glpidate_format'] ?? 0) === 2 ? 'm/d' : 'd/m', $ts);
        if (date('Y', $ts) !== date('Y')) {
            $day .= '/' . date('Y', $ts);
        }

        return $day;
    }
}
