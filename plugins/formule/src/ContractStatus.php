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
use DateTimeImmutable;

/**
 * Statut d'un contrat, calculé à chaque lecture avec sa date de début et sa durée : il n'est
 * enregistré nulle part, donc toujours juste, sans tâche planifiée ni ouverture de la fiche.
 *
 *  - À compléter : date de début ou durée manquante ;
 *  - À venir     : le contrat n'a pas commencé ;
 *  - Actif       : jusqu'au dernier jour inclus ; en tacite reconduction, toujours ;
 *  - Expiré      : le dernier jour est passé.
 *
 * Dernier jour = date de début + durée en mois − 1 jour, comme sur la fiche GLPI (12 mois à partir
 * du 01/01 : 31/12). En tacite reconduction, c'est celui de la période en cours : durée initiale,
 * puis périodes de la « périodicité de renouvellement », ou de la durée initiale à défaut.
 *
 * La même règle existe en PHP (fiche, alertes) et en SQL (colonne et filtre de la liste).
 */
final class ContractStatus
{
    public const ACTIVE     = 'active';
    public const EXPIRED    = 'expired';
    public const UPCOMING   = 'upcoming';
    public const INCOMPLETE = 'incomplete';

    /**
     * @return array<string, string>
     */
    public static function getLabels(): array
    {
        return [
            self::ACTIVE     => __('Actif', 'formule'),
            self::EXPIRED    => __('Expiré', 'formule'),
            self::UPCOMING   => __('À venir', 'formule'),
            self::INCOMPLETE => __('À compléter', 'formule'),
        ];
    }

    public static function badge(string $status): string
    {
        $class = match ($status) {
            self::ACTIVE   => 'bg-green-lt',
            self::EXPIRED  => 'bg-red-lt',
            self::UPCOMING => 'bg-blue-lt',
            default        => 'bg-orange-lt',
        };
        return isset(self::getLabels()[$status])
            ? '<span class="badge ' . $class . '">' . htmlescape(self::getLabels()[$status]) . '</span>'
            : '';
    }

    /**
     * @param array<string, mixed> $contract champs du contrat
     * @param string|null          $today    AAAA-MM-JJ, aujourd'hui par défaut
     */
    public static function of(array $contract, ?string $today = null): string
    {
        $today ??= date('Y-m-d');
        if (!self::hasPeriod($contract)) {
            return self::INCOMPLETE;
        }
        if (self::beginDate($contract) > $today) {
            return self::UPCOMING;
        }
        return self::lastDay($contract, $today) >= $today ? self::ACTIVE : self::EXPIRED;
    }

    /**
     * Dernier jour du contrat ; en tacite reconduction, de la période en cours.
     *
     * @param array<string, mixed> $contract
     *
     * @return string|null AAAA-MM-JJ, null s'il manque la date de début ou la durée
     */
    public static function lastDay(array $contract, ?string $today = null): ?string
    {
        return self::currentPeriod($contract, $today)['last'] ?? null;
    }

    /**
     * Premier jour du contrat ; en tacite reconduction, de la période en cours.
     *
     * @param array<string, mixed> $contract
     *
     * @return string|null AAAA-MM-JJ, null s'il manque la date de début ou la durée
     */
    public static function firstDay(array $contract, ?string $today = null): ?string
    {
        return self::currentPeriod($contract, $today)['first'] ?? null;
    }

    /**
     * Cette date est-elle le dernier jour du contrat, ou d'une de ses périodes en tacite
     * reconduction ? Sert à reconnaître une échéance encore valable quand les dates changent.
     *
     * @param array<string, mixed> $contract
     */
    public static function isLastDay(array $contract, string $date): bool
    {
        return self::lastDay($contract, $date) === $date;
    }

    /**
     * @param array<string, mixed> $contract
     */
    public static function isTacit(array $contract): bool
    {
        return (int) ($contract['renewal'] ?? 0) === Contract::RENEWAL_TACIT;
    }

    /**
     * Mois ajoutés comme en SQL : le 31 janvier + 1 mois est le 28 (ou 29) février.
     */
    public static function addMonths(string $date, int $months): string
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        $total = $year * 12 + $month - 1 + $months;
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', intdiv($total, 12), $total % 12 + 1));
        return $first->format('Y-m-') . sprintf('%02d', min($day, (int) $first->format('t')));
    }

    /**
     * La même règle en SQL, sur la table glpi_contracts.
     *
     * @param string|null $today AAAA-MM-JJ, aujourd'hui par défaut
     */
    public static function getSqlExpression(?string $today = null): string
    {
        $day   = $today !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1 ? "'$today'" : 'CURDATE()';
        $begin = '`glpi_contracts`.`begin_date`';
        $end   = "DATE_ADD($begin, INTERVAL `glpi_contracts`.`duration` MONTH)";
        return "CASE WHEN $begin IS NULL OR `glpi_contracts`.`duration` <= 0 THEN '" . self::INCOMPLETE . "'"
            . " WHEN $begin > $day THEN '" . self::UPCOMING . "'"
            . ' WHEN `glpi_contracts`.`renewal` = ' . Contract::RENEWAL_TACIT . " OR $end > $day THEN '" . self::ACTIVE . "'"
            . " ELSE '" . self::EXPIRED . "' END";
    }

    /**
     * @param array<string, mixed> $contract
     *
     * @return array{first: string, last: string}|null null s'il manque la date de début ou la durée
     */
    private static function currentPeriod(array $contract, ?string $today): ?array
    {
        if (!self::hasPeriod($contract)) {
            return null;
        }
        $today ??= date('Y-m-d');
        $begin   = self::beginDate($contract);
        $first   = $begin;
        $months  = (int) $contract['duration'];
        $next    = self::addMonths($begin, $months);
        while (self::isTacit($contract) && $next <= $today) {
            $first   = $next;
            $months += self::renewalPeriod($contract);
            $next    = self::addMonths($begin, $months);
        }
        return ['first' => $first, 'last' => self::dayBefore($next)];
    }

    /**
     * @param array<string, mixed> $contract
     */
    private static function hasPeriod(array $contract): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($contract['begin_date'] ?? '')) === 1
            && (int) ($contract['duration'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $contract
     */
    private static function beginDate(array $contract): string
    {
        return substr((string) $contract['begin_date'], 0, 10);
    }

    /**
     * @param array<string, mixed> $contract
     */
    private static function renewalPeriod(array $contract): int
    {
        $periodicity = (int) ($contract['periodicity'] ?? 0);
        return $periodicity > 0 ? $periodicity : (int) $contract['duration'];
    }

    private static function dayBefore(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }
}
