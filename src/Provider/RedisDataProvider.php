<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\CacheMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;

class RedisDataProvider
{
    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var \Redis|null
     */
    private $redis = null;

    public function __construct(
        Registry $registry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @param string ...$suffixes
     *
     * @return mixed
     */
    public function provide(...$suffixes)
    {
        $key = $this->buildKey($suffixes);
        $data = $this->getRedis()->get($key);

        if ($this->energeticRegistry->has(RegistryMetadataInterface::STATS)) {
            $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
            $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_COUNT] += 1;
            if (false === $data) {
                $stats[StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_EMPTY_COUNT] += 1;
            }
            $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
        }

        if (false === $data) {
            return false;
        }

        // phpcs:disable Magento2.Security.InsecureFunction.FoundWithAlternative
        return unserialize($data);
        // phpcs:enable Magento2.Security.InsecureFunction.FoundWithAlternative
    }

    /**
     * @param array $suffixes
     *
     * @return string
     */
    private function buildKey($suffixes)
    {
        $cacheIdPrefix = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_ID_PREFIX);

        return $cacheIdPrefix . strtoupper(
            sprintf(
                '%s_%s_%s',
                CacheMetadataInterface::CACHE_TAG,
                $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID),
                implode('_', $suffixes)
            )
        );
    }

    /**
     * @return \Redis
     */
    private function getRedis()
    {
        if (null === $this->redis) {
            $connectionsConfig = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CONNECTIONS_CONFIG);

            $host = $connectionsConfig['redis']['host'];
            $port = $connectionsConfig['redis']['port'];
            $database = $connectionsConfig['redis']['database'];
            $password = $connectionsConfig['redis']['password'];

            $redis = new \Redis();
            $redis->connect($host, $port);

            if ($password) {
                $redis->auth($password);
            }

            $redis->select($database);

            $this->redis = $redis;
        }

        return $this->redis;
    }
}
