<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Advanceddashboard;

use DateTimeImmutable;
use Html;

/**
 * Période analysée et période précédente de même durée.
 *
 * La période vient du filtre natif « Date de création » du tableau de bord ;
 * sans filtre, ce sont les 30 derniers jours (aujourd'hui inclus).
 * Bornes : début inclus, fin exclue (minuit du lendemain du dernier jour).
 */
final class Period
{
    public const DEFAULT_DAYS = 30;

    private function __construct(
        public readonly DateTimeImmutable $begin,
        public readonly DateTimeImmutable $end,
        public readonly DateTimeImmutable $previousBegin,
        public readonly int $days,
    ) {
    }

    /**
     * @param array<string, mixed> $apply_filters valeurs des filtres du tableau de bord
     */
    public static function fromFilters(array $apply_filters): self
    {
        $dates = $apply_filters['dates'] ?? null;
        if (is_array($dates) && count($dates) === 2) {
            $begin_ts = strtotime((string) ($dates[0] ?? ''));
            $end_ts   = strtotime((string) ($dates[1] ?? ''));
            if ($begin_ts !== false && $end_ts !== false && $end_ts >= $begin_ts) {
                $begin = (new DateTimeImmutable())->setTimestamp($begin_ts)->setTime(0, 0);
                $end   = (new DateTimeImmutable())->setTimestamp($end_ts)->setTime(0, 0)->modify('+1 day');
                return self::build($begin, $end);
            }
        }

        $end = (new DateTimeImmutable('tomorrow'));
        return self::build($end->modify('-' . self::DEFAULT_DAYS . ' days'), $end);
    }

    private static function build(DateTimeImmutable $begin, DateTimeImmutable $end): self
    {
        $days = max(1, (int) $begin->diff($end)->days);
        return new self($begin, $end, $begin->modify("-{$days} days"), $days);
    }

    /** Fin de période pour un état instantané (backlog) : jamais dans le futur. */
    public function snapshotEnd(): DateTimeImmutable
    {
        $now = new DateTimeImmutable();
        return $this->end > $now ? $now : $this->end;
    }

    public function lengthSeconds(): int
    {
        return max(1, $this->end->getTimestamp() - $this->begin->getTimestamp());
    }

    public function previousLengthSeconds(): int
    {
        return max(1, $this->begin->getTimestamp() - $this->previousBegin->getTimestamp());
    }

    public static function sql(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    /** « du 01/11/2026 au 30/11/2026 » (dernier jour inclus). */
    public function label(): string
    {
        return self::rangeLabel($this->begin, $this->end);
    }

    public function previousLabel(): string
    {
        return self::rangeLabel($this->previousBegin, $this->begin);
    }

    private static function rangeLabel(DateTimeImmutable $begin, DateTimeImmutable $end): string
    {
        return sprintf(
            __('du %1$s au %2$s', 'advanceddashboard'),
            Html::convDate($begin->format('Y-m-d')),
            Html::convDate($end->modify('-1 day')->format('Y-m-d'))
        );
    }
}
