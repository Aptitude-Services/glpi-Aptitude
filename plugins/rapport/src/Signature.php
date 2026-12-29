<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use GLPIKey;

/**
 * Signatures des rapports signés avant la 2.4, et liens personnels des destinataires.
 *
 * Depuis la 2.4, un rapport n'est plus signé : le supérieur le valide et il part au client.
 * Les signatures déjà enregistrées restent affichées sur leurs rapports, en lecture seule.
 * Une signature dont l'empreinte ne correspond plus au contenu (Report::computeContentHash())
 * est signalée ; le sceau (HMAC avec la clé de GLPI) signale une ligne modifiée en base.
 */
final class Signature
{
    public const TABLE            = 'glpi_plugin_rapport_signatures';
    public const RECIPIENTS_TABLE = 'glpi_plugin_rapport_recipients';

    public const ROLE_AUTHOR    = 'author';
    public const ROLE_VALIDATOR = 'validator';
    public const ROLE_CLIENT    = 'client';

    public const DECISION_RESERVATIONS = 'reservations';

    /** État d'une signature par rapport au contenu actuel. */
    public const STATE_VALID    = 'valid';
    public const STATE_OUTDATED = 'outdated';
    public const STATE_ALTERED  = 'altered';

    /**
     * Signatures d'un rapport, dans l'ordre du circuit.
     *
     * @return list<array<string, mixed>>
     */
    public static function forReport(int $reports_id, bool $with_revoked = false): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($reports_id <= 0) {
            return [];
        }
        $where = ['reports_id' => $reports_id];
        if (!$with_revoked) {
            $where['is_revoked'] = 0;
        }
        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => 'id ASC']) as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Signature en vigueur pour un rôle, ou null. @return array<string, mixed>|null */
    public static function active(int $reports_id, string $role): ?array
    {
        foreach (array_reverse(self::forReport($reports_id)) as $row) {
            if ($row['role'] === $role) {
                return $row;
            }
        }
        return null;
    }

    /** Annule les signatures en vigueur d'un rôle (rapport renvoyé en correction). */
    public static function revoke(int $reports_id, string $role): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(self::TABLE, [
            'is_revoked'   => 1,
            'date_revoked' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['reports_id' => $reports_id, 'role' => $role, 'is_revoked' => 0]);
    }

    public static function deleteForReport(int $reports_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, ['reports_id' => $reports_id]);
        $DB->delete(self::RECIPIENTS_TABLE, ['reports_id' => $reports_id]);
    }

    /**
     * Valide si le sceau est intact et si l'empreinte signée est celle du contenu actuel.
     *
     * @param array<string, mixed> $row
     */
    public static function state(array $row, string $content_hash): string
    {
        if (!hash_equals(self::seal($row), (string) ($row['seal'] ?? ''))) {
            return self::STATE_ALTERED;
        }
        return hash_equals((string) $row['document_hash'], $content_hash) ? self::STATE_VALID : self::STATE_OUTDATED;
    }

    /**
     * Sceau d'une signature : HMAC-SHA256 de ses champs avec la clé de GLPI (fichier
     * glpicrypt.key, hors base). Sans clé lisible : simple SHA-256.
     *
     * L'origine de l'image n'entre dans le sceau que pour une image importée : les
     * signatures tracées, dont celles d'avant la 2.3, gardent le même sceau.
     *
     * @param array<string, mixed> $row
     */
    private static function seal(array $row): string
    {
        $fields = [
            (int) $row['reports_id'],
            (string) $row['role'],
            (int) $row['users_id'],
            (int) $row['recipients_id'],
            (string) $row['name'],
            (string) $row['function'],
            (string) $row['email'],
            (string) $row['decision'],
            (string) $row['comment'],
            hash('sha256', (string) $row['image']),
            (string) $row['method'],
            (string) $row['document_hash'],
            (string) $row['ip_address'],
            (string) $row['signed_utc'],
        ];
        if (($row['image_source'] ?? 'drawn') !== 'drawn') {
            $fields[] = 'image_source=' . $row['image_source'];
        }
        $payload = implode("\n", $fields);
        try {
            $key = (new GLPIKey())->get();
        } catch (\Throwable) {
            $key = null;
        }
        return $key !== null && $key !== ''
            ? hash_hmac('sha256', $payload, $key)
            : hash('sha256', $payload);
    }

    // ------------------------------------------------------------------
    // Destinataires : un lien personnel par destinataire de l'envoi
    // ------------------------------------------------------------------

    /** Jeton du destinataire (créé au premier envoi, repris aux renvois). */
    public static function recipientToken(int $reports_id, int $users_id, string $email): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $email = mb_strtolower(trim($email));
        $where = ['reports_id' => $reports_id, 'users_id' => $users_id, 'email' => $email];
        $row   = $DB->request(['FROM' => self::RECIPIENTS_TABLE, 'WHERE' => $where, 'LIMIT' => 1])->current();
        if (is_array($row)) {
            return (string) $row['token'];
        }
        $token = bin2hex(random_bytes(32));
        $DB->insert(self::RECIPIENTS_TABLE, $where + [
            'token'         => $token,
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
        return $token;
    }

    /** @return array<string, mixed>|null */
    public static function recipientByToken(string $token): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $DB->request(['FROM' => self::RECIPIENTS_TABLE, 'WHERE' => ['token' => $token], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }
}
