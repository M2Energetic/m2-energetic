<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;

trait StatsTrait
{
    /**
     * @return void
     */
    protected function initializeStats()
    {
        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS) ?? [];
        $stats = array_merge(
            $stats,
            [
                StatsMetadataInterface::QUERY => 0,
                StatsMetadataInterface::QUERY_COUNT => 0,
                StatsMetadataInterface::CACHEABLE_QUERY_COUNT => 0,
                StatsMetadataInterface::ENERGETIC => 0,
                StatsMetadataInterface::ENERGETIC_COUNT => 0,
                StatsMetadataInterface::SQL_CACHE_ID => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_COUNT => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_EMPTY_COUNT => 0,
                StatsMetadataInterface::SAVE_RESULT_TO_CACHE_COUNT => 0,
                StatsMetadataInterface::TRIGGER_EXECUTE => 0,
                // StatsMetadataInterface::DEPLOYMENT_CONFIG_GET => 0, // owned by ConfigProvider
                // StatsMetadataInterface::GENERATE_CACHED_CONFIG => 0, // owned by ConfigProvider
                StatsMetadataInterface::STORE_MANAGER_GET_STORE => 0,
            ]
        );
        $this->energeticRegistry->set(
            RegistryMetadataInterface::STATS,
            $stats
        );
    }

    /**
     * @return void
     */
    private function doneStats()
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::STATS_DONE,
            true
        );
    }

    /**
     * @return bool
     */
    private function shouldDoStats()
    {
        $registryHasStats = $this->energeticRegistry->has(RegistryMetadataInterface::STATS);
        if ($registryHasStats) {
            // ensure only owned stats data keys are in the registry
            $configProviderOwnedStatsDataKeys = array_keys(ConfigProvider::OWNED_STATS_DATA);
            $statsKeys = array_keys($this->energeticRegistry->get(RegistryMetadataInterface::STATS));

            if (!array_diff($statsKeys, $configProviderOwnedStatsDataKeys)) {
                $registryHasStats = false;
            }
        }

        if ($registryHasStats
            // during collect mode we allow this disrepancy to exists,
            // because we don't log stats, but we have to collect them
            && !$this->isCollectForStats()
        ) {
            // phpcs:disable Magento2.Security.InsecureFunction.Found
            assert(
                $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_STATS),
                'Registry has stats but stats logging is disabled'
            );
            // phpcs:enable Magento2.Security.InsecureFunction.Found
        }

        return $registryHasStats
            && !$this->energeticRegistry->get(RegistryMetadataInterface::STATS_DONE);
    }

    /**
     * @return bool
     */
    private function isCollectForStats()
    {
        return $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }
}
