<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Service;

use Energetic\M2Energetic\Api\CacheMetadataInterface;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Traits\StatsTrait;
use Energetic\M2Energetic\Provider\ConfigProvider;

class RedisDataService
{
    // used in normal flow - not deferrable

    use StatsTrait;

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
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @param string $keySuffix
     *
     * @return mixed
     */
    public function get($keySuffix)
    {
        $key = $this->buildKey($keySuffix);
        $data = $this->getRedis()->get($key);

        if ($this->shouldDoStats()) {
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
     * @param string $keySuffix
     * @param mixed $data
     *
     * @return void
     */
    public function set($keySuffix, $data)
    {
        $key = $this->buildKey($keySuffix);
        $this->getRedis()->set(
            $key,
            // phpcs:disable Magento2.Security.InsecureFunction.FoundWithAlternative
            serialize($data)
            // phpcs:enable Magento2.Security.InsecureFunction.FoundWithAlternative
        );

        if ($this->shouldDoStats()) {
            $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
            $stats[StatsMetadataInterface::SAVE_RESULT_TO_CACHE_COUNT] += 1;
            $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
        }
    }

    /**
     * @param string $keySuffix
     *
     * @return string
     */
    private function buildKey($keySuffix)
    {
        $cacheIdPrefix = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_ID_PREFIX);

        return $cacheIdPrefix . strtoupper(
            sprintf(
                '%s_%s_%s',
                CacheMetadataInterface::CACHE_TAG,
                $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID),
                $keySuffix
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

            $redis = new \Redis();
            $host = $connectionsConfig['redis_internal']['host'];
            $port = $connectionsConfig['redis_internal']['port'];
            $redis->connect(
                $host,
                $port
            );

            $password = $connectionsConfig['redis_internal']['password'];
            if ($password) {
                $redis->auth($password);
            }

            $redis->select($connectionsConfig['redis_internal']['database']);

            $this->redis = $redis;
        }

        return $this->redis;
    }
}
