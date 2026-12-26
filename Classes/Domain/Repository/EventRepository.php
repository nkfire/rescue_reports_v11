<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Domain\Repository;

use Doctrine\DBAL\Connection;
use Nkfire\RescueReports\Service\ChartBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use Nkfire\RescueReports\Service\EventDuration;
use Nkfire\RescueReports\Service\EventNumberService;
use PDO;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\PostgreSqlPlatform;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\CMS\Extbase\Persistence\Repository;

class EventRepository extends Repository
{
    private function storageIds(): array
    {
        $ids = $this->createQuery()->getQuerySettings()->getStoragePageIds();
        return array_values(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0));
    }

    private function storageConstraint(QueryBuilder $qb): string
    {
        $ids = $this->storageIds();
        return $ids ? $qb->expr()->in('e.pid', $qb->createNamedParameter($ids, Connection::PARAM_INT_ARRAY)) : '1=1';
    }

    /**
     * Holt ein einzelnes Event inkl. Relationen
     */
    public function findByUid($uid)
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage((bool)array_filter($query->getQuerySettings()->getStoragePageIds()));
        $query->matching($query->equals('uid', (int)$uid));
        $query->setLimit(1);

        $event = $query->execute()->getFirst();

        if ($event instanceof \Nkfire\RescueReports\Domain\Model\Event) {
            $event->getStations();
            $event->getVehicles();
        }

        return $event;
    }

    /**
     * Liefert alle Events (optional: mit Relationen)
     */
    public function findAllWithRelations(): QueryResultInterface
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage((bool)array_filter($query->getQuerySettings()->getStoragePageIds()));
        $query->setOrderings($this->getDefaultOrderings());

        return $query->execute();
    }

    /**
     * Suche mit optionalen Filtern (Datum & Limit)
     */
    public function search(string $searchWord = '', $dateFrom = null, $dateTo = null, int $limit = 0, bool $excludeDisabledDetail = false): QueryResultInterface
    {
        $uids = $this->matchingIds(0, $dateFrom, $dateTo, $searchWord, $limit, $excludeDisabledDetail);

        return $this->findByUids($uids);
    }

    /**
     * Suche gefiltert nach Station
     */
    public function searchByStation(
        int $stationUid,
        string $searchWord = '',
        $dateFrom = null,
        $dateTo = null,
        int $limit = 0,
        bool $excludeDisabledDetail = false
    ): QueryResultInterface {
        $uids = $this->matchingIds($stationUid, $dateFrom, $dateTo, $searchWord, $limit, $excludeDisabledDetail);

        return $this->findByUids($uids);
    }

    /**
     * Liefert Events gefiltert nach Datum & Limit
     */
    public function findFiltered($dateFrom = null, $dateTo = null, int $limit = 0, bool $excludeDisabledDetail = false): QueryResultInterface
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage((bool)array_filter($query->getQuerySettings()->getStoragePageIds()));

        $constraints = $this->buildDateConstraints($query, $dateFrom, $dateTo);

        if ($excludeDisabledDetail) {
            $constraints[] = $query->equals('disableDetail', false);
        }

        if (!empty($constraints)) {
            $query->matching($query->logicalAnd($constraints));
        }

        if ($limit > 0) {
            $query->setLimit($limit);
        }

        $query->setOrderings($this->getDefaultOrderings());

        return $query->execute();
    }

    /**
     * Liefert Events gefiltert nach Station, Datum & Limit
     */
    public function findFilteredByStation(int $stationUid, $dateFrom = null, $dateTo = null, int $limit = 0, bool $excludeDisabledDetail = false): QueryResultInterface
    {
        $uids = $this->matchingIds($stationUid, $dateFrom, $dateTo, '', $limit, $excludeDisabledDetail);

        return $this->findByUids($uids);
    }

    /**
     * Gemeinsame Sortierung
     */
    protected function getDefaultOrderings(): array
    {
        return [
            'start' => QueryInterface::ORDER_DESCENDING,
            'number' => QueryInterface::ORDER_DESCENDING,
            'uid' => QueryInterface::ORDER_DESCENDING,
        ];
    }

    /**
     * Baut Datums-Constraints für den Einsatzbeginn auf
     *
     * dateFrom => start ab 00:00:00 dieses Tages
     * dateTo   => start bis 23:59:59 dieses Tages
     */
    protected function buildDateConstraints($query, $dateFrom = null, $dateTo = null): array
    {
        $constraints = [];

        $fromDate = $this->convertToDateTime($dateFrom);
        if ($fromDate instanceof \DateTimeInterface) {
            $fromDate = (clone $fromDate)->setTime(0, 0, 0)->format('Y-m-d H:i:s');
            $constraints[] = $query->greaterThanOrEqual('start', $fromDate);
        }

        $toDate = $this->convertToDateTime($dateTo);
        if ($toDate instanceof \DateTimeInterface) {
            $toDate = (clone $toDate)->setTime(23, 59, 59)->format('Y-m-d H:i:s');
            $constraints[] = $query->lessThanOrEqual('start', $toDate);
        }

        return $constraints;
    }

    /**
     * Hilfsfunktion: String oder Timestamp -> DateTime
     */
    protected function convertToDateTime($value): ?\DateTime
    {
        return \Nkfire\RescueReports\Service\EventFilter::date($value);
    }

    private function matchingIds(
        int $stationUid,
        $dateFrom,
        $dateTo,
        string $searchWord,
        int $limit,
        bool $excludeDisabledDetail = false
    ): array {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');

        $queryBuilder
            ->select('e.uid', 'e.start', 'e.number')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->where($this->storageConstraint($queryBuilder), 'e.deleted = 0', 'e.hidden = 0');
        if ($stationUid > 0) {
            $queryBuilder->innerJoin('e', 'tx_rescuereports_event_station_mm', 'mm', 'mm.uid_local = e.uid')
                ->andWhere($queryBuilder->expr()->eq('mm.uid_foreign', $queryBuilder->createNamedParameter($stationUid, PDO::PARAM_INT)));
        }
        if ($excludeDisabledDetail) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq(
                    'e.disable_detail',
                    $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)
                )
            );
        }

        $fromDate = $this->convertToDateTime($dateFrom);
        if ($fromDate instanceof \DateTimeInterface) {
            $fromDate = (clone $fromDate)->setTime(0, 0, 0)->format('Y-m-d H:i:s');
            $queryBuilder->andWhere(
                $queryBuilder->expr()->gte(
                    'e.start',
                    $queryBuilder->createNamedParameter($fromDate)
                )
            );
        }

        $toDate = $this->convertToDateTime($dateTo);
        if ($toDate instanceof \DateTimeInterface) {
            $toDate = (clone $toDate)->setTime(23, 59, 59)->format('Y-m-d H:i:s');
            $queryBuilder->andWhere(
                $queryBuilder->expr()->lte(
                    'e.start',
                    $queryBuilder->createNamedParameter($toDate)
                )
            );
        }

        if (trim($searchWord) !== '') {
            $queryBuilder
                ->leftJoin('e', 'tx_rescuereports_event_type_mm', 'tm', 'tm.uid_local = e.uid')
                ->leftJoin('tm', 'tx_rescuereports_domain_model_type', 't', 'tm.uid_foreign = t.uid')
                ->leftJoin('e', 'tx_rescuereports_event_keyword_escalation_mm', 'km', 'km.uid_local = e.uid AND e.enable_keyword_escalation = 1')
                ->leftJoin('km', 'tx_rescuereports_domain_model_type', 'k', 'km.uid_foreign = k.uid');
            $like = '%' . $queryBuilder->escapeLikeWildcards($searchWord) . '%';
            $terms = [];
            foreach (['e.title', 'e.location', 'e.number', 't.title', 'k.title'] as $field) {
                $terms[] = $queryBuilder->expr()->like($field, $queryBuilder->createNamedParameter($like));
            }
            $terms[] = $queryBuilder->expr()->and(
                'e.disable_detail = 0',
                $queryBuilder->expr()->like('e.description', $queryBuilder->createNamedParameter($like))
            );
            // Match the visible running number as well as the stored report number.
            if (preg_match('/^[0-9]{1,3}$/D', $searchWord) && (int)$searchWord > 0) {
                $years = $this->getAvailableYears($stationUid);
                $matches = [];
                foreach ($this->stationNumbers($stationUid ? [$stationUid] : [], $years) as $uid => $numbers) {
                    if (in_array((int)$searchWord, $numbers, true)) {
                        $matches[] = $uid;
                    }
                }
                if ($matches) {
                    $terms[] = $queryBuilder->expr()->in('e.uid', $queryBuilder->createNamedParameter($matches, Connection::PARAM_INT_ARRAY));
                }
            }
            $queryBuilder->andWhere($queryBuilder->expr()->or(...$terms));
        }

        $queryBuilder
            ->groupBy('e.uid', 'e.start', 'e.number')
            ->orderBy('e.start', 'DESC')
            ->addOrderBy('e.number', 'DESC')
            ->addOrderBy('e.uid', 'DESC');

        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }

        $uids = $queryBuilder->executeQuery()->fetchFirstColumn();

        return array_map('intval', $uids ?: []);
    }

    /**
     * Baut aus einer UID-Liste ein Extbase-QueryResult.
     */
    protected function findByUids(array $uids): QueryResultInterface
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage((bool)array_filter($query->getQuerySettings()->getStoragePageIds()));

        if ($uids === []) {
            $query->matching($query->equals('uid', 0));
            return $query->execute();
        }

        $query->matching($query->in('uid', $uids));
        $query->setOrderings($this->getDefaultOrderings());

        return $query->execute();
    }

    private function getYearSql(string $field, AbstractPlatform $platform): string
    {
        if ($this->isSqlitePlatform($platform)) {
            return "CAST(strftime('%Y', $field) AS INTEGER)";
        }

        if ($platform instanceof PostgreSqlPlatform) {
            return "CAST(EXTRACT(YEAR FROM $field) AS INTEGER)";
        }

        if ($platform instanceof MySqlPlatform) {
            return "YEAR($field)";
        }

        throw new \LogicException('Unsupported database platform for rescue report statistics: ' . get_class($platform));
    }

    private function getMonthSql(string $field, AbstractPlatform $platform): string
    {
        if ($this->isSqlitePlatform($platform)) {
            return "CAST(strftime('%m', $field) AS INTEGER)";
        }

        if ($platform instanceof PostgreSqlPlatform) {
            return "CAST(EXTRACT(MONTH FROM $field) AS INTEGER)";
        }

        if ($platform instanceof MySqlPlatform) {
            return "MONTH($field)";
        }

        throw new \LogicException('Unsupported database platform for rescue report statistics: ' . get_class($platform));
    }

    private function isSqlitePlatform(AbstractPlatform $platform): bool
    {
        return $platform instanceof \Doctrine\DBAL\Platforms\SqlitePlatform;
    }

    public function stationNumbers(array $stations, array $years): array
    {
        if (!$years) {
            return [];
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');
        $qb->select('e.uid', 'e.start', 'mm.uid_foreign AS station_uid')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->innerJoin('e', 'tx_rescuereports_event_station_mm', 'mm', 'mm.uid_local = e.uid')
            ->where(
                $this->storageConstraint($qb),
                'e.deleted = 0',
                'e.hidden = 0',
                $stations ? $qb->expr()->in('mm.uid_foreign', $qb->createNamedParameter($stations, Connection::PARAM_INT_ARRAY)) : '1=1',
                $qb->expr()->gte('e.start', $qb->createNamedParameter(min($years) . '-01-01 00:00:00')),
                $qb->expr()->lt('e.start', $qb->createNamedParameter((max($years) + 1) . '-01-01 00:00:00'))
            )
            ->orderBy('e.start', 'ASC')->addOrderBy('e.uid', 'ASC');
        return EventNumberService::index($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * Zählt die Einsätze einer Station innerhalb eines Jahres bis zum aktuellen Einsatzzeitpunkt.
     * Bei gleichem Startzeitpunkt entscheidet die UID.
     */
    public function countByStationAndYearUntil(\DateTime $date, int $stationUid, int $currentEventUid = 0): int
    {
        if ($stationUid <= 0) {
            return 0;
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');

        $yearStart = new \DateTime($date->format('Y-01-01 00:00:00'));

        $count = $queryBuilder
            ->count('e.uid')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->innerJoin(
                'e',
                'tx_rescuereports_event_station_mm',
                'mm',
                $queryBuilder->expr()->eq(
                    'mm.uid_local',
                    $queryBuilder->quoteIdentifier('e.uid')
                )
            )
            ->where(
                $this->storageConstraint($queryBuilder),
                $queryBuilder->expr()->eq(
                    'e.deleted',
                    $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)
                ),
                $queryBuilder->expr()->eq(
                    'e.hidden',
                    $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)
                ),
                $queryBuilder->expr()->eq(
                    'mm.uid_foreign',
                    $queryBuilder->createNamedParameter($stationUid, PDO::PARAM_INT)
                ),
                $queryBuilder->expr()->gte(
                    'e.start',
                    $queryBuilder->createNamedParameter($yearStart->format('Y-m-d H:i:s'))
                ),
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->lt(
                        'e.start',
                        $queryBuilder->createNamedParameter($date->format('Y-m-d H:i:s'))
                    ),
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->eq(
                            'e.start',
                            $queryBuilder->createNamedParameter($date->format('Y-m-d H:i:s'))
                        ),
                        $queryBuilder->expr()->lte(
                            'e.uid',
                            $queryBuilder->createNamedParameter($currentEventUid, PDO::PARAM_INT)
                        )
                    )
                )
            )
            ->executeQuery()
            ->fetchOne();

        return (int)$count;
    }

    /**
     * Liefert Jahresstatistiken nach Kategorie.
     *
     * Optional: Filterung auf eine Ortsfeuerwehr (stationUid > 0).
     *
     * Rückgabe: [
     *   2025 => [
     *     'total' => 150,
     *     'categories' => [
     *       ['uid' => 1, 'title' => 'Brand', 'color' => '#e74c3c', 'count' => 45, 'percent' => 30.0],
     *       ...
     *     ],
     *   ],
     *   ...
     * ]
     */
    public function getYearlyStatistics(int $stationUid = 0, int $maxYears = 0, bool $includeLongestOperation = false, bool $includeShortestOperation = false): array
    {
        $rows = $this->getEffectiveStatisticsRows($stationUid, $maxYears);
        return \Nkfire\RescueReports\Service\StatisticsService::yearly($rows, $maxYears, $includeLongestOperation, $includeShortestOperation);
    }

    /**
     * Monatliche Einsatzzahlen für das Balkendiagramm (Mehrjahresvergleich).
     *
     * @return array{
     *   years:int[],
     *   monthNames:string[],
     *   monthCounts:array<int,array<int,int>>,
     *   maxCount:int,
     *   mobileRows:array<int,array{month:string,values:array<int,array{year:int,count:int,percent:float,color:string}>>>,
     *   svgBarChart:array
     * }
     */
    public function getMonthlyStatistics(int $stationUid = 0, int $maxYears = 0): array
    {
        $monthNames = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
        $yearColors = ['#3498db', '#e67e22', '#2ecc71', '#9b59b6', '#e74c3c', '#1abc9c', '#f39c12', '#34495e'];

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');

        $platform = $queryBuilder->getConnection()->getDatabasePlatform();
        $yearSql = $this->getYearSql('e.start', $platform);
        $monthSql = $this->getMonthSql('e.start', $platform);

        $queryBuilder
            ->addSelectLiteral(
                $yearSql . ' AS year',
                $monthSql . ' AS month',
                'COUNT(DISTINCT e.uid) AS cnt'
            )
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->where(
                $this->storageConstraint($queryBuilder),
                $queryBuilder->expr()->eq('e.deleted', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->eq('e.hidden', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->isNotNull('e.start')
            );

        if ($stationUid > 0) {
            $queryBuilder
                ->innerJoin('e', 'tx_rescuereports_event_station_mm', 'smm', 'e.uid = smm.uid_local')
                ->andWhere(
                    $queryBuilder->expr()->eq('smm.uid_foreign', $queryBuilder->createNamedParameter($stationUid, PDO::PARAM_INT))
                );
        }

        $rows = $queryBuilder
            // QueryBuilder quotes order/group arguments as identifiers. Use the
            // select aliases instead of the SQL functions (YEAR/EXTRACT/etc.).
            ->groupBy('year', 'month')
            ->orderBy('year', 'DESC')
            ->addOrderBy('month', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        $raw = [];
        foreach ($rows as $row) {
            $year = (int)$row['year'];
            $month = (int)$row['month'];
            if (!isset($raw[$year])) {
                $raw[$year] = [];
            }
            $raw[$year][$month] = (int)$row['cnt'];
        }

        if ($maxYears > 0) {
            $raw = array_slice($raw, 0, $maxYears, true);
        }

        $years = array_keys($raw);
        $maxCnt = 0;
        foreach ($raw as $months) {
            if ($months) {
                $maxCnt = max($maxCnt, max($months));
            }
        }

        $mobileRows = [];
        for ($m = 1; $m <= 12; $m++) {
            $values = [];
            foreach ($years as $yi => $year) {
                $count = (int)($raw[$year][$m] ?? 0);
                $values[] = [
                    'year' => $year,
                    'count' => $count,
                    'percent' => $maxCnt > 0 ? round($count / $maxCnt * 100, 1) : 0.0,
                    'color' => $yearColors[$yi % count($yearColors)],
                ];
            }
            $mobileRows[] = [
                'month' => $monthNames[$m - 1],
                'values' => $values,
            ];
        }

        return [
            'years' => $years,
            'monthNames' => $monthNames,
            'monthCounts' => $raw,
            'maxCount' => $maxCnt,
            'mobileRows' => $mobileRows,
            'svgBarChart' => ChartBuilder::monthly($raw, $years, $maxCnt),
        ];
    }


    /**
     * Liefert alle Jahre (absteigend), in denen Einsätze vorhanden sind.
     * Optional gefiltert nach Ortsfeuerwehr.
     *
     * @return int[]
     */
    public function getAvailableYears(int $stationUid = 0): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');

        $platform = $queryBuilder->getConnection()->getDatabasePlatform();
        $yearSql = $this->getYearSql('e.start', $platform);

        $queryBuilder
            ->addSelectLiteral($yearSql . ' AS year')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->where(
                $this->storageConstraint($queryBuilder),
                $queryBuilder->expr()->eq('e.deleted', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->eq('e.hidden', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->isNotNull('e.start')
            );

        if ($stationUid > 0) {
            $queryBuilder
                ->innerJoin('e', 'tx_rescuereports_event_station_mm', 'smm', 'e.uid = smm.uid_local')
                ->andWhere(
                    $queryBuilder->expr()->eq('smm.uid_foreign', $queryBuilder->createNamedParameter($stationUid, PDO::PARAM_INT))
                );
        }

        $rows = $queryBuilder
            ->groupBy('year')
            ->orderBy('year', 'DESC')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(static fn(array $row): int => (int)$row['year'], $rows);
    }

    /**
     * Lädt die Rohdaten für die Statistik und liefert pro Einsatz genau einen Typ-Zweig:
     * bei aktivierter Stichworterhöhung den Escalation-Typ, sonst den normalen Alarmtyp.
     */
    private function getEffectiveStatisticsRows(int $stationUid, int $maxYears): iterable
    {
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');

        $platform = $qb->getConnection()->getDatabasePlatform();
        $yearSql = $this->getYearSql('e.start', $platform);

        $qb->select(
            'e.uid',
            'e.start',
            'e.end',
            'e.title',
            'e.enable_keyword_escalation',
            'type_t.uid AS type_uid',
            'type_t.title AS type_title',
            'type_cat.uid AS type_cat_uid',
            'type_cat.title AS type_cat_title',
            'type_cat.color AS type_cat_color',
            'keyword_t.uid AS keyword_uid',
            'keyword_t.title AS keyword_title',
            'keyword_cat.uid AS keyword_cat_uid',
            'keyword_cat.title AS keyword_cat_title',
            'keyword_cat.color AS keyword_cat_color'
        )
            ->addSelectLiteral($yearSql . ' AS year')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->leftJoin('e', 'tx_rescuereports_event_type_mm', 'tmm', 'e.uid = tmm.uid_local')
            ->leftJoin('tmm', 'tx_rescuereports_domain_model_type', 'type_t', 'tmm.uid_foreign = type_t.uid')
            ->leftJoin('type_t', 'tx_rescuereports_domain_model_category', 'type_cat', 'type_t.category = type_cat.uid')
            ->leftJoin('e', 'tx_rescuereports_event_keyword_escalation_mm', 'kmm', 'e.uid = kmm.uid_local')
            ->leftJoin('kmm', 'tx_rescuereports_domain_model_type', 'keyword_t', 'kmm.uid_foreign = keyword_t.uid')
            ->leftJoin('keyword_t', 'tx_rescuereports_domain_model_category', 'keyword_cat', 'keyword_t.category = keyword_cat.uid')
            ->where(
                $this->storageConstraint($qb),
                $qb->expr()->eq('e.deleted', $qb->createNamedParameter(0, PDO::PARAM_INT)),
                $qb->expr()->eq('e.hidden', $qb->createNamedParameter(0, PDO::PARAM_INT)),
                $qb->expr()->isNotNull('e.start')
            )
            ->orderBy('year', 'DESC')
            ->addOrderBy('e.uid', 'DESC');

        $typeVisibilityConstraint = $qb->expr()->or(
            $qb->expr()->isNull('type_t.uid'),
            $qb->expr()->and(
                $qb->expr()->eq('type_t.deleted', $qb->createNamedParameter(0, PDO::PARAM_INT)),
                $qb->expr()->eq('type_t.hidden', $qb->createNamedParameter(0, PDO::PARAM_INT))
            )
        );
        $keywordVisibilityConstraint = $qb->expr()->or(
            $qb->expr()->isNull('keyword_t.uid'),
            $qb->expr()->and(
                $qb->expr()->eq('keyword_t.deleted', $qb->createNamedParameter(0, PDO::PARAM_INT)),
                $qb->expr()->eq('keyword_t.hidden', $qb->createNamedParameter(0, PDO::PARAM_INT))
            )
        );

        $qb->andWhere($typeVisibilityConstraint, $keywordVisibilityConstraint);

        if ($stationUid > 0) {
            $qb->innerJoin('e', 'tx_rescuereports_event_station_mm', 'smm', 'e.uid = smm.uid_local')
                ->andWhere(
                    $qb->expr()->eq('smm.uid_foreign', $qb->createNamedParameter($stationUid, PDO::PARAM_INT))
                );
        }

        if ($maxYears > 0) {
            // Include the previous year for comparison even if it is not shown.
            $years = array_slice($this->getAvailableYears($stationUid), 0, $maxYears + 1);
            if ($years) {
                $qb->andWhere($qb->expr()->gte('e.start', $qb->createNamedParameter(min($years) . '-01-01 00:00:00')));
            }
        }
        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param int[] $stationUids
     * @return array{year:int,stations:array<int,array{count:int,durationSeconds:int,duration:string}>,totalDurationSeconds:int,totalDuration:string}
     */
    public function getStationYearOverview(array $stationUids, int $year): array
    {
        $stationUids = array_values(array_filter(
            array_map('intval', $stationUids),
            static function (int $stationUid): bool {
                return $stationUid > 0;
            }
        ));

        $stations = [];
        foreach ($stationUids as $stationUid) {
            $stations[$stationUid] = ['count' => 0, 'durationSeconds' => 0, 'duration' => '—'];
        }

        if ($stations === [] || $year <= 0) {
            return [
                'year' => $year,
                'stations' => $stations,
                'totalDurationSeconds' => 0,
                'totalDuration' => '—',
            ];
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_event');
        $yearStart = sprintf('%d-01-01 00:00:00', $year);
        $nextYearStart = sprintf('%d-01-01 00:00:00', $year + 1);

        $queryBuilder
            ->select('e.uid AS event_uid', 'e.start', 'e.end', 'smm.uid_foreign AS station_uid')
            ->from('tx_rescuereports_domain_model_event', 'e')
            ->innerJoin('e', 'tx_rescuereports_event_station_mm', 'smm', 'e.uid = smm.uid_local')
            ->where(
                $this->storageConstraint($queryBuilder),
                $queryBuilder->expr()->eq('e.deleted', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->eq('e.hidden', $queryBuilder->createNamedParameter(0, PDO::PARAM_INT)),
                $queryBuilder->expr()->gte('e.start', $queryBuilder->createNamedParameter($yearStart)),
                $queryBuilder->expr()->lt('e.start', $queryBuilder->createNamedParameter($nextYearStart))
            );

        $stationConstraints = [];
        foreach ($stationUids as $stationUid) {
            $stationConstraints[] = $queryBuilder->expr()->eq(
                'smm.uid_foreign',
                $queryBuilder->createNamedParameter($stationUid, PDO::PARAM_INT)
            );
        }
        $queryBuilder->andWhere($queryBuilder->expr()->or(...$stationConstraints));

        $seenEvents = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $stationUid = (int)($row['station_uid'] ?? 0);
            $eventUid = (int)($row['event_uid'] ?? 0);
            if ($stationUid <= 0 || $eventUid <= 0 || !isset($stations[$stationUid]) || isset($seenEvents[$stationUid][$eventUid])) {
                continue;
            }

            $seenEvents[$stationUid][$eventUid] = true;
            $stations[$stationUid]['count']++;
            $durationSeconds = EventDuration::seconds($row['start'] ?? null, $row['end'] ?? null);
            if ($durationSeconds !== null) {
                $stations[$stationUid]['durationSeconds'] += $durationSeconds;
            }
        }

        $totalDurationSeconds = 0;
        foreach ($stations as &$station) {
            $station['duration'] = EventDuration::format($station['durationSeconds']);
            $totalDurationSeconds += $station['durationSeconds'];
        }
        unset($station);

        return [
            'year' => $year,
            'stations' => $stations,
            'totalDurationSeconds' => $totalDurationSeconds,
            'totalDuration' => EventDuration::format($totalDurationSeconds),
        ];
    }
}
