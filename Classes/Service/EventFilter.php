<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

final class EventFilter
{
    /** Configured archive boundaries cannot be widened by a submitted form. */
    public static function period($from, $to, int $year, ?string $inputFrom, ?string $inputTo, ?array $search): array
    {
        $lower = ($date = self::date($from)) ? $date->format('Y-m-d') : null;
        $upper = ($date = self::date($to)) ? $date->format('Y-m-d') : null;
        $start = self::inputDate($inputFrom);
        $end = self::inputDate($inputTo);
        if (!$start && !$end && $year > 0) {
            $start = sprintf('%04d-01-01', $year);
            $end = sprintf('%04d-12-31', $year);
        }
        $starts = array_filter([$lower, $start, $search['from'] ?? null]);
        $ends = array_filter([$upper, $end, $search['to'] ?? null]);
        return [$starts ? max($starts) : null, $ends ? min($ends) : null];
    }

    private static function inputDate(?string $value): ?string
    {
        return $value && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
            && self::searchDate($value) !== null ? $value : null;
    }

    /**
     * Recognizes a date entered as the complete search term.
     *
     * @return array{from: string, to: string}|null
     */
    public static function searchDate(string $searchTerm): ?array
    {
        $searchTerm = trim($searchTerm);
        $date = null;

        if (preg_match('/^\d{4}$/', $searchTerm)) {
            return ['from' => $searchTerm . '-01-01', 'to' => $searchTerm . '-12-31'];
        }

        foreach (['!Y-m-d', '!d.m.Y', '!d/m/Y'] as $format) {
            $candidate = \DateTime::createFromFormat($format, $searchTerm);
            $errors = \DateTime::getLastErrors();
            if ($candidate instanceof \DateTime && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $date = $candidate;
                break;
            }
        }

        if (!$date instanceof \DateTime) {
            return null;
        }

        $formattedDate = $date->format('Y-m-d');
        return ['from' => $formattedDate, 'to' => $formattedDate];
    }

    public static function date($value): ?\DateTime
    {
        if ($value instanceof \DateTime) {
            return clone $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return new \DateTime($value->format('Y-m-d H:i:s'));
        }

        if ($value === null || $value === '' || $value === '0') {
            return null;
        }

        if (is_numeric($value)) {
            return (new \DateTime())->setTimestamp((int)$value);
        }

        if (is_string($value) && strtotime($value) !== false) {
            return new \DateTime($value);
        }

        return null;
    }
}
