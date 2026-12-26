<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

final class StatisticsService
{
    /** Input sorted by descending year. Count each incident only once. */
    public static function yearly(iterable $rows, int $maxYears = 0, bool $longest = false, bool $shortest = false): array
    {
        $raw = $seen = $extremes = [];
        $typeCountsByYearAndCategory = [];

        foreach ($rows as $row) {
            $year = (int)($row['year'] ?? 0);
            if ($year <= 0 || isset($seen[$row['uid']])) {
                continue;
            }

            $seen[$row['uid']] = true;
            $useKeywordEscalation = (int)($row['enable_keyword_escalation'] ?? 0) === 1
                && (int)($row['keyword_uid'] ?? 0) > 0;

            $categoryUid = (int)($useKeywordEscalation ? ($row['keyword_cat_uid'] ?? 0) : ($row['type_cat_uid'] ?? 0));
            $categoryTitle = trim((string)($useKeywordEscalation ? ($row['keyword_cat_title'] ?? '') : ($row['type_cat_title'] ?? '')));
            $categoryColor = trim((string)($useKeywordEscalation ? ($row['keyword_cat_color'] ?? '') : ($row['type_cat_color'] ?? '')));
            $effectiveTypeTitle = trim((string)($useKeywordEscalation ? ($row['keyword_title'] ?? '') : ($row['type_title'] ?? '')));

            if (!isset($raw[$year][$categoryUid])) {
                $raw[$year][$categoryUid] = [
                    'uid' => $categoryUid,
                    'title' => $categoryTitle !== '' ? $categoryTitle : '– ohne Kategorie –',
                    'color' => $categoryColor !== '' ? $categoryColor : '#95a5a6',
                    'count' => 0,
                    'duration_sum_sec' => 0,
                    'duration_count' => 0,
                ];
            }

            $raw[$year][$categoryUid]['count']++;

            $durationSeconds = EventDuration::seconds(
                $row['start'] ?? null,
                $row['end'] ?? null
            );
            if ($durationSeconds !== null) {
                $raw[$year][$categoryUid]['duration_sum_sec'] += $durationSeconds;
                $raw[$year][$categoryUid]['duration_count']++;
            }

            if (($longest || $shortest) && $durationSeconds > 0) {
                $entry = [
                    'uid' => (int)$row['uid'],
                    'title' => trim((string)($row['title'] ?? '')) ?: 'Ohne Titel',
                    'date' => date('d.m.Y', strtotime($row['start'])),
                    'duration' => EventDuration::format($durationSeconds),
                    'durationSeconds' => $durationSeconds,
                ];
                if ($longest && $durationSeconds > ($extremes[$year]['longest']['durationSeconds'] ?? 0)) {
                    $extremes[$year]['longest'] = $entry;
                }
                if ($shortest && $durationSeconds < ($extremes[$year]['shortest']['durationSeconds'] ?? PHP_INT_MAX)) {
                    $extremes[$year]['shortest'] = $entry;
                }
            }

            if ($effectiveTypeTitle !== '') {
                $typeCountsByYearAndCategory[$year][$categoryUid][$effectiveTypeTitle] =
                    ($typeCountsByYearAndCategory[$year][$categoryUid][$effectiveTypeTitle] ?? 0) + 1;
            }
        }

        $statistics = [];
        foreach ($raw as $year => $categories) {
            uasort(
                $categories,
                static fn(array $left, array $right): int => strcasecmp($left['title'], $right['title'])
            );

            $categories = array_values($categories);
            $total = array_sum(array_column($categories, 'count'));
            foreach ($categories as &$cat) {
                $cat['percent'] = $total > 0 ? round($cat['count'] / $total * 100, 1) : 0.0;
                $avgDurationSeconds = $cat['duration_count'] > 0
                    ? (int)round($cat['duration_sum_sec'] / $cat['duration_count'])
                    : null;
                $cat['total_dur_sec'] = $cat['duration_sum_sec'];
                $cat['totalDuration'] = EventDuration::format($cat['duration_count'] ? $cat['duration_sum_sec'] : null);
                $cat['avgDuration'] = EventDuration::format($avgDurationSeconds);
                $cat['types'] = self::buildTypeStatistics(
                    $typeCountsByYearAndCategory[$year][$cat['uid']] ?? [],
                    $cat['count']
                );
            }
            unset($cat);

            $statistics[$year] = [
                'total' => $total,
                'categories' => $categories,
                'durationExtremes' => $extremes[$year] ?? [],
                'svgPaths' => ChartBuilder::pie($categories, $total),
            ];
        }

        foreach ($statistics as &$entry) {
            $seconds = array_sum(array_column($entry['categories'], 'duration_sum_sec'));
            $entry['yearTotalDuration'] = EventDuration::format(
                array_sum(array_column($entry['categories'], 'duration_count')) ? $seconds : null
            );
        }
        unset($entry);

        foreach (array_keys($statistics) as $year) {
            $prevYear = $year - 1;
            if (!isset($statistics[$prevYear])) {
                continue;
            }
            $current = $statistics[$year]['total'];
            $previous = $statistics[$prevYear]['total'];
            if ($previous <= 0) {
                continue;
            }
            $diff = $current - $previous;
            $percent = round(abs($diff) / $previous * 100, 1);
            $percentFormatted = str_replace('.', ',', (string)$percent);
            if ($diff > 0) {
                $label = sprintf('+%s %% mehr als %d (%d Einsätze)', $percentFormatted, $prevYear, $previous);
            } elseif ($diff < 0) {
                $label = sprintf('−%s %% weniger als %d (%d Einsätze)', $percentFormatted, $prevYear, $previous);
            } else {
                $label = sprintf('gleich viele Einsätze wie %d', $prevYear);
            }
            $statistics[$year]['yearCompare'] = $label;
        }

        if ($maxYears > 0) {
            $statistics = array_slice($statistics, 0, $maxYears, true);
        }

        return $statistics;
    }

    /**
     * @param array<string,int> $typeCounts
     * @return array<int,array{title:string,count:int,percent:float}>
     */
    private static function buildTypeStatistics(array $typeCounts, int $categoryCount): array
    {
        if ($typeCounts === []) {
            return [];
        }

        arsort($typeCounts);

        $result = [];
        foreach ($typeCounts as $title => $count) {
            $result[] = [
                'title' => (string)$title,
                'count' => $count,
                'percent' => $categoryCount > 0 ? round($count / $categoryCount * 100, 1) : 0.0,
            ];
        }

        usort(
            $result,
            static function (array $left, array $right): int {
                $countCompare = $right['count'] <=> $left['count'];
                if ($countCompare !== 0) {
                    return $countCompare;
                }

                return strcasecmp($left['title'], $right['title']);
            }
        );

        return $result;
    }

}
