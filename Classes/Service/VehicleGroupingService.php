<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

use Nkfire\RescueReports\Domain\Model\Event;

final class VehicleGroupingService
{
    public static function group(Event $event): array
    {
        $grouped = [];
        $assigned = [];
        foreach ($event->getVehicles() as $vehicle) {
            $assigned[$vehicle->getUid()] = true;
        }

        foreach ($event->getStations() as $station) {
            $brigade = $station->getBrigade();

            $brigadeUid = $brigade ? (int)$brigade->getUid() : 0;
            $brigadeName = $brigade ? $brigade->getName() : 'Unbekannt';
            $brigadeSorting = ($brigade && method_exists($brigade, 'getSorting')) ? (int)$brigade->getSorting() : 9999;

            $stationName = $station->getName();
            $stationSorting = method_exists($station, 'getSorting') ? (int)$station->getSorting() : 9999;

            $vehicles = [];
            foreach ($station->getVehicles() as $vehicle) {
                if (isset($assigned[$vehicle->getUid()])) {
                    $vehicles[] = $vehicle;
                }
            }
            usort($vehicles, static fn($a, $b) =>
                [$a->getSorting(), $a->getUid()] <=> [$b->getSorting(), $b->getUid()]
            );

            if (!isset($grouped[$brigadeUid])) {
                $grouped[$brigadeUid] = [
                    'uid' => $brigadeUid,
                    'name' => $brigadeName,
                    'sorting' => $brigadeSorting,
                    'stations' => [],
                ];
            }

            $grouped[$brigadeUid]['stations'][] = [
                'name' => $stationName,
                'sorting' => $stationSorting,
                'vehicles' => $vehicles,
            ];
        }

        // 🔽 Brigaden sortieren
        $grouped = array_values($grouped);

        usort(
            $grouped,
            static function (array $a, array $b): int {
                $compare = $a['sorting'] <=> $b['sorting'];
                if ($compare !== 0) {
                    return $compare;
                }

                return strcmp((string)$a['name'], (string)$b['name']);
            }
        );

        // 🔽 Stationen sortieren
        foreach ($grouped as &$group) {
            if (isset($group['stations']) && is_array($group['stations'])) {
                usort(
                    $group['stations'],
                    static function (array $a, array $b): int {
                        $compare = $a['sorting'] <=> $b['sorting'];
                        if ($compare !== 0) {
                            return $compare;
                        }

                        return strcmp((string)$a['name'], (string)$b['name']);
                    }
                );
            }
        }
        unset($group);

        return $grouped;
    }
}
