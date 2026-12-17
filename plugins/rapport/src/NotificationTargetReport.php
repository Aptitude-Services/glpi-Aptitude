<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use Html;
use NotificationTarget;
use User;
use UserEmail;

/**
 * Notifications du circuit d'un rapport.
 *
 * Événements : soumis, validé, à corriger, envoyé au client, réception confirmée.
 * Destinataires propres au plugin (en plus des profils, groupes et administrateurs) :
 *  - le rédacteur ;
 *  - les valideurs possibles : le supérieur hiérarchique du rédacteur, ou à défaut
 *    les utilisateurs ayant le droit « Valider » sur l'entité du rapport ;
 *  - le valideur effectif ;
 *  - les contacts du client : utilisateurs ayant le droit « Confirmer la réception »
 *    sur l'entité du client final ou de l'ESN, et adresses saisies dans les
 *    paramètres de ces entités ;
 *  - les adresses saisies au moment de l'envoi.
 *
 * Modèles et destinataires restent modifiables dans Configuration > Notifications.
 *
 * @extends NotificationTarget<Report>
 */
class NotificationTargetReport extends NotificationTarget
{
    public const AUTHOR          = 9101;
    public const VALIDATORS      = 9102;
    public const VALIDATOR       = 9103;
    public const CLIENT_CONTACTS = 9104;
    public const EXTRA_ADDRESSES = 9105;

    public function getEvents()
    {
        return [
            'submit'   => __('Rapport soumis à validation', 'rapport'),
            'validate' => __('Rapport validé', 'rapport'),
            'reject'   => __('Rapport à corriger', 'rapport'),
            'send'     => __('Rapport envoyé au client', 'rapport'),
            'confirm'  => __('Réception confirmée par le client', 'rapport'),
            'sign'     => __('Rapport signé par le client', 'rapport'),
        ];
    }

    /**
     * Envoi au client : chaque destinataire reçoit son propre lien de signature (jeton
     * personnel). Le jeton passe dans les options du destinataire, ce qui donne aussi un
     * message par destinataire.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addAdditionnalUserInfo(array $data)
    {
        if ($this->raiseevent !== 'send' || !($this->obj instanceof Report)) {
            return [];
        }
        $users_id = (int) ($data['users_id'] ?? 0);
        $email    = trim((string) ($data['email'] ?? ''));
        if ($email === '' && $users_id > 0) {
            $email = (string) UserEmail::getDefaultForUser($users_id);
        }
        if ($users_id <= 0 && $email === '') {
            return [];
        }
        return ['rapport_token' => Signature::recipientToken($this->obj->getID(), $users_id, $email)];
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::AUTHOR, __('Rédacteur du rapport', 'rapport'));
        $this->addTarget(self::VALIDATORS, __('Valideurs possibles (supérieur du rédacteur, sinon droit « Valider »)', 'rapport'));
        $this->addTarget(self::VALIDATOR, __('Valideur du rapport', 'rapport'));
        $this->addTarget(self::CLIENT_CONTACTS, __('Contacts du client (droit « Confirmer la réception », adresses de l\'entité)', 'rapport'));
        $this->addTarget(self::EXTRA_ADDRESSES, __('Adresses saisies à l\'envoi', 'rapport'));
    }

    public function addSpecificTargets($data, $options)
    {
        if (!($this->obj instanceof Report)) {
            return;
        }
        switch ((int) $data['items_id']) {
            case self::AUTHOR:
                $this->addUserByField('users_id');
                break;

            case self::VALIDATOR:
                $this->addUserByField('users_id_validator');
                break;

            case self::VALIDATORS:
                $this->addValidators();
                break;

            case self::CLIENT_CONTACTS:
                foreach (self::clientContacts($this->obj) as $contact) {
                    $this->addToRecipientsList($contact);
                }
                break;

            case self::EXTRA_ADDRESSES:
                foreach (preg_split('/[\s,;]+/', (string) $this->obj->fields['sent_to']) ?: [] as $email) {
                    if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                        $this->addToRecipientsList(['email' => $email, 'language' => '']);
                    }
                }
                break;
        }
    }

    /**
     * Supérieur hiérarchique du rédacteur ; à défaut (ou s'il n'est pas joignable),
     * utilisateurs ayant le droit « Valider » sur l'entité du rapport, sauf le rédacteur.
     */
    private function addValidators(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $author_id  = (int) $this->obj->fields['users_id'];
        $author     = new User();
        $supervisor = new User();
        if (
            $author->getFromDB($author_id)
            && (int) ($author->fields['users_id_supervisor'] ?? 0) > 0
            && (int) $author->fields['users_id_supervisor'] !== $author_id
            && $supervisor->getFromDB((int) $author->fields['users_id_supervisor'])
        ) {
            $before = count($this->target);
            $this->addToRecipientsList([
                'users_id' => $supervisor->getID(),
                'language' => (string) ($supervisor->fields['language'] ?? ''),
            ]);
            if (count($this->target) > $before) {
                return;
            }
        }

        $criteria         = $this->getDistinctUserCriteria() + $this->getProfileJoinCriteria();
        $criteria['FROM'] = User::getTable();
        $criteria['INNER JOIN']['glpi_profilerights'] = [
            'ON' => [
                'glpi_profilerights'  => 'profiles_id',
                'glpi_profiles_users' => 'profiles_id',
            ],
        ];
        $where = [
            'glpi_profilerights.name'   => Report::$rightname,
            'glpi_profilerights.rights' => ['&', Report::VALIDATE],
            'NOT'                       => [User::getTable() . '.id' => $author_id],
        ];
        if (!empty($criteria['WHERE'])) {
            $where[] = $criteria['WHERE'];
        }
        $criteria['WHERE'] = $where;

        foreach ($DB->request($criteria) as $row) {
            $this->addToRecipientsList($row);
        }
    }

    /**
     * Contacts du client : utilisateurs actifs ayant le droit « Confirmer la réception »
     * sur l'entité du client final ou de l'ESN, puis adresses saisies dans les
     * paramètres « Rapports » de ces entités.
     *
     * @return list<array{users_id?: int, email?: string, language: string}>
     */
    public static function clientContacts(Report $report): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $client   = (int) $report->fields['entities_id_client'];
        $esn      = (int) $report->fields['entities_id_esn'];
        $entities = [];
        if ($client > 0) {
            $entities[] = $client;
        }
        if ($esn >= 0) {
            $entities[] = $esn;
        }
        if ($entities === []) {
            return [];
        }

        $contacts = [];
        $iterator = $DB->request([
            'FIELDS'     => ['glpi_users.id AS users_id', 'glpi_users.language AS language'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_users',
            'INNER JOIN' => [
                'glpi_profiles_users' => [
                    'ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id'],
                ],
                'glpi_profilerights' => [
                    'ON' => ['glpi_profilerights' => 'profiles_id', 'glpi_profiles_users' => 'profiles_id'],
                ],
            ],
            'WHERE'      => [
                'glpi_profiles_users.entities_id' => $entities,
                'glpi_profilerights.name'         => Report::$rightname,
                'glpi_profilerights.rights'       => ['&', Report::ACKNOWLEDGE],
                'glpi_users.is_active'            => 1,
                'glpi_users.is_deleted'           => 0,
            ],
        ]);
        foreach ($iterator as $row) {
            $contacts[] = ['users_id' => (int) $row['users_id'], 'language' => (string) ($row['language'] ?? '')];
        }

        $emails = [];
        foreach ($entities as $entity) {
            foreach (EntityConfig::emails($entity) as $email) {
                $emails[strtolower($email)] = $email;
            }
        }
        foreach ($emails as $email) {
            $contacts[] = ['email' => $email, 'language' => ''];
        }

        return $contacts;
    }

    /** Destinataires de l'envoi, pour les afficher avant de cliquer sur « Envoyer ». */
    public static function describeClientContacts(Report $report): string
    {
        $labels = [];
        foreach (self::clientContacts($report) as $contact) {
            if (isset($contact['users_id'])) {
                $email    = (string) UserEmail::getDefaultForUser($contact['users_id']);
                $labels[] = User::getFriendlyNameById($contact['users_id'])
                    . ($email !== '' ? ' <' . $email . '>' : ' (' . __('sans adresse', 'rapport') . ')');
            } elseif (isset($contact['email'])) {
                $labels[] = $contact['email'];
            }
        }
        $max = 8;
        if (count($labels) > $max) {
            $more   = count($labels) - $max;
            $labels = array_slice($labels, 0, $max);
            $labels[] = sprintf(_n('et %d autre', 'et %d autres', $more, 'rapport'), $more);
        }
        return implode(', ', $labels);
    }

    public function getTags()
    {
        $tags = [
            'rapport.action'       => _n('Event', 'Events', 1),
            'rapport.id'           => __('ID'),
            'rapport.reference'    => __('Référence', 'rapport'),
            'rapport.title'        => __('Titre', 'rapport'),
            'rapport.type'         => __('Type', 'rapport'),
            'rapport.document'     => __('Intitulé du document', 'rapport'),
            'rapport.status'       => __('Statut', 'rapport'),
            'rapport.contract'     => __('Contrat', 'rapport'),
            'rapport.esn'          => __('ESN', 'rapport'),
            'rapport.client'       => __('Client final', 'rapport'),
            'rapport.author'       => __('Rédacteur', 'rapport'),
            'rapport.validator'    => __('Valideur', 'rapport'),
            'rapport.fingerprint'  => __('Empreinte SHA-256', 'rapport'),
            'rapport.rejection'    => __('Motif de la correction', 'rapport'),
            'rapport.date'         => __('Date', 'rapport'),
            'rapport.period'       => __('Période', 'rapport'),
            'rapport.brand'        => __('Marque affichée (ESN ou Aptitude)', 'rapport'),
            'rapport.receivedby'   => __('Réception confirmée par', 'rapport'),
            'rapport.receiveddate' => __('Réception confirmée le', 'rapport'),
            'rapport.url'          => __('Lien vers le rapport dans GLPI', 'rapport'),
            'rapport.printurl'     => __('Lien de consultation du rapport', 'rapport'),
            'rapport.ackurl'       => __('Lien personnel du client : consulter, accuser réception, signer', 'rapport'),
            'rapport.signedby'     => __('Signé par (client)', 'rapport'),
            'rapport.signeddate'   => __('Signé le (client)', 'rapport'),
            'rapport.signdecision' => __('Décision du client', 'rapport'),
            'rapport.reservations' => __('Réserves du client', 'rapport'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }

    public function addDataForTemplate($event, $options = [])
    {
        if (!($this->obj instanceof Report)) {
            return;
        }
        $f        = $this->obj->fields;
        $id       = (int) $f['id'];
        $esn      = (int) $f['entities_id_esn'];
        $client   = (int) $f['entities_id_client'];
        $usertype = (int) ($options['additionnaloption']['usertype'] ?? self::GLPI_USER);
        $format   = $options['additionnaloption']['date_format'] ?? null;
        $events   = $this->getAllEvents();
        $base     = rtrim($this->getUrlBase(), '/') . '/plugins/rapport/front/';
        $token    = (string) ($options['additionnaloption']['rapport_token'] ?? '');
        $token    = preg_match('/^[a-f0-9]{64}$/', $token) ? $token : (string) ($f['ack_token'] ?? '');
        $ackurl   = $token !== '' ? $base . 'ack.php?token=' . $token : '';
        $signed   = Signature::active($id, Signature::ROLE_CLIENT);

        $period = '';
        if ($f['type'] === Report::TYPE_TRIMESTRIEL && !empty($f['date_begin'])) {
            $period = sprintf('T%d %s', (int) ceil((int) substr((string) $f['date_begin'], 5, 2) / 3), substr((string) $f['date_begin'], 0, 4));
        }

        $this->data['##rapport.action##']       = $events[$event] ?? '';
        $this->data['##rapport.id##']           = $id;
        $this->data['##rapport.reference##']    = (string) $f['reference'];
        $this->data['##rapport.title##']        = (string) $f['name'];
        $this->data['##rapport.type##']         = Report::getTypes()[$f['type']] ?? '';
        $this->data['##rapport.document##']     = Report::getDocumentTitles()[$f['type']] ?? '';
        $this->data['##rapport.status##']       = Report::getStatuses()[(int) $f['status']] ?? '';
        $this->data['##rapport.contract##']     = Builder::contractName((int) $f['contracts_id']);
        $this->data['##rapport.esn##']          = $esn > 0 ? EntityConfig::entityName($esn) : '';
        $this->data['##rapport.client##']       = $client > 0 ? EntityConfig::entityName($client) : __('Général (tous)', 'rapport');
        $this->data['##rapport.author##']       = (int) $f['users_id'] > 0 ? User::getFriendlyNameById((int) $f['users_id']) : '';
        $this->data['##rapport.validator##']    = (int) $f['users_id_validator'] > 0 ? User::getFriendlyNameById((int) $f['users_id_validator']) : '';
        $this->data['##rapport.fingerprint##']  = (string) $f['fingerprint'];
        $this->data['##rapport.rejection##']    = (string) $f['rejection_comment'];
        $this->data['##rapport.date##']         = !empty($f['date_begin']) ? (string) Html::convDateTime($f['date_begin'], $format) : '';
        $this->data['##rapport.period##']       = $period;
        $this->data['##rapport.brand##']        = EntityConfig::branding($esn)['name'];
        $this->data['##rapport.receivedby##']   = (string) $f['received_by'];
        $this->data['##rapport.receiveddate##'] = !empty($f['date_received']) ? (string) Html::convDateTime($f['date_received'], $format) : '';
        $this->data['##rapport.url##']          = $this->formatURL($usertype, '/plugins/rapport/front/report.form.php?id=' . $id);
        $this->data['##rapport.ackurl##']       = $ackurl;
        $this->data['##rapport.signedby##']     = $signed !== null ? (string) $signed['name'] : '';
        $this->data['##rapport.signeddate##']   = $signed !== null ? (string) Html::convDateTime($signed['date_creation'], $format) : '';
        $this->data['##rapport.signdecision##'] = $signed === null ? '' : ($signed['decision'] === Signature::DECISION_RESERVATIONS
            ? __('lu et approuvé, avec réserves', 'rapport')
            : __('lu et approuvé', 'rapport'));
        $this->data['##rapport.reservations##'] = $signed !== null && $signed['decision'] === Signature::DECISION_RESERVATIONS ? (string) $signed['comment'] : '';
        // Destinataire sans compte GLPI : la page du lien de confirmation affiche le rapport.
        $this->data['##rapport.printurl##']     = $usertype === self::ANONYMOUS_USER
            ? $ackurl
            : $this->formatURL($usertype, '/plugins/rapport/front/report.print.php?id=' . $id);

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }
}
