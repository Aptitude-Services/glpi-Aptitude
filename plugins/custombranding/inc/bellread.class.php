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
 * Ce que chaque utilisateur a déjà vu dans sa cloche (GLPI 12) : le chiffre ne compte que le reste.
 *
 * Une ligne par utilisateur, ticket et raison d'être dans la cloche (« kind »). « state » dit de quel
 * événement il s'agissait (dernière réponse, attribution, mise en attente) : un nouvel événement du
 * même ticket est donc à voir de nouveau.
 *
 * Enregistré en base, et non dans le navigateur : la lecture suit l'utilisateur d'un poste à l'autre.
 */
class PluginCustombrandingBellread
{
    public const TABLE = 'glpi_plugin_custombranding_bellreads';

    /** Lignes écrites par requête. */
    private const BATCH = 200;

    /** @var bool|null la table existe */
    private static $ready = null;

    /**
     * @return void
     */
    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `users_id` int unsigned NOT NULL,
            `tickets_id` int unsigned NOT NULL,
            `kind` varchar(20) NOT NULL,
            `state` varchar(20) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_id_tickets_id_kind` (`users_id`, `tickets_id`, `kind`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=" . DBConnection::getDefaultCharset()
            . ' COLLATE=' . DBConnection::getDefaultCollation() . ' ROW_FORMAT=DYNAMIC');
        self::$ready = true;
    }

    /**
     * @return void
     */
    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->doQuery('DROP TABLE IF EXISTS `' . self::TABLE . '`');
        self::$ready = false;
    }

    /**
     * @return bool la table existe (GLPI 12, plugin à jour)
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
     * Parmi ces notifications, celles que l'utilisateur n'a pas encore vues.
     *
     * @param list<array{tickets_id: int, kind: string, state: string}> $entries
     *
     * @return list<array{tickets_id: int, kind: string, state: string}>
     */
    public static function getUnread(array $entries): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entries === [] || !self::isReady()) {
            return $entries;
        }

        $seen = [];
        foreach (
            $DB->request([
                'SELECT' => ['tickets_id', 'kind', 'state'],
                'FROM'   => self::TABLE,
                'WHERE'  => [
                    'users_id'   => (int) Session::getLoginUserID(),
                    'tickets_id' => array_values(array_unique(array_column($entries, 'tickets_id'))),
                ],
            ]) as $row
        ) {
            $seen[$row['kind']][(int) $row['tickets_id']] = (string) $row['state'];
        }

        return array_values(array_filter($entries, static function (array $entry) use ($seen): bool {
            return ($seen[$entry['kind']][$entry['tickets_id']] ?? null) !== $entry['state'];
        }));
    }

    /**
     * L'utilisateur a ouvert sa cloche : ces notifications sont vues.
     *
     * @param list<array{tickets_id: int, kind: string, state: string}> $unread
     *
     * @return bool false si rien ne peut être enregistré
     */
    public static function markAsRead(array $unread): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::isReady()) {
            return false;
        }
        if ($unread === []) {
            return true;
        }

        $users_id = (int) Session::getLoginUserID();
        foreach (array_chunk($unread, self::BATCH) as $entries) {
            $values = array_map(static function (array $entry) use ($DB, $users_id): string {
                return sprintf('(%d, %d, %s, %s)', $users_id, $entry['tickets_id'], $DB->quote($entry['kind']), $DB->quote($entry['state']));
            }, $entries);
            $DB->doQuery('INSERT INTO `' . self::TABLE . '` (`users_id`, `tickets_id`, `kind`, `state`) VALUES '
                . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE `state` = VALUES(`state`)');
        }

        // Tickets clos ou supprimés : ils ne reviendront plus dans la cloche.
        $DB->delete(self::TABLE, [
            'users_id' => $users_id,
            'NOT'      => [
                'tickets_id' => new \Glpi\DBAL\QuerySubQuery([
                    'SELECT' => 'id',
                    'FROM'   => Ticket::getTable(),
                    'WHERE'  => ['is_deleted' => 0, 'NOT' => ['status' => CommonITILObject::CLOSED]],
                ]),
            ],
        ]);
        return true;
    }
}
