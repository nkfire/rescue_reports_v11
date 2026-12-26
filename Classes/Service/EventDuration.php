<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

final class EventDuration
{
    public static function seconds($start, $end): ?int
    {
        $from = self::timestamp($start);
        $to = self::timestamp($end);
        return $from === null || $to === null || $to < $from ? null : $to - $from;
    }

    private static function timestamp($value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    public static function format(?int $seconds, string $fallback = '—'): string
    {
        if ($seconds === null) {
            return $fallback;
        }
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        return $hours ? sprintf('%d Std. %02d Min.', $hours, $minutes) : sprintf('%d Min.', $minutes);
    }
}
