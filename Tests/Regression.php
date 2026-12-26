<?php
declare(strict_types=1);

use Nkfire\RescueReports\Service\ChartBuilder;
use Nkfire\RescueReports\Service\EventDuration;
use Nkfire\RescueReports\Service\EventFilter;
use Nkfire\RescueReports\Service\EventNumberService;
use Nkfire\RescueReports\Service\StatisticsService;

if (PHP_SAPI !== 'cli') {
    exit;
}
foreach (glob(__DIR__ . '/../Classes/Service/*.php') as $file) {
    require_once $file;
}
date_default_timezone_set('Europe/Berlin');
$tests = 0;
function checkValue($actual, $expected, string $test): void
{
    global $tests;
    if ($actual !== $expected) {
        throw new RuntimeException($test . ' got ' . var_export($actual, true));
    }
    ++$tests;
}

checkValue(EventDuration::seconds('2026-01-01 15:00', '2026-01-01 14:30'), null, 'negative duration');
checkValue(EventDuration::seconds('2026-12-31 23:30', '2027-01-01 00:30'), 3600, 'midnight');
checkValue(EventDuration::seconds(new DateTime(), null), null, 'ongoing');
checkValue(EventDuration::format(90060), '25 Std. 01 Min.', 'multi-day');
checkValue(EventFilter::searchDate('29.02.2025'), null, 'invalid leap day');
checkValue(EventFilter::searchDate('29.02.2024')['to'], '2024-02-29', 'leap day');
checkValue(EventFilter::period(null, null, 0, null, null, null), [null, null], 'all years');
checkValue(EventFilter::period('2025-11-01', '2026-03-01', 2026, null, null, null),
    ['2026-01-01', '2026-03-01'], 'archive intersection');
checkValue(EventFilter::period('2025-11-01', null, 0, '2022-01-01', null, EventFilter::searchDate('2025')),
    ['2025-11-01', '2025-12-31'], 'archive and search');
$rows = [];
foreach ([[1, 1, 2026], [1, 2, 2026], [1, 2, 2026], [2, 2, 2026], [3, 3, 2026], [4, 2, 2027]] as [$uid, $station, $year]) {
    $rows[] = ['uid' => $uid, 'station_uid' => $station, 'start' => $year . '-01-01 10:00:00'];
}
checkValue(EventNumberService::index($rows), [1 => [1 => 1, 2 => 1], 2 => [2 => 2], 3 => [3 => 1], 4 => [2 => 1]], 'stations, tie, duplicate, reset');
$event = ['uid' => 1, 'year' => 2026, 'start' => '2026-01-02 10:00', 'end' => '2026-01-02 11:00', 'type_cat_uid' => 2, 'type_title' => 'TH'];
$b = ['uid' => 2, 'end' => '2026-01-02 10:30', 'enable_keyword_escalation' => 1, 'keyword_uid' => 3, 'keyword_cat_uid' => 5, 'keyword_cat_title' => 'Brand'] + $event;
$c = ['uid' => 3, 'end' => '2026-01-02 10:20'] + $event;
$stats = StatisticsService::yearly([$event, $event, $b, $c]);
checkValue($stats[2026]['total'], 3, 'unique city count');
checkValue($stats[2026]['yearTotalDuration'], '1 Std. 50 Min.', 'city duration');
checkValue(count($stats[2026]['svgPaths']), 2, 'escalation');
$bad = ['uid' => 4, 'end' => '2026-01-02 09:30'] + $event;
$stats = StatisticsService::yearly([$event, $bad, ['uid' => 5, 'year' => 2025] + $event], 1);
checkValue($stats[2026]['yearTotalDuration'], '1 Std. 00 Min.', 'reject negative in total');
checkValue($stats[2026]['categories'][0]['avgDuration'], '1 Std. 00 Min.', 'reject negative in average');
checkValue($stats[2026]['svgPaths'][0]['type'], 'circle', 'one category');
checkValue(array_keys($stats), [2026], 'year limit');
checkValue(isset($stats[2026]['yearCompare']), true, 'prior year comparison');
checkValue(count(ChartBuilder::monthly([], [2026], 0)['bars']), 12, 'empty months');
checkValue(StatisticsService::yearly([]), [], 'empty dataset');
$extra = StatisticsService::yearly([$event, $b, $c, $bad], 0, true, true);
checkValue($extra[2026]['durationExtremes']['longest']['uid'], 1, 'longest');
checkValue($extra[2026]['durationExtremes']['shortest']['uid'], 3, 'shortest');
checkValue($extra[2026]['categories'][1]['totalDuration'], '1 Std. 20 Min.', 'category total');
checkValue(isset($stats[2026]['durationExtremes']['longest']), false, 'optional extremes');
echo "$tests checks passed\n";
