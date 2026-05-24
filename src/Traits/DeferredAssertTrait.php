<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;

trait DeferredAssertTrait
{
    /**
     * @return bool
     */
    private function isLogging()
    {
        $configKeys = [
            ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES,
            ConfigMetadataInterface::IS_LOG_CACHED_QUERIES,
            ConfigMetadataInterface::IS_LOG_TRIGGER_TIME,
            ConfigMetadataInterface::IS_LOG_STATS,
        ];
        foreach ($configKeys as $configKey) {
            if ($this->energeticConfigProvider->getConfig($configKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return bool
     */
    private function isCollect()
    {
        return $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }
}
