<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;

trait DeferredAssertTrait
{
    use CollectTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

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
            ConfigMetadataInterface::IS_LOG_MISSED_QUERIES,
        ];
        foreach ($configKeys as $configKey) {
            if ($this->energeticConfigProvider->getConfig($configKey)) {
                return true;
            }
        }

        return false;
    }
}
