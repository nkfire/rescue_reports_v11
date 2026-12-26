<?php
declare(strict_types=1);
namespace Nkfire\RescueReports\Controller;

use Nkfire\RescueReports\Domain\Model\Event;
use Nkfire\RescueReports\Domain\Repository\EventRepository;
use Nkfire\RescueReports\Domain\Repository\StationRepository;
use Nkfire\RescueReports\Utility\CompactListBuilder;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use Nkfire\RescueReports\Service\EventFilter;
use Nkfire\RescueReports\Service\EventNumberService;
use Nkfire\RescueReports\Service\VehicleGroupingService;
use Nkfire\RescueReports\PageTitle\EventPageTitleProvider;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class EventController extends ActionController
{
    protected EventRepository $eventRepository;
    protected StationRepository $stationRepository;
    private EventNumberService $numbers;

    public function __construct(EventRepository $eventRepository)
    {
        $this->eventRepository = $eventRepository;
        $this->numbers = new EventNumberService($eventRepository);
    }

    public function injectStationRepository(StationRepository $stationRepository): void
    {
        $this->stationRepository = $stationRepository;
    }

    /**
     * Liste aller Einsätze (mit optionalen FlexForm-Filtern)
     */
    public function listAction(
        ?string $searchWord = null,
        ?string $station = null,
        ?string $year = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): ResponseInterface {
        return $this->renderList(false, $searchWord, $station, $year, $dateFrom, $dateTo);
    }

    /**
     * Cards-Ansicht (wie list, aber mit Card-Grid Layout)
     */
    public function cardsAction(
        ?string $searchWord = null,
        ?string $station = null,
        ?string $year = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): ResponseInterface {
        return $this->renderList(true, $searchWord, $station, $year, $dateFrom, $dateTo);
    }

    private function renderList(
        bool $cards,
        ?string $searchWord,
        ?string $station,
        ?string $year,
        ?string $dateFrom,
        ?string $dateTo
    ): ResponseInterface {
        $maxCount = (int)($this->settings['maxCount'] ?? 0);
        $dateFromValue = $this->settings['dateFrom'] ?? null;
        $dateToValue   = $this->settings['dateTo'] ?? null;
        $enableSearch = (bool)($this->settings['enableSearch'] ?? false);
        $templateVariant     = $this->normalizeTemplateVariant((string)($this->settings['templateVariant'] ?? 'bootstrap'));
        $showStatistics      = (bool)($this->settings['showStatistics'] ?? false);
        $statisticsPosition  = (string)($this->settings['statisticsPosition'] ?? 'below');
        $statisticsYears     = (int)($this->settings['statisticsYears'] ?? 0);
        $showLongestOperation = (bool)($this->settings['showLongestOperation'] ?? false);
        $showShortestOperation = (bool)($this->settings['showShortestOperation'] ?? false);
        $enableYearFilter    = (bool)($this->settings['enableYearFilter'] ?? false);
        $enableDateFilter    = (bool)($this->settings['enableDateFilter'] ?? false);
        $showStationFilter   = (bool)($this->settings['showStationFilter'] ?? true);
        $showMapView         = (bool)($this->settings['showMapView'] ?? false);
        if ($showMapView && !$cards) {
            $this->registerMap();
        }
        $mapPosition         = (string)($this->settings['mapPosition'] ?? 'below');
        $yearFilterDefault = $this->settings['yearFilterDefault'] ?? 'all';
        $selectedYear = $year === null
            ? ($yearFilterDefault === 'current' ? (int)date('Y') : 0)
            : max(0, min(9999, (int)$year));
        $hasExplicitDateFilter = $enableDateFilter && ($dateFrom || $dateTo);
        $submittedSearchWord = $enableSearch ? trim((string)$searchWord) : '';
        $searchDateRange = EventFilter::searchDate($submittedSearchWord);
        $searchWord = $searchDateRange ? '' : $submittedSearchWord;
        [$from, $to] = EventFilter::period(
            $dateFromValue, $dateToValue, $selectedYear,
            $enableDateFilter ? $dateFrom : null,
            $enableDateFilter ? $dateTo : null,
            $searchDateRange
        );
        $dateFromDt = EventFilter::date($hasExplicitDateFilter ? $from : $dateFromValue);
        $dateToDt = EventFilter::date($hasExplicitDateFilter ? $to : $dateToValue);
        $dateFromStr = $hasExplicitDateFilter ? ($from ?? '') : '';
        $dateToStr = $hasExplicitDateFilter ? ($to ?? '') : '';
        $dateFrom = $from;
        $dateTo = $to;

        $detailPageUid = $this->normalizeDetailPageUid($this->settings['detailPageUid'] ?? null);
        $listPageUid   = $this->normalizeDetailPageUid($this->settings['listPageUid'] ?? null);
        $widgetTitle   = trim((string)($this->settings['widgetTitle'] ?? ''));

        $viewSettings = $this->normalizeCardImageSettings($this->settings);

        $defaultStationUid = (int)($this->settings['defaultStation'] ?? 0);
        $stations = $this->stationRepository->findPrimaryBrigadeStations();
        $activeStationUid = $this->resolveStation($stations, $station, $defaultStationUid);
        $activeStationName = '';
        if ($activeStationUid > 0) {
            $activeStation = $this->stationRepository->findByUid($activeStationUid);
            if ($activeStation) {
                $activeStationName = $activeStation->getName();
            }
        }

        $availableYears = $enableYearFilter
            ? $this->eventRepository->getAvailableYears($activeStationUid)
            : [];

        if ($activeStationUid > 0) {
            if ($enableSearch && $searchWord !== '') {
                $events = $this->eventRepository->searchByStation(
                    $activeStationUid,
                    $searchWord,
                    $dateFrom,
                    $dateTo,
                    $maxCount,
                    $cards
                );
            } else {
                $events = $this->eventRepository->findFilteredByStation(
                    $activeStationUid,
                    $dateFrom,
                    $dateTo,
                    $maxCount,
                    $cards
                );
            }
        } else {
            if ($enableSearch && $searchWord !== '') {
                $events = $this->eventRepository->search($searchWord, $dateFrom, $dateTo, $maxCount, $cards);
            } else {
                $events = $this->eventRepository->findFiltered($dateFrom, $dateTo, $maxCount, $cards);
            }
        }

        $eventItems = $cards ? [] : $this->numbers->items($events, $activeStationUid);
        $hasSearchQuery = $enableSearch && ($submittedSearchWord !== '' || $hasExplicitDateFilter);
        $searchResultContext = '';
        if ($submittedSearchWord !== '') {
            $searchResultContext = 'für „' . $submittedSearchWord . '“';
        } elseif ($hasExplicitDateFilter) {
            $from = $dateFromDt instanceof \DateTimeInterface ? $dateFromDt->format('d.m.Y') : '';
            $to = $dateToDt instanceof \DateTimeInterface ? $dateToDt->format('d.m.Y') : '';
            $searchResultContext = $from !== '' && $to !== ''
                ? 'für den Zeitraum ' . $from . ' bis ' . $to
                : ($from !== '' ? 'ab ' . $from : 'bis ' . $to);
        }
        // Gruppierung nach Jahr wenn "Alle Jahre" angezeigt werden (unabhängig von enableYearFilter)
        $eventItemsByYear = ($selectedYear === 0)
            ? $this->groupEventItemsByYear($eventItems)
            : [];

        $statistics = [];
        if ($showStatistics && in_array($templateVariant, ['bootstrap', 'foundation'], true)) {
            $statistics = $this->eventRepository->getYearlyStatistics($activeStationUid, $selectedYear > 0 ? 0 : $statisticsYears, $showLongestOperation, $showShortestOperation);
            // Wenn ein konkretes Jahr ausgewählt ist, nur dieses Jahr in der Statistik anzeigen
            if ($selectedYear > 0 && !empty($statistics)) {
                $statistics = array_intersect_key($statistics, [$selectedYear => null]);
            }
            if (!empty($statistics)) {
                $this->registerStatisticsAssets($statistics);
            }
        }

        // Jahresgruppen mit eingebetteten Statistiken für Inline-Rendering
        // Vermeidet dynamischen Array-Zugriff {statisticsByYear.{year}} in Fluid (unzuverlässig)
        $yearGroupsWithStats = [];
        foreach ($eventItemsByYear as $year => $yearItems) {
            $yearGroupsWithStats[$year] = [
                'events'     => $yearItems,
                'statistics' => isset($statistics[$year]) ? [(int)$year => $statistics[$year]] : [],
            ];
        }
        // Block-Statistik nur anzeigen wenn keine Jahresgruppen aktiv (dann erfolgt Inline-Rendering)
        $showBlockStatistics = $showStatistics && empty($eventItemsByYear);

        // Listen-Layout: "compact" (Monatsgruppen, Kategorie-Filter) oder "classic" (bisherige Zeilen).
        // Standard "compact", auch für bestehende Plugins ohne gespeicherten FlexForm-Wert.
        $listLayout = (string)($this->settings['listLayout'] ?? '') === 'classic' ? 'classic' : 'compact';
        $compactList = [];
        if ($listLayout === 'compact' && !$cards && in_array($templateVariant, ['bootstrap', 'foundation'], true)) {
            $compactList = GeneralUtility::makeInstance(CompactListBuilder::class)
                ->build($eventItems, $statistics, $eventItemsByYear !== []);
        }

        $statisticsTitle = 'Einsatzstatistik';
        if ($selectedYear > 0) {
            $statisticsTitle .= ' ' . $selectedYear;
        }

        $this->view->assignMultiple([
            'events' => $events,
            'statisticsTitle' => $statisticsTitle,
            'listLayout' => $listLayout,
            'compactList' => $compactList,
            'eventItems' => $eventItems,
            'eventItemsByYear' => $eventItemsByYear,
            'stations' => $stations,
            'searchWord' => $submittedSearchWord,
            'searchDateRange' => $searchDateRange,
            'hasSearchQuery' => $hasSearchQuery,
            'searchResultCount' => $cards ? count($events) : count($eventItems),
            'searchResultContext' => $searchResultContext,
            'enableSearch' => $enableSearch,
            'maxCount' => $maxCount,
            'dateFrom' => $dateFromDt,
            'dateTo'   => $dateToDt,
            'dateFromStr'         => $dateFromStr,
            'dateToStr'           => $dateToStr,
            'enableDateFilter'    => $enableDateFilter,
            'templateVariant' => $templateVariant,
            'detailPageUid' => $detailPageUid,
            'defaultStationUid'   => $defaultStationUid,
            'activeStationUid'    => $activeStationUid,
            'settings'            => $viewSettings,
            'statistics'          => $statistics,
            'yearGroupsWithStats' => $yearGroupsWithStats,
            'showStatistics'      => $showStatistics,
            'showBlockStatistics' => $showBlockStatistics,
            'statisticsPosition'  => $statisticsPosition,
            'widgetTitle'         => $widgetTitle,
            'listPageUid'         => $listPageUid,
            'enableYearFilter'    => $enableYearFilter,
            'availableYears'      => $availableYears,
            'selectedYear'        => $selectedYear,
            'showStationFilter'   => $showStationFilter,
            'activeStationName'   => $activeStationName,
            'showMapView'         => $showMapView,
            'mapPosition'         => $mapPosition,
        ]);

        return $this->htmlResponse();
    }

    private function registerMap(): void
    {
        $assets = GeneralUtility::makeInstance(AssetCollector::class);
        $assets->addStyleSheet('rr-leaflet', 'EXT:rescue_reports/Resources/Public/Vendor/leaflet/leaflet.css');
        $assets->addJavaScript('rr-leaflet', 'EXT:rescue_reports/Resources/Public/Vendor/leaflet/leaflet.js');
        $assets->addJavaScript('rr-map', 'EXT:rescue_reports/Resources/Public/Js/map.js');
    }

    private function resolveStation(iterable $stations, ?string $value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $uid = $this->normalizeRecordUid($value);
        if ($uid === 0) {
            return 0;
        }
        foreach ($stations as $station) {
            if ($uid === (int)$station->getUid()) {
                return $uid;
            }
        }
        return $default;
    }

    /**
     * RSS 2.0-Feed der neuesten Einsätze, optional gefiltert nach Ortsfeuerwehr
     */
    public function rssAction(): ResponseInterface
    {
        $stationUid    = (int)($this->settings['station'] ?? 0);
        $maxCount      = (int)($this->settings['maxCount'] ?? 20);
        $detailPageUid = $this->normalizeDetailPageUid($this->settings['detailPageUid'] ?? null);
        $feedTitle     = trim((string)($this->settings['feedTitle'] ?? ''));

        $events = $stationUid > 0
            ? $this->eventRepository->findFilteredByStation($stationUid, null, null, $maxCount, true)
            : $this->eventRepository->findFiltered(null, null, $maxCount, true);

        $stationName = '';
        if ($stationUid > 0) {
            $station = $this->stationRepository->findByUid($stationUid);
            if ($station) {
                $stationName = $station->getName();
            }
        }

        $this->view->assignMultiple([
            'events'        => $events,
            'stationName'   => $stationName,
            'feedTitle'     => $feedTitle,
            'detailPageUid' => $detailPageUid,
        ]);

        return $this->htmlResponse()
            ->withHeader('Content-Type', 'application/rss+xml; charset=utf-8');
    }

    /**
     * Jahresstatistik nach Kategorie, optional gefiltert nach Ortsfeuerwehr
     */
    public function statisticsAction(?string $station = null): ResponseInterface
    {
        $defaultStationUid = (int)($this->settings['station'] ?? 0);
        $stations = $this->stationRepository->findPrimaryBrigadeStations();
        $allowedStationUids = [];
        foreach ($stations as $stationRecord) {
            $allowedStationUids[] = (int)$stationRecord->getUid();
        }

        $stationUid = $this->resolveStation($stations, $station, $defaultStationUid);

        $statisticsYears  = (int)($this->settings['statisticsYears'] ?? 0);
        $showMonthlyChart = (bool)($this->settings['showMonthlyChart'] ?? true);
        $showStationFilter = (bool)($this->settings['showStationFilter'] ?? true);
        $showCategoryStatistics = (bool)($this->settings['showCategoryStatistics'] ?? true);
        $showLongestOperation = (bool)($this->settings['showLongestOperation'] ?? false);
        $showShortestOperation = (bool)($this->settings['showShortestOperation'] ?? false);
        $showStationYearOverview = (bool)($this->settings['showStationYearOverview'] ?? false);
        $needsYearlyStatistics = $showCategoryStatistics || $showLongestOperation || $showShortestOperation;
        $statistics = $needsYearlyStatistics
            ? $this->eventRepository->getYearlyStatistics(
                $stationUid,
                $statisticsYears,
                $showLongestOperation,
                $showShortestOperation
            )
            : [];
        $monthlyStatistics = $showMonthlyChart
            ? $this->eventRepository->getMonthlyStatistics($stationUid, $statisticsYears)
            : [];

        $stationName = '';
        if ($stationUid > 0) {
            $station = $this->stationRepository->findByUid($stationUid);
            if ($station) {
                $stationName = $station->getName();
            }
        }
        $statisticsTitleYear = count($statistics) === 1 ? (string)array_key_first($statistics) : '';

        if (!empty($statistics) || $showStationYearOverview || $showMonthlyChart) {
            $this->registerStatisticsAssets($statistics);
        }

        $stationYearOverview = [];
        if ($showStationYearOverview) {
            $stationYearOverview = $this->eventRepository->getStationYearOverview(
                $allowedStationUids,
                (int)date('Y')
            );
            $stationYearOverview['rows'] = [];
            foreach ($stations as $stationRecord) {
                $stationRecordUid = (int)$stationRecord->getUid();
                $stationData = $stationYearOverview['stations'][$stationRecordUid] ?? [
                    'count' => 0,
                    'duration' => '—',
                ];
                $stationYearOverview['rows'][] = [
                    'name' => $stationRecord->getName(),
                    'count' => $stationData['count'],
                    'duration' => $stationData['duration'],
                ];
            }
        }

        $this->view->assignMultiple([
            'statistics'        => $statistics,
            'monthlyStatistics' => $monthlyStatistics,
            'showMonthlyChart'  => $showMonthlyChart,
            'showCategoryStatistics' => $showCategoryStatistics,
            'showStationYearOverview' => $showStationYearOverview,
            'stationYearOverview' => $stationYearOverview,
            'stationName'       => $stationName,
            'statisticsTitleYear' => $statisticsTitleYear,
            'stationUid'        => $stationUid,
            'activeStationUid'  => $stationUid,
            'stations'          => $stations,
            'showStationFilter' => $showStationFilter,
        ]);

        return $this->htmlResponse();
    }

    /**
     * Detailansicht eines einzelnen Einsatzes
     */
    public function showAction(Event $event, ?string $station = null): ResponseInterface
    {
        $event = $this->eventRepository->findByUid($event->getUid());
        if (!$event instanceof Event || $event->isDisableDetail()) {
            throw new \TYPO3\CMS\Core\Http\PropagateResponseException(new HtmlResponse('', 404), 1798301001);
        }
        $pageTitle = trim((string)$event->getTitle());
        if ($event->getStart() instanceof \DateTimeInterface) {
            $pageTitle .= ' – ' . $event->getStart()->format('d.m.Y');
        }
        GeneralUtility::makeInstance(EventPageTitleProvider::class)
            ->setTitle($pageTitle);
        $groupedVehicleData = VehicleGroupingService::group($event);
        $templateVariant = $this->normalizeTemplateVariant(
            (string)($this->settings['templateVariant'] ?? 'bootstrap'),
            true
        );

        $defaultStationUid = (int)($this->settings['defaultStation'] ?? 0);
        $selectedStationUid = $this->normalizeRecordUid($station);
        $activeStationUid = $station === null || $station === '' ? $defaultStationUid : $selectedStationUid;

        $item = $this->numbers->items([$event], $activeStationUid)[0];
        $displayNumber = $item['number'];
        $displayPlainNumber = $item['plainNumber'];
        $displayStationName = $item['stationName'];

        if ($event->hasCoordinates() && $templateVariant === 'bootstrap') {
            $this->registerMap();
        }
        $assetCollector = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Page\AssetCollector::class);
        if ($event->getImages()->count() > 0) {
            $assetCollector->addJavaScript('rescue-event-show', 'EXT:rescue_reports/Resources/Public/Js/event-show.js', [], ['priority' => false]);
            $assetCollector->addStyleSheet(
                'glightbox-css',
                'EXT:rescue_reports/Resources/Public/Vendor/glightbox/glightbox.min.css'
            );
            $assetCollector->addJavaScript(
                'glightbox',
                'EXT:rescue_reports/Resources/Public/Vendor/glightbox/glightbox.min.js'
            );
        }
        $canonicalUrl = $this->uriBuilder
            ->reset()
            ->setCreateAbsoluteUri(true)
            ->uriFor('show', ['event' => $event], 'Event');
        \Nkfire\RescueReports\Service\EventMetadataService::register($event, $canonicalUrl);

        $this->view->assignMultiple([
            'event' => $event,
            'groupedVehicleData' => $groupedVehicleData,
            'detailPageUid' => $this->normalizeDetailPageUid($this->settings['detailPageUid'] ?? null),
            'defaultStationUid' => $defaultStationUid,
            'activeStationUid' => $activeStationUid,
            'displayNumber' => $displayNumber,
            'displayPlainNumber' => $displayPlainNumber,
            'displayStationName' => $displayStationName,
            'templateVariant' => $templateVariant,
            'settings' => $this->settings,
        ]);

        return $this->htmlResponse();
    }

    /**
     * Gruppiert Event-Items nach Einsatzjahr (absteigend), für die Ansicht "Alle Jahre".
     *
     * @param array<int,array<string,mixed>> $eventItems
     * @return array<string,array<int,array<string,mixed>>>
     */
    protected function groupEventItemsByYear(array $eventItems): array
    {
        $grouped = [];

        foreach ($eventItems as $item) {
            $event = $item['event'] ?? null;
            if (!$event instanceof Event) {
                continue;
            }

            $start = $event->getStart();
            $year = $start instanceof \DateTimeInterface ? $start->format('Y') : 'Unbekannt';
            $grouped[$year][] = $item;
        }

        if (isset($grouped['Unbekannt'])) {
            $unknown = $grouped['Unbekannt'];
            unset($grouped['Unbekannt']);
            $grouped['Unbekannt'] = $unknown;
        }

        return $grouped;
    }

    protected function normalizeTemplateVariant(string $variant, bool $detailView = false): string
    {
        $legacyVariants = [
            'newdesign' => 'bootstrap',
            'standard' => 'bootstrap',
            'sidebar' => 'sidebar-foundation',
            'newdesignsidebar' => 'sidebar-bootstrap',
        ];
        $variant = $legacyVariants[$variant] ?? $variant;

        if (!in_array($variant, ['bootstrap', 'foundation', 'sidebar-bootstrap', 'sidebar-foundation'], true)) {
            return 'bootstrap';
        }

        if ($detailView && in_array($variant, ['sidebar-bootstrap', 'sidebar-foundation'], true)) {
            return 'bootstrap';
        }

        return $variant;
    }

    /**
     * Adds cacheable statistics assets and category-specific CSS fallbacks.
     *
     * @param array<int, array<string, mixed>> $statistics
     */
    protected function registerStatisticsAssets(array $statistics): void
    {
        $assetCollector = GeneralUtility::makeInstance(AssetCollector::class);
        $assetCollector->addStyleSheet(
            'rescueStatistics',
            'EXT:rescue_reports/Resources/Public/Css/statistics.css'
        );
        $assetCollector->addJavaScript(
            'rescueStatisticsPieTooltip',
            'EXT:rescue_reports/Resources/Public/Js/statistics-pie-tooltip.js',
            [],
            ['defer' => true]
        );

        $seenTooltipUids = [];
        foreach ($statistics as $yearData) {
            foreach ($yearData['categories'] as $category) {
                $uid = (int)$category['uid'];
                if ($uid <= 0 || in_array($uid, $seenTooltipUids, true)) {
                    continue;
                }
                $seenTooltipUids[] = $uid;
                $assetCollector->addInlineStyleSheet(
                    'rescueStatisticsPieTooltipFallback' . $uid,
                    "html:not(.rescue-pie-tooltip--enhanced) .pie-wrap:has(.pie-slice--{$uid}:hover) .pie-tooltip--{$uid}{display:block;}"
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function normalizeCardImageSettings(array $settings): array
    {
        $mode = (string)($settings['cardImageMode'] ?? 'format');
        $settings['cardImageMode'] = in_array($mode, ['format', 'servercrop'], true)
            ? $mode
            : 'format';

        $ratio = (string)($settings['cardImageRatio'] ?? '16 / 9');
        $settings['cardImageRatio'] = in_array($ratio, ['16 / 9', '4 / 3', '1 / 1'], true)
            ? $ratio
            : '16 / 9';

        $settings['cardImageWidth'] = max(1, min(4000, (int)($settings['cardImageWidth'] ?? 800)));
        $settings['cardImageHeight'] = max(1, min(4000, (int)($settings['cardImageHeight'] ?? 500)));

        return $settings;
    }

    /**
     * Normalisiert das Seitenfeld aus der FlexForm
     */
    protected function normalizeDetailPageUid($value): ?int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if (is_string($value) && strpos($value, ',') !== false) {
            $parts = explode(',', $value);
            $value = $parts[0] ?? null;
        }

        // TYPO3 group fields may be persisted as "pages_<uid>" or as a
        // t3://page?uid=<uid> URI, depending on the core version and field.
        if (is_string($value) && strpos($value, '_') !== false) {
            $parts = explode('_', $value);
            $value = end($parts);
        }

        if (is_string($value) && preg_match('/(?:^|[?&])uid=(\d+)/', $value, $matches)) {
            $value = $matches[1];
        }

        if ($value === null || $value === '' || $value === '0' || $value === 0) {
            return null;
        }

        return (int)$value;
    }

    /**
     * Normalisiert eine Datensatz-UID aus Request/FlexForm
     */
    protected function normalizeRecordUid($value): int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if (is_string($value) && strpos($value, ',') !== false) {
            $parts = explode(',', $value);
            $value = $parts[0] ?? null;
        }

        if (is_string($value) && strpos($value, '_') !== false) {
            $parts = explode('_', $value);
            $value = end($parts);
        }

        if ($value === null || $value === '' || $value === '0' || $value === 0) {
            return 0;
        }

        return (int)$value;
    }
}
