<?php

declare(strict_types=1);

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;

final class M2EnergeticContractConfigProvider extends ConfigProvider
{
    /**
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * @param string $key
     * @param bool $isForCollect
     *
     * @return mixed
     */
    public function getConfig($key, $isForCollect = false)
    {
        $config = [
            ConfigMetadataInterface::IS_ENABLED => true,
            ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED => true,
            ConfigMetadataInterface::CONNECTIONS_CONFIG => [],
            ConfigMetadataInterface::PHP_SESSION_CONFIG => [],
            ConfigMetadataInterface::CACHE_ID_PREFIX => '',
            ConfigMetadataInterface::SCHEDULE_NAME => '',
            ConfigMetadataInterface::TRIGGER_HOST => '127.0.0.1',
            ConfigMetadataInterface::TRIGGER_PORT => 9444,
            ConfigMetadataInterface::MAX_VERSION_EMPTY_LOAD_COUNT => 10,
            ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES => false,
            ConfigMetadataInterface::IS_LOG_CACHED_QUERIES => false,
            ConfigMetadataInterface::IS_LOG_TRIGGER_TIME => false,
            ConfigMetadataInterface::IS_LOG_STATS => false,
            ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE => false,
            ConfigMetadataInterface::LOG_BACKTRACE_DEPTH => 12,
            ConfigMetadataInterface::IS_LOG_PER_SESSION => false,
            ConfigMetadataInterface::BACKEND_FRONT_NAME => 'admin',
            ConfigMetadataInterface::MAGENTO_METADATA => [],
            ConfigMetadataInterface::CACHE_TYPES => [],
        ];

        return $config[$key] ?? null;
    }
}
