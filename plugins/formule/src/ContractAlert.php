<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDBChild;
use Contract;
use CronTask;
use Html;
use Notification_NotificationTemplate;
use NotificationEvent;

/**
 * Alertes avant la fin d'un contrat : 5 mois, 3 mois et 1 mois avant, puis le dernier jour.
 *
 * Chaque échéance est une ligne de glpi_plugin_formule_contractalerts, créée dès l'enregistrement
 * du contrat (et chaque jour pour les contrats qui n'en ont pas). La tâche quotidienne envoie les
 * lignes « en attente » dont la date est arrivée :
 *  - envoi unique : la ligne change d'état avant l'envoi, relancer la tâche n'envoie rien de plus ;
 *  - rattrapage : une date passée sans que la tâche ait tourné reste « en attente » (60 jours au
 *    plus). Si plusieurs échéances d'un contrat sont en retard, seule la plus proche de la fin part ;
 *  - une échéance déjà passée quand le contrat est enregistré ne part pas ;
 *  - quand les dates du contrat changent, les échéances en attente de l'ancienne fin sont retirées
 *    et celles de la nouvelle fin sont créées ;
 *  - en tacite reconduction, chaque période a ses échéances.
 *
 * Chaque échéance a sa notification (Configuration > Notifications), qu'on active ou désactive :
 * voir NotificationTargetContractAlert.
 */
class ContractAlert extends CommonDBChild
{
    /** Mois avant le dernier jour. */
    public const MONTHS = [5, 3, 1, 0];

    public const PENDING  = 'pending';
    public const SENT     = 'sent';
    public const SKIPPED  = 'skipped';
    public const DISABLED = 'disabled';

    /** Au-delà, une échéance en retard n'est plus envoyée. */
    private const MAX_DELAY_DAYS = 60;

    public static string $itemtype = Contract::class;
    public static string $items_id = 'contracts_id';
    public static bool $logs_for_parent = false;

    public static function getTypeName($nb = 0)
    {
        return _n('Alerte de fin de contrat', 'Alertes de fin de contrat', $nb, 'formule');
    }

    public static function canView(): bool
    {
        return !ClientAccount::isClient() && parent::canView();
    }

    public static function eventName(int $months): string
    {
        return 'end_' . $months;
    }

    public static function getLabel(int $months): string
    {
        return $months === 0
            ? __('Fin de contrat aujourd\'hui', 'formule')
            : sprintf(__('Fin de contrat dans %d mois', 'formule'), $months);
    }

    // ---------------------------------------------------------------------
    // Échéances
    // ---------------------------------------------------------------------

    /**
     * Met les échéances d'un contrat en accord avec ses dates.
     *
     * @param array<string, mixed> $contract champs du contrat
     * @param string|null          $today    AAAA-MM-JJ, aujourd'hui par défaut
     */
    public static function schedule(array $contract, ?string $today = null): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!empty($contract['is_template'])) {
            return;
        }
        $today ??= date('Y-m-d');
        $contracts_id = (int) $contract['id'];
        $known        = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['contracts_id' => $contracts_id]]) as $row) {
            if ($row['state'] === self::PENDING && !ContractStatus::isLastDay($contract, (string) $row['end_date'])) {
                $DB->delete(self::getTable(), ['id' => $row['id']]);
                continue;
            }
            $known[$row['end_date'] . '/' . $row['months']] = true;
        }

        $last = ContractStatus::lastDay($contract, $today);
        if ($last === null) {
            return;
        }
        foreach (self::MONTHS as $months) {
            if (isset($known[$last . '/' . $months])) {
                continue;
            }
            $due = ContractStatus::addMonths($last, -$months);
            $DB->insert(self::getTable(), [
                'contracts_id' => $contracts_id,
                'end_date'     => $last,
                'months'       => $months,
                'date_due'     => $due,
                'state'        => $due < $today ? self::SKIPPED : self::PENDING,
            ]);
        }
    }

    /** Tous les contrats : ceux d'avant la mise à jour, et la période suivante en tacite reconduction. */
    public static function scheduleAll(?string $today = null): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (
            $DB->request([
                'SELECT' => ['id', 'begin_date', 'duration', 'renewal', 'periodicity', 'is_template'],
                'FROM'   => Contract::getTable(),
                'WHERE'  => ['is_deleted' => 0, 'is_template' => 0],
            ]) as $contract
        ) {
            self::schedule($contract, $today);
        }
    }

    public static function purgeContract(Contract $contract): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::getTable(), ['contracts_id' => $contract->getID()]);
    }

    // ---------------------------------------------------------------------
    // Tâche quotidienne
    // ---------------------------------------------------------------------

    public static function cronInfo($name)
    {
        return ['description' => __('Alertes avant la fin des contrats : 5 mois, 3 mois, 1 mois, dernier jour', 'formule')];
    }

    public static function cronContractalert(?CronTask $task = null): int
    {
        $sent = self::run(null, $task);
        $task?->addVolume($sent);
        return $sent > 0 ? 1 : 0;
    }

    /**
     * @param string|null $today AAAA-MM-JJ, aujourd'hui par défaut
     *
     * @return int nombre d'alertes envoyées
     */
    public static function run(?string $today = null, ?CronTask $task = null): int
    {
        /**
         * @var array $CFG_GLPI
         * @var \DBmysql $DB
         */
        global $CFG_GLPI, $DB;

        $today ??= date('Y-m-d');
        self::scheduleAll($today);

        if (empty($CFG_GLPI['use_notifications']) || !Notification_NotificationTemplate::hasActiveMode()) {
            // Rien n'est perdu : les échéances restent en attente.
            $task?->log(__('Notifications désactivées dans GLPI : aucune alerte envoyée.', 'formule'));
            return 0;
        }

        $by_contract = [];
        foreach (
            $DB->request([
                'SELECT'     => [self::getTable() . '.*'],
                'FROM'       => self::getTable(),
                'INNER JOIN' => ['glpi_contracts' => ['ON' => ['glpi_contracts' => 'id', self::getTable() => 'contracts_id']]],
                'WHERE'      => [
                    self::getTable() . '.state' => self::PENDING,
                    [self::getTable() . '.date_due' => ['<=', $today]],
                    'glpi_contracts.is_deleted'  => 0,
                    'glpi_contracts.is_template' => 0,
                ],
                'ORDER'      => [self::getTable() . '.date_due DESC'],
            ]) as $row
        ) {
            $by_contract[(int) $row['contracts_id']][] = $row;
        }

        $oldest = date('Y-m-d', (int) strtotime($today . ' -' . self::MAX_DELAY_DAYS . ' days'));
        $sent   = 0;
        foreach ($by_contract as $rows) {
            foreach ($rows as $position => $row) {
                if ($position > 0 || $row['date_due'] < $oldest) {
                    self::changeState((int) $row['id'], self::SKIPPED);
                } elseif (self::send($row, $task)) {
                    $sent++;
                }
            }
        }
        return $sent;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function send(array $row, ?CronTask $task): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $id     = (int) $row['id'];
        $months = (int) $row['months'];
        $event  = self::eventName($months);
        $active = ['itemtype' => self::class, 'event' => $event, 'is_active' => 1];
        if (countElementsInTable('glpi_notifications', $active) === 0) {
            self::changeState($id, self::DISABLED);
            return false;
        }
        // Un seul passage peut changer l'état : c'est lui qui envoie.
        if (!self::changeState($id, self::SENT)) {
            return false;
        }

        $alert = new self();
        if (!$alert->getFromDB($id)) {
            return false;
        }
        $queued = ['itemtype' => self::class, 'items_id' => $id];
        $before = countElementsInTable('glpi_queuednotifications', $queued);
        NotificationEvent::raiseEvent($event, $alert, ['entities_id' => $alert->getEntityID()]);
        if (countElementsInTable('glpi_queuednotifications', $queued) === $before) {
            // Personne à prévenir (adresse de l'administrateur absente, par exemple) : nouvel essai demain.
            $DB->update(self::getTable(), ['state' => self::PENDING, 'date_sent' => null], ['id' => $id]);
            $task?->log(sprintf(__('Contrat %1$d, « %2$s » : aucun destinataire, nouvel essai demain.', 'formule'), $row['contracts_id'], self::getLabel($months)));
            return false;
        }
        return true;
    }

    /** @return bool l'échéance était encore en attente */
    private static function changeState(int $id, string $state): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            self::getTable(),
            ['state' => $state, 'date_sent' => $state === self::SENT ? date('Y-m-d H:i:s') : null],
            ['id' => $id, 'state' => self::PENDING]
        );
        return $DB->getAffectedRows() === 1;
    }

    // ---------------------------------------------------------------------
    // Fiche du contrat
    // ---------------------------------------------------------------------

    /**
     * Échéances de la période en cours, pour notre équipe.
     *
     * @param array<string, mixed> $contract
     *
     * @return string HTML, vide sans date de fin
     */
    public static function summary(array $contract): string
    {
        /**
         * @var array $CFG_GLPI
         * @var \DBmysql $DB
         */
        global $CFG_GLPI, $DB;

        $last = ContractStatus::lastDay($contract);
        if ($last === null || (int) ($contract['id'] ?? 0) <= 0) {
            return '';
        }

        $html = '';
        foreach (
            $DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => ['contracts_id' => (int) $contract['id'], 'end_date' => $last],
                'ORDER' => ['months DESC'],
            ]) as $row
        ) {
            [$class, $state] = match ($row['state']) {
                self::SENT     => ['bg-green-lt', __('envoyée', 'formule')],
                self::PENDING  => ['bg-blue-lt', __('à venir', 'formule')],
                self::DISABLED => ['bg-secondary-lt', __('désactivée', 'formule')],
                default        => ['bg-secondary-lt', __('non envoyée, date déjà passée', 'formule')],
            };
            $months = (int) $row['months'];
            $label  = $months === 0 ? __('Dernier jour', 'formule') : sprintf(__('%d mois avant', 'formule'), $months);
            $html  .= '<div class="mb-1">' . htmlescape($label . ' (' . Html::convDate($row['date_due']) . ')')
                . ' <span class="badge ' . $class . '">' . htmlescape($state) . '</span></div>';
        }
        if ($html !== '' && empty($CFG_GLPI['use_notifications'])) {
            $html .= '<div class="text-muted">' . __s('Les notifications de GLPI sont désactivées : aucune alerte ne part.', 'formule') . '</div>';
        }
        return $html;
    }
}
