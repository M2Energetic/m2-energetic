<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\Logger;

use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Provider\SqlResultFromRedisProvider;
use Energetic\M2Energetic\Traits\LoggerTrait;

class StatsLogger
{
    use LoggerTrait;

    private const LOG_FILE_TEMPLATE = 'energetic/%s/stats.log';

    /**
     * @return void
     */
    public function log()
    {
        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);

        $this->updateCacheRequestRatio($stats);
        $this->updateIsSchedulerOff($stats);

        $this->createLogDirectory(self::LOG_FILE_TEMPLATE);

        $isColdRequest = $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLD_REQUEST);

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
store_id: %d
is_cold_request: %s
stats: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::STORE_ID) ?? 'null',
            $isColdRequest ? 'true' : 'false',
            var_export($stats, true)
        );

        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->appendVarFile(
            $this->getLogFileName(self::LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL
        );
    }

    /**
     * @param array $stats
     *
     * @return void
     */
    private function updateCacheRequestRatio(&$stats)
    {
        $cacheAllCacheIds = array_unique(
            $this->energeticRegistry->get(RegistryMetadataInterface::CACHE_ALL_CACHE_IDS) ?? []
        );
        $cacheAllCacheIdsCount = count($cacheAllCacheIds);
        $cacheSeenHitCacheIdsCount = count(
            array_unique(
                $this->energeticRegistry->get(RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS) ?? []
            )
        );
        $hasNoMoreDataKey = array_key_exists(
            SqlResultFromRedisProvider::NO_MORE_DATA_KEY,
            $cacheAllCacheIds
        );

        $stats[StatsMetadataInterface::CACHE_REQUEST_RATIO] = sprintf(
            'ratio: %.2f, has_no_more_data: %s, all_cache_ids_count: %d, seen_hit_cache_ids_count: %d',
            $cacheAllCacheIdsCount > 0 ? $cacheSeenHitCacheIdsCount / $cacheAllCacheIdsCount : 0,
            $hasNoMoreDataKey ? 'true' : 'false',
            $cacheAllCacheIdsCount,
            $cacheSeenHitCacheIdsCount
        );
    }

    /**
     * @param array $stats
     *
     * @return void
     */
    private function updateIsSchedulerOff(&$stats)
    {
        $stats[StatsMetadataInterface::IS_SCHEDULER_OFF] = $this->energeticRegistry->get(
            RegistryMetadataInterface::IS_SCHEDULER_OFF
        ) ? true : false;
    }
}
