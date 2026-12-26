<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

use Nkfire\RescueReports\Domain\Model\Event;
use Nkfire\RescueReports\Domain\Repository\EventRepository;

final class EventNumberService
{
    private EventRepository $eventRepository;

    public function __construct(EventRepository $eventRepository)
    {
        $this->eventRepository = $eventRepository;
    }

    /** Sorted by start and UID before applying the list filter or limit. */
    public static function index(iterable $rows): array
    {
        $counters = $numbers = [];
        foreach ($rows as $row) {
            $station = (int)$row['station_uid'];
            $uid = (int)$row['uid'];
            if (isset($numbers[$uid][$station])) {
                continue;
            }
            $year = substr((string)$row['start'], 0, 4);
            $number = ($counters[$year][$station] ?? 0) + 1;
            $numbers[$uid][$station] = $counters[$year][$station] = $number;
        }
        return $numbers;
    }

    public function items(iterable $events, int $selectedStationUid): array
    {
        $records = $stations = $years = [];
        foreach ($events as $event) {
            $records[] = $event;
            if ($event->getStart()) {
                $years[(int)$event->getStart()->format('Y')] = true;
                foreach ($event->getStations() as $station) {
                    $stations[(int)$station->getUid()] = true;
                }
            }
        }
        $numbers = $stations ? $this->eventRepository->stationNumbers(array_keys($stations), array_keys($years)) : [];
        $items = [];

        foreach ($records as $event) {
            if (!$event instanceof Event) {
                continue;
            }

            $start = $event->getStart();
            $stationNumbers = [];
            $primaryNumber = '';
            $primaryPlainNumber = '';
            $primaryStationName = '';

            if ($start instanceof \DateTime) {
                foreach ($event->getStations() as $station) {
                    $stationUid = (int)$station->getUid();

                    if ($stationUid <= 0) {
                        continue;
                    }

                    $runningNumber = $numbers[$event->getUid()][$stationUid] ?? 0;

                    $plainNumber = str_pad((string)$runningNumber, 3, '0', STR_PAD_LEFT);

                    $prefix = '';
                    if (method_exists($station, 'getPrefix')) {
                        $prefix = trim((string)$station->getPrefix());
                    }

                    $formattedNumber = $prefix !== ''
                        ? $prefix . '/' . $plainNumber
                        : $plainNumber;

                    $stationNumbers[] = [
                        'station' => $station,
                        'stationUid' => $stationUid,
                        'stationName' => $station->getName(),
                        'prefix' => $prefix,
                        'runningNumber' => $runningNumber,
                        'formattedNumber' => $formattedNumber,
                        'plainNumber' => $plainNumber,
                        'year' => $start->format('Y'),
                    ];

                    if ($selectedStationUid > 0 && $stationUid === $selectedStationUid) {
                        $primaryNumber = $formattedNumber;
                        $primaryPlainNumber = $plainNumber;
                        $primaryStationName = $station->getName();
                    }

                    if ($primaryNumber === '') {
                        $primaryNumber = $formattedNumber;
                        $primaryPlainNumber = $plainNumber;
                        $primaryStationName = $station->getName();
                    }
                }
            }

            $items[] = [
                'event' => $event,
                'number' => $primaryNumber,
                'plainNumber' => $primaryPlainNumber,
                'stationName' => $primaryStationName,
                'numbers' => $stationNumbers,
            ];
        }

        return $items;
    }
}
