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

use Contract;
use Dropdown;
use Html;
use NotificationTarget;
use User;

/**
 * Notifications avant la fin d'un contrat : un événement, donc une notification, par échéance. Celle
 * d'une nouvelle échéance est créée quand elle est choisie pour une entité (ContractAlertSetting).
 *
 * Destinataires d'origine : l'administrateur de GLPI (notre équipe) et, si la case « Prévenir aussi
 * le client » du contrat est cochée, les administrateurs du client. Sans cette case, aucun compte
 * client ne reçoit l'alerte, même s'il fait partie d'un groupe ou d'un profil ajouté dans
 * Configuration > Notifications.
 *
 * @extends NotificationTarget<ContractAlert>
 */
class NotificationTargetContractAlert extends NotificationTarget
{
    public const CLIENT_ADMINS = 9201;

    /** Option du message : le destinataire est un compte client. */
    private const CLIENT_OPTION = 'formule_client';

    public function getEvents()
    {
        $events = [];
        foreach (ContractAlert::getKnownMonths() as $months) {
            $events[ContractAlert::eventName($months)] = ContractAlert::getLabel($months);
        }
        return $events;
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::CLIENT_ADMINS, __('Administrateurs du client (si la case du contrat est cochée)', 'formule'));
    }

    public function addSpecificTargets($data, $options)
    {
        if ((int) $data['items_id'] === self::CLIENT_ADMINS && $this->notifiesClient()) {
            foreach (self::getClientAdmins((int) $this->getEntity()) as $user) {
                $this->addToRecipientsList($user);
            }
        }
    }

    public function addToRecipientsList(array $data)
    {
        $users_id = (int) ($data['users_id'] ?? 0);
        if ($users_id > 0 && ClientAccount::isClientUser($users_id) && !$this->notifiesClient()) {
            return;
        }
        parent::addToRecipientsList($data);
    }

    /**
     * Le message d'un client n'a pas les mêmes informations que le nôtre : cette option évite que
     * GLPI réutilise l'un pour l'autre.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function addAdditionnalUserInfo(array $data)
    {
        $users_id = (int) ($data['users_id'] ?? 0);
        return [self::CLIENT_OPTION => $users_id > 0 && ClientAccount::isClientUser($users_id)];
    }

    private function notifiesClient(): bool
    {
        return $this->obj instanceof ContractAlert
            && (int) ContractInfo::getForContract((int) $this->obj->fields['contracts_id'])['notify_client'] === 1;
    }

    /**
     * Administrateurs du client : comptes sans habilitation sur l'entité racine, dont un profil de
     * l'interface standard permet de gérer les utilisateurs de l'entité du contrat.
     *
     * @return list<array{users_id: int, language: string}>
     */
    public static function getClientAdmins(int $entities_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $users = [];
        foreach (
            $DB->request([
                'SELECT'     => ['glpi_users.id', 'glpi_users.language'],
                'DISTINCT'   => true,
                'FROM'       => 'glpi_users',
                'INNER JOIN' => [
                    'glpi_profiles_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']],
                    'glpi_profiles'       => ['ON' => ['glpi_profiles_users' => 'profiles_id', 'glpi_profiles' => 'id']],
                    'glpi_profilerights'  => ['ON' => ['glpi_profilerights' => 'profiles_id', 'glpi_profiles' => 'id']],
                ],
                'WHERE'      => [
                    'glpi_users.is_active'      => 1,
                    'glpi_users.is_deleted'     => 0,
                    'glpi_profiles.interface'   => 'central',
                    'glpi_profilerights.name'   => User::$rightname,
                    'glpi_profilerights.rights' => ['&', UPDATE],
                ] + getEntitiesRestrictCriteria('glpi_profiles_users', '', $entities_id, true),
            ]) as $row
        ) {
            if (ClientAccount::isClientUser((int) $row['id'])) {
                $users[] = ['users_id' => (int) $row['id'], 'language' => (string) ($row['language'] ?? '')];
            }
        }
        return $users;
    }

    /**
     * @return array<string, string>
     */
    private static function getTagLabels(): array
    {
        return [
            'contratalerte.action'    => __('Échéance', 'formule'),
            'contratalerte.message'   => __('Phrase d\'information', 'formule'),
            'contratalerte.name'      => __('Contrat', 'formule'),
            'contratalerte.reference' => __('Référence de contrat', 'formule'),
            'contratalerte.type'      => __('Type', 'formule'),
            'contratalerte.activity'  => __('Activité', 'formule'),
            'contratalerte.client'    => __('Client', 'formule'),
            'contratalerte.enddate'   => __('Dernier jour', 'formule'),
            'contratalerte.url'       => __('Lien vers le contrat dans GLPI', 'formule'),
        ];
    }

    public function getTags()
    {
        foreach (self::getTagLabels() as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }

    public function addDataForTemplate($event, $options = [])
    {
        $contract = new Contract();
        if (!$this->obj instanceof ContractAlert || !$contract->getFromDB((int) $this->obj->fields['contracts_id'])) {
            return;
        }
        $f         = $contract->fields;
        $recipient = $options['additionnaloption'] ?? [];
        $is_client = !empty($recipient[self::CLIENT_OPTION]);
        $activity  = (string) ContractInfo::getForContract($contract->getID())['activity'];
        $last      = (string) Html::convDate($this->obj->fields['end_date'], $recipient['date_format'] ?? null);
        $type      = (int) $f['contracttypes_id'];

        foreach (self::getTagLabels() as $tag => $label) {
            $this->data["##lang.$tag##"] = $label;
        }
        $this->data['##contratalerte.action##']    = $this->getEvents()[$event] ?? '';
        $this->data['##contratalerte.message##']   = sprintf(
            ContractStatus::isTacit($f)
                ? __('La période en cours du contrat « %1$s » se termine le %2$s. Sans action, il est reconduit tacitement.', 'formule')
                : __('Le contrat « %1$s » se termine le %2$s.', 'formule'),
            $f['name'],
            $last
        );
        $this->data['##contratalerte.name##']      = (string) $f['name'];
        $this->data['##contratalerte.reference##'] = (string) $f['num'];
        $this->data['##contratalerte.type##']      = $type > 0 ? Dropdown::getDropdownName('glpi_contracttypes', $type, false, true, false, '') : '';
        $this->data['##contratalerte.activity##']  = $is_client && $activity === ContractInfo::ACTIVITY_NONE
            ? ''
            : ContractInfo::getActivities()[$activity];
        $this->data['##contratalerte.client##']    = $is_client
            ? ''
            : Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id'], false, true, false, '');
        $this->data['##contratalerte.enddate##']   = $last;
        $this->data['##contratalerte.url##']       = $this->formatURL(
            (int) ($recipient['usertype'] ?? self::GLPI_USER),
            'Contract_' . $contract->getID()
        );
    }
}
