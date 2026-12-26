<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\UserFunctions;

use PDO;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class TypeItemsProcFunc
{
    public function filterDeprecatedTypes(array &$params): void
    {
        $currentTypeUids = $this->getCurrentlySelectedTypeUids($params);
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('tx_rescuereports_domain_model_type');
        $qb->getRestrictions()->removeAll();
        $deprecated = $qb->select('uid')->from('tx_rescuereports_domain_model_type')
            ->where('deprecated = 1', 'deleted = 0')
            ->executeQuery()->fetchFirstColumn();
        $deprecated = array_fill_keys(array_map('intval', $deprecated), true);
        $filteredItems = [];
        foreach ($params['items'] as $item) {
            $uid = (int)($item['value'] ?? $item[1] ?? 0);
            if (isset($deprecated[$uid])) {
                if (!in_array($uid, $currentTypeUids, true)) {
                    continue;
                }
                $label = isset($item['label']) ? 'label' : 0;
                $item[$label] .= ' [veraltet]';
            }
            $filteredItems[] = $item;
        }
        $params['items'] = $filteredItems;
    }

    protected function getCurrentlySelectedTypeUids(array $params): array
    {
        $eventUid = (int)($params['row']['uid'] ?? 0);

        // Neuer Datensatz ohne UID
        if ($eventUid <= 0) {
            return [];
        }

        $table = ($params['field'] ?? '') === 'keyword_escalation'
            ? 'tx_rescuereports_event_keyword_escalation_mm'
            : 'tx_rescuereports_event_type_mm';
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable($table);

        $rows = $queryBuilder
            ->select('uid_foreign')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq(
                    'uid_local',
                    $queryBuilder->createNamedParameter($eventUid, PDO::PARAM_INT)
                )
            )
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map('intval', $rows ?: []);
    }
}
