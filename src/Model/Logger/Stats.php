<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\SqlResultFromCacheProvider;

class Stats
{
    const LOG_FILE = BP.'/var/energetic/stats.log';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
    }

    /**
     * @return void
     */
    public function log()
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_STATS)) {
            return;
        }

        $this->computeCacheRequestRatio();

        // create log directory
        if (!file_exists(dirname(self::LOG_FILE))) {
            mkdir(dirname(self::LOG_FILE));
        }

        file_put_contents(
            self::LOG_FILE,
            'energetic_session_id: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            var_export($this->energeticRegistry->get(RegistryMetadataInterface::STATS), true).PHP_EOL.PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @return void
     */
    private function computeCacheRequestRatio()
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
            SqlResultFromCacheProvider::NO_MORE_DATA_KEY,
            $cacheAllCacheIds
        );

        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
        $stats[StatsMetadataInterface::CACHE_REQUEST_RATIO] = sprintf(
            'ratio: %.2f, has_no_more_data: %s, all_cache_ids_count: %d, seen_hit_cache_ids_count: %d',
            $cacheAllCacheIdsCount > 0 ? $cacheSeenHitCacheIdsCount / $cacheAllCacheIdsCount : 0,
            $hasNoMoreDataKey ? 'true' : 'false',
            $cacheAllCacheIdsCount,
            $cacheSeenHitCacheIdsCount
        );
        $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
    }
}
