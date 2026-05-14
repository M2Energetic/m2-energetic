<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State as AppState;
use PCODE\M2Energetic\Model\LightSQLParser;
use PCODE\M2Energetic\Model\Logger\Query as QueryLogger;
use PCODE\M2Energetic\Model\Logger\TriggerTime as TriggerTimeLogger;
use PCODE\M2Energetic\Model\QueryCollector;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
use PCODE\M2Energetic\Provider\SqlResultFromCacheProvider;

trait DependenciesTrait
{
    /**
     * @var AppState|null
     */
    private $appState = null;

    /**
     * @var ConfigProvider|null
     */
    private $energeticConfig = null;

    /**
     * @var CacheInterface|null
     */
    private $cache = null;

    /**
     * @var Registry|null
     */
    private $registry = null;

    /**
     * @var LightSQLParser|null
     */
    private $sqlParser = null;

    /**
     * @var SqlCacheIdProvider|null
     */
    private $sqlCacheIdProvider = null;

    /**
     * @var SqlResultFromCacheProvider|null
     */
    private $sqlResultFromCacheProvider = null;

    /**
     * @var QueryLogger|null
     */
    private $queryLogger = null;

    /**
     * @var TriggerTimeLogger|null
     */
    private $triggerTimeLogger = null;

    /**
     * @var QueryCollector|null
     */
    private $queryCollector = null;

    /**
     * @return AppState
     */
    private function getAppState()
    {
        if (null === $this->appState) {
            $this->appState = ObjectManager::getInstance()
                ->get(AppState::class);
        }

        return $this->appState;
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    private function getEnergeticConfig($key)
    {
        return $this->getEnergeticConfigProvider()->getConfig($key);
    }

    /**
     * @return ConfigProvider
     */
    private function getEnergeticConfigProvider()
    {
        if ($this->energeticConfig === null) {
            $this->energeticConfig = ObjectManager::getInstance()
                ->get(ConfigProvider::class);
        }

        return $this->energeticConfig;
    }

    /**
     * @return CacheInterface
     */
    private function getCache()
    {
        if (null === $this->cache) {
            $this->cache = ObjectManager::getInstance()
                ->get(CacheInterface::class);
        }

        return $this->cache;
    }

    /**
     * @return Registry
     */
    private function getEnergeticRegistry()
    {
        if (null === $this->registry) {
            $this->registry = ObjectManager::getInstance()
                ->get(Registry::class);
        }

        return $this->registry;
    }

    /**
     * @return LightSQLParser
     */
    private function getSqlParser()
    {
        if (null === $this->sqlParser) {
            $this->sqlParser = new LightSQLParser();
        }

        return $this->sqlParser;
    }

    /**
     * @return SqlCacheIdProvider
     */
    private function getSqlCacheIdProvider()
    {
        if (null === $this->sqlCacheIdProvider) {
            $this->sqlCacheIdProvider = ObjectManager::getInstance()
                ->get(SqlCacheIdProvider::class);
        }

        return $this->sqlCacheIdProvider;
    }

    /**
     * @return SqlResultFromCacheProvider
     */
    private function getSqlResultFromCacheProvider()
    {
        if (null === $this->sqlResultFromCacheProvider) {
            $this->sqlResultFromCacheProvider = ObjectManager::getInstance()
                ->get(SqlResultFromCacheProvider::class);
        }

        return $this->sqlResultFromCacheProvider;
    }

    /**
     * @return QueryLogger
     */
    private function getQueryLogger()
    {
        if (null === $this->queryLogger) {
            $this->queryLogger = ObjectManager::getInstance()
                ->get(QueryLogger::class);
        }

        return $this->queryLogger;
    }

    /**
     * @return TriggerTimeLogger
     */
    private function getTriggerTimeLogger()
    {
        if (null === $this->triggerTimeLogger) {
            $this->triggerTimeLogger = ObjectManager::getInstance()
                ->get(TriggerTimeLogger::class);
        }

        return $this->triggerTimeLogger;
    }

    /**
     * @return QueryCollector
     */
    private function getQueryCollector()
    {
        if (null === $this->queryCollector) {
            $this->queryCollector = ObjectManager::getInstance()
                ->get(QueryCollector::class);
        }

        return $this->queryCollector;
    }
}
