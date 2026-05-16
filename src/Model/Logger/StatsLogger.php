<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Provider\SqlResultFromRedisProvider;

class StatsLogger
{
    use LoggerTrait;

    const LOG_FILE_TEMPLATE = BP.'/var/energetic/%s/stats.log';

    /**
     * @return void
     */
    public function log()
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_STATS)) {
            return;
        }

        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);

        $this->updateCacheRequestRatio($stats);
        $this->updateIsSchedulerOff($stats);

        $this->createLogDirectory();

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
stats: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            var_export($stats, true)
        );

        file_put_contents(
            $this->getLogFileName(self::LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL,
            FILE_APPEND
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

    /**
     * @return void
     */
    private function createLogDirectory()
    {
        $logFileName = $this->getLogFileName(self::LOG_FILE_TEMPLATE);
        if (!file_exists(dirname($logFileName))) {
            mkdir(dirname($logFileName));
        }
    }
}
