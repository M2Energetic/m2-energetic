<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Traits\StatsTrait;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SqlCacheIdProvider;
use Energetic\M2Energetic\Service\RedisDataService;

class SqlResultFromRedisProvider
{
    // used in normal flow - not deferrable

    use StatsTrait;

    public const NO_MORE_DATA_KEY = '__no_more_data__';
    private const PART_DATA_REDIS_KEY = 'part_data';
    private const PART_DATA_VERSION_REDIS_KEY = 'part_data_version';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var RedisDataService
     */
    private $redisDataService;

    /**
     * @var array|null
     */
    private $allData = null;

    /**
     * @var string|null
     */
    private $partDataVersion = null;

    /**
     * @var int
     */
    private $versionEmptyLoadCount = 0;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        RedisDataService $redisDataService
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->redisDataService = $redisDataService;
    }

    /**
     * @param string $cacheId
     *
     * @return mixed
     */
    public function provide($cacheId)
    {
        if (SqlCacheIdProvider::UNCACHEABLE_MARKER === $cacheId) {
            return false;
        }

        $shouldDoStats = $this->shouldDoStats();

        $mt = microtime(true);
        try {
            if (!$this->energeticRegistry->has(RegistryMetadataInterface::SESSION_ID)) {
                return false;
            }

            $cacheId = strtoupper($cacheId);

            // update all data by parts data from cache, if needed
            if (null === $this->allData
                || (
                    !array_key_exists(self::NO_MORE_DATA_KEY, $this->allData)
                    && !array_key_exists($cacheId, $this->allData)
                )
            ) {
                // check if part data version has changed
                // it should be faster, then directly loading part_data
                $redisPartDataVersion = $this->redisDataService->get(
                    self::PART_DATA_VERSION_REDIS_KEY
                );

                if (false === $redisPartDataVersion) {
                    $this->versionEmptyLoadCount++;
                    if ($this->versionEmptyLoadCount > $this->energeticConfigProvider->getConfig(
                        ConfigMetadataInterface::MAX_VERSION_EMPTY_LOAD_COUNT
                    )) {
                        $this->energeticRegistry->set(
                            RegistryMetadataInterface::IS_SCHEDULER_OFF,
                            true
                        );

                        return false;
                    }
                }

                if (false !== $redisPartDataVersion
                    && $redisPartDataVersion > $this->partDataVersion
                ) {
                    // load all new parts data
                    $partDataVersion = $this->partDataVersion ?? 1;
                    $partsDatas = [];
                    for ($i = $partDataVersion; $i <= $redisPartDataVersion; $i++) {
                        $key = sprintf(
                            '%s_%s',
                            self::PART_DATA_REDIS_KEY,
                            $i
                        );
                        $partData = $this->redisDataService->get($key);
                        if (false === $partData) {
                            break;
                        }

                        $partsDatas[] = $partData;
                    }

                    $this->allData = $this->allData ?? [];
                    // $key can be long numeric - do not use array_merge() here
                    foreach ($partsDatas as $partsData) {
                        foreach ($partsData as $key => $value) {
                            $this->allData[$key] = $value;
                        }
                    }

                    if ($shouldDoStats) {
                        if (false !== $this->allData) {
                            $this->energeticRegistry->set(
                                RegistryMetadataInterface::CACHE_ALL_CACHE_IDS,
                                array_flip(array_keys($this->allData))
                            );
                        }
                    }

                    $this->partDataVersion = $redisPartDataVersion;
                }
            }

            if (null !== $this->allData
                && array_key_exists($cacheId, $this->allData)
            ) {
                if ($shouldDoStats
                   || $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_MISSED_QUERIES)
                ) {
                    $cacheSeenHitCacheIds = $this->energeticRegistry->get(
                        RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS
                    ) ?? [];
                    $cacheSeenHitCacheIds[] = $cacheId;
                    $this->energeticRegistry->set(
                        RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS,
                        $cacheSeenHitCacheIds
                    );
                }

                return $this->lookupWithBlacklist($cacheId);
            }

            return false;

        } finally {
            if ($shouldDoStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE] += microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
    }

    /**
     * @return array
     */
    public function getAllData()
    {
        return $this->allData;
    }

    public function _resetState(): void
    {
        $this->allData = null;
        $this->partDataVersion = null;
        $this->versionEmptyLoadCount = 0;
    }

    /**
     * @param string $cacheId
     *
     * @return mixed|false
     */
    private function lookupWithBlacklist($cacheId)
    {
        $data = $this->allData[$cacheId];

        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_MISSED_QUERIES)) {
                return $data;
            }

            return $data['cache_value'];
        }

        $blacklistedTables = $this->energeticRegistry->get(
            RegistryMetadataInterface::BLACKLISTED_TABLES
        ) ?? [];

        if (array_intersect($data['all_tables'], $blacklistedTables)) {
            return false;
        }

        return $data['cache_value'];
    }
}
