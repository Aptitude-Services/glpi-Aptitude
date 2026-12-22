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
 * Référence d'un ticket propre à chaque entité (espace client, GLPI 12) : « T-00042 ».
 *
 * Chaque entité a sa propre suite de numéros, donnée à la création du ticket. Un ticket déplacé
 * vers une autre entité reçoit un numéro de celle-ci. Un numéro n'est jamais réutilisé, même
 * après la suppression définitive de son ticket.
 */
class PluginCustombrandingTicketref
{
    public const TABLE          = 'glpi_plugin_custombranding_ticketrefs';
    private const COUNTER_TABLE = 'glpi_plugin_custombranding_ticketcounters';

    /** Référence en SQL à partir d'un numéro : cinq chiffres au moins. */
    private const SQL_FORMAT = "CONCAT('T-', LPAD(%1\$s, GREATEST(5, CHAR_LENGTH(%1\$s)), '0'))";

    /** @var bool|null */
    private static $ready = null;

    /**
     * Tables, numéros des tickets existants (dans l'ordre de leur création) et colonne dans la
     * liste des tickets de l'interface standard. Relancée à chaque mise à jour : ne complète que
     * ce qui manque.
     *
     * @return void
     */
    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $is_new  = !$DB->tableExists(self::TABLE);
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=' . DBConnection::getDefaultCharset()
            . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC';

        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL,
            `entities_id` int unsigned NOT NULL DEFAULT '0',
            `number` int unsigned NOT NULL,
            `reference` varchar(20) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `tickets_id` (`tickets_id`),
            UNIQUE KEY `entities_id_number` (`entities_id`, `number`)
        ) " . $options);
        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::COUNTER_TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `entities_id` int unsigned NOT NULL DEFAULT '0',
            `last_number` int unsigned NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`)
        ) " . $options);

        self::numberExistingTickets();
        self::$ready = true;

        $column = ['itemtype' => Ticket::class, 'num' => PluginCustombrandingIdprivacy::REFERENCE_OPTION, 'users_id' => 0];
        if ($is_new && countElementsInTable('glpi_displaypreferences', $column) === 0) {
            $last = $DB->request([
                'SELECT' => ['MAX' => 'rank AS last_rank'],
                'FROM'   => 'glpi_displaypreferences',
                'WHERE'  => ['itemtype' => Ticket::class, 'users_id' => 0, 'interface' => 'central'],
            ])->current();
            $DB->insert('glpi_displaypreferences', $column + [
                'rank'      => (int) ($last['last_rank'] ?? 0) + 1,
                'interface' => 'central',
            ]);
        }
    }

    private static function numberExistingTickets(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery(
            'INSERT INTO `' . self::TABLE . '` (`tickets_id`, `entities_id`, `number`, `reference`)
             SELECT `new`.`id`, `new`.`entities_id`, `new`.`number`, ' . sprintf(self::SQL_FORMAT, '`new`.`number`') . '
             FROM (
                SELECT `t`.`id`, `t`.`entities_id`,
                       COALESCE(`c`.`last_number`, 0)
                       + ROW_NUMBER() OVER (PARTITION BY `t`.`entities_id` ORDER BY `t`.`id`) AS `number`
                FROM `glpi_tickets` AS `t`
                LEFT JOIN `' . self::TABLE . '` AS `r` ON `r`.`tickets_id` = `t`.`id`
                LEFT JOIN `' . self::COUNTER_TABLE . '` AS `c` ON `c`.`entities_id` = `t`.`entities_id`
                WHERE `r`.`id` IS NULL
             ) AS `new`'
        );
        $DB->doQuery(
            'INSERT INTO `' . self::COUNTER_TABLE . '` (`entities_id`, `last_number`)
             SELECT `entities_id`, MAX(`number`) FROM `' . self::TABLE . '` GROUP BY `entities_id`
             ON DUPLICATE KEY UPDATE `last_number` = GREATEST(`last_number`, VALUES(`last_number`))'
        );
    }

    /**
     * @return void
     */
    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        $DB->doQuery('DROP TABLE IF EXISTS `' . self::COUNTER_TABLE . '`');
        $DB->delete('glpi_displaypreferences', [
            'itemtype' => Ticket::class,
            'num'      => PluginCustombrandingIdprivacy::REFERENCE_OPTION,
        ]);
        self::$ready = false;
    }

    /**
     * @return bool les tables existent (GLPI 12, plugin à jour)
     */
    public static function isReady(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$ready === null) {
            self::$ready = PluginCustombrandingToolbox::isGlpi12OrLater() && $DB->tableExists(self::TABLE);
        }
        return self::$ready;
    }

    /**
     * @param int[] $tickets_ids
     *
     * @return array<int, array{number: int, reference: string}> par identifiant de ticket
     */
    public static function getMany(array $tickets_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $references = [];
        if ($tickets_ids !== [] && self::isReady()) {
            $rows = $DB->request([
                'SELECT' => ['tickets_id', 'number', 'reference'],
                'FROM'   => self::TABLE,
                'WHERE'  => ['tickets_id' => array_values(array_unique($tickets_ids))],
            ]);
            foreach ($rows as $row) {
                $references[(int) $row['tickets_id']] = ['number' => (int) $row['number'], 'reference' => (string) $row['reference']];
            }
        }
        return $references;
    }

    /**
     * Référence d'un ticket ; donnée maintenant s'il n'en a pas (ticket créé pendant que le
     * plugin était désactivé, ou courriel préparé avant le hook « item_add »).
     *
     * @param int $tickets_id
     *
     * @return string vide si le ticket n'existe pas
     */
    public static function get(int $tickets_id): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($tickets_id <= 0 || !self::isReady()) {
            return '';
        }
        $reference = self::getMany([$tickets_id])[$tickets_id]['reference'] ?? '';
        if ($reference !== '') {
            return $reference;
        }

        $ticket = $DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => Ticket::getTable(),
            'WHERE'  => ['id' => $tickets_id],
        ])->current();
        if (!is_array($ticket)) {
            return '';
        }

        $number = self::nextNumber((int) $ticket['entities_id']);
        // IGNORE : une autre page a pu donner une référence à ce ticket entre-temps.
        $DB->doQuery(sprintf(
            'INSERT IGNORE INTO `%s` (`tickets_id`, `entities_id`, `number`, `reference`) VALUES (%d, %d, %d, %s)',
            self::TABLE,
            $tickets_id,
            (int) $ticket['entities_id'],
            $number,
            sprintf(self::SQL_FORMAT, $number)
        ));
        return self::getMany([$tickets_id])[$tickets_id]['reference'] ?? '';
    }

    /** Numéro suivant de l'entité, en une seule requête : deux créations simultanées diffèrent. */
    private static function nextNumber(int $entities_id): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery(sprintf(
            'INSERT INTO `%s` (`entities_id`, `last_number`) VALUES (%d, 1)
             ON DUPLICATE KEY UPDATE `last_number` = LAST_INSERT_ID(`last_number` + 1)',
            self::COUNTER_TABLE,
            $entities_id
        ));
        if ($DB->getAffectedRows() === 1) {
            return 1; // première référence de l'entité
        }
        return (int) $DB->fetchRow($DB->doQuery('SELECT LAST_INSERT_ID()'))[0];
    }

    /**
     * Hook « item_add » sur Ticket.
     *
     * @param mixed $ticket
     *
     * @return void
     */
    public static function onAdd($ticket): void
    {
        if ($ticket instanceof Ticket) {
            self::get((int) $ticket->getID());
        }
    }

    /**
     * Hook « item_update » sur Ticket : changement d'entité.
     *
     * @param mixed $ticket
     *
     * @return void
     */
    public static function onUpdate($ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($ticket instanceof Ticket && in_array('entities_id', $ticket->updates, true) && self::isReady()) {
            $DB->delete(self::TABLE, [
                'tickets_id' => (int) $ticket->getID(),
                'NOT'        => ['entities_id' => (int) $ticket->fields['entities_id']],
            ]);
            self::get((int) $ticket->getID());
        }
    }

    /**
     * Hook « item_purge » sur Ticket.
     *
     * @param mixed $ticket
     *
     * @return void
     */
    public static function onPurge($ticket): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($ticket instanceof Ticket && self::isReady()) {
            $DB->delete(self::TABLE, ['tickets_id' => (int) $ticket->getID()]);
        }
    }

    /**
     * Référence du ticket de la ligne, pour une option de recherche de la table des tickets.
     *
     * @return string
     */
    public static function getComputation(): string
    {
        return '(SELECT `reference` FROM `' . self::TABLE . '` WHERE `tickets_id` = TABLE.`id`)';
    }
}
