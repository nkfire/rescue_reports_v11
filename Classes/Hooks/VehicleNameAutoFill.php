<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Hooks;

use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Database\ConnectionPool;

class VehicleNameAutoFill
{
    /**
     * Hook called after database operations
     * Auto-fills the vehicle name field when a car type is selected
     */
    public function processDatamap_afterDatabaseOperations(
        string $status,
        string $table,
        $id,
        array &$fieldArray,
        DataHandler $pObj
    ): void {
        // Only handle vehicle records
        if ($table !== 'tx_rescuereports_domain_model_vehicle') {
            return;
        }

        $carUid = (int)($fieldArray['car'] ?? 0);
        $realUid = (int)($status === 'new' ? ($pObj->substNEWwithIDs[$id] ?? 0) : $id);
        if ($realUid <= 0 || trim((string)($fieldArray['name'] ?? '')) !== '') {
            return;
        }
        if ($carUid <= 0) {
            return;
        }

        // Get car name from car record
        $carConnection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_rescuereports_domain_model_car');

        $carRow = $carConnection->select(
            ['name'],
            'tx_rescuereports_domain_model_car',
            ['uid' => $carUid]
        )->fetchAssociative();

        if (!$carRow || empty($carRow['name'])) {
            return;
        }

        // Update vehicle name and timestamp
        $vehicleConnection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_rescuereports_domain_model_vehicle');

        $vehicleConnection->update(
            'tx_rescuereports_domain_model_vehicle',
            [
                'name' => $carRow['name'],
                'tstamp' => time(),
            ],
            ['uid' => $realUid, 'name' => '']
        );
    }
}
