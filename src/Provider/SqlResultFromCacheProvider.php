<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\CacheInterface;
use PCODE\M2Energetic\Api\CacheMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
use Zend_Db_Select;

class SqlResultFromCacheProvider
{
    const NO_MORE_DATA_KEY = '__no_more_data__';
    const ALL_DATA_KEY_SUFFIX = '_all_data';
    const ALL_DATA_VERSION_KEY_SUFFIX = '_all_data_version';

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var array|bool|null
     */
    private $allData = null;

    /**
     * @var string|null
     */
    private $allDataVersion = null;

    public function __construct(
        CacheInterface $cache,
        Registry $registry
    ) {
        $this->cache = $cache;
        $this->energeticRegistry = $registry;
    }

    /**
     * @param string $cacheId
     * @param string|Zend_Db_Select $sql
     *
     * @return mixed
     */
    public function provide($cacheId, $sql)
    {
        if (SqlCacheIdProvider::UNCACHEABLE_MARKER === $cacheId) {
            return false;
        }

        $registryHasStats = $this->energeticRegistry->has(RegistryMetadataInterface::STATS);

        $mt = microtime(true);
        try {
            if ($this->energeticRegistry->has(RegistryMetadataInterface::SESSION_ID)) {
                $cacheId = strtoupper($cacheId);

                // re-read all data from cache if needed
                if (null === $this->allData
                    || false === $this->allData
                    || (
                        // @phpstan-ignore-next-line
                        !array_key_exists(self::NO_MORE_DATA_KEY, $this->allData)
                        // @phpstan-ignore-next-line
                        && !array_key_exists($cacheId, $this->allData)
                    )
                ) {
                    // check if all_data version has changed
                    // it should be faster, then directly loading all_data
                    $cacheKey = CacheMetadataInterface::CACHE_TAG
                        .'_'
                        .$this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
                        .self::ALL_DATA_VERSION_KEY_SUFFIX;

                    $redisAllDataVersion = $this->cache->load($cacheKey);
                    if (false !== $redisAllDataVersion
                        && $redisAllDataVersion !== $this->allDataVersion
                    ) {
                        $cacheKey = CacheMetadataInterface::CACHE_TAG
                            .'_'
                            .$this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
                            .self::ALL_DATA_KEY_SUFFIX;

                        $allData = $this->cache->load($cacheKey);

                        $wasEmptyLoad = true;
                        if (false !== $allData) {
                            // php's unserialize() was the most performant
                            // tested: json_decode(), igbinary_unserialize(), msgpack_unpack()
                            // phpcs:disable Magento2.Security.InsecureFunction.FoundWithAlternative
                            $allData = unserialize($allData);
                            // phpcs:enable Magento2.Security.InsecureFunction.FoundWithAlternative

                            $wasEmptyLoad = false;
                        }

                        $this->allData = $allData;

                        if ($registryHasStats) {
                            if (false !== $this->allData) {
                                $this->energeticRegistry->set(
                                    RegistryMetadataInterface::CACHE_ALL_CACHE_IDS,
                                    array_flip(array_keys($this->allData))
                                );
                            }

                            $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                            $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_COUNT] += 1;
                            if ($wasEmptyLoad) { // @phpstan-ignore-line
                                $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_EMPTY_COUNT] += 1;
                            }
                            $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
                        }

                        $this->allDataVersion = $redisAllDataVersion;
                    }
                }

                if (null !== $this->allData
                    && false !== $this->allData
                ) {
                    if (array_key_exists($cacheId, $this->allData)) {
                        if ($registryHasStats) {
                            $cacheSeenHitCacheIds = $this->energeticRegistry->get(
                                RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS
                            ) ?? [];
                            $cacheSeenHitCacheIds[] = $cacheId;
                            $this->energeticRegistry->set(
                                RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS,
                                $cacheSeenHitCacheIds
                            );
                        }

                        return $this->allData[$cacheId];
                    }
                }
            }

            return false;

        } finally {
            if ($registryHasStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE] += microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
    }
}
