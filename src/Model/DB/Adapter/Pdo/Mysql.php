<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace PCODE\M2Energetic\Model\DB\Adapter\Pdo;

// use Magento\Framework\App\State as AppState;
use Magento\Framework\DB\Adapter\Pdo\Mysql as CoreMysql;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;
// use Magento\Framework\Exception\LocalizedException;
// use PCODE\M2Energetic\Api\CacheMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\ResultTypeMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
// use PCODE\M2Energetic\Model\LightSQLParser;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider as EnergeticSqlCacheIdProvider;
use PCODE\M2Energetic\Provider\SqlResultFromRedisProvider as EnergeticSqlResultFromRedisProvider;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use Zend_Db_Select;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Mysql extends CoreMysql
{
    use DeferredDependenciesTrait;
    use StatsTrait;

    // private const AREA_FRONTEND = 'frontend'; // TODO: remove

    // private const CLEAN_CACHE_BY_TAG = 0; // TODO: remove

    private const CACHED_FALSE_MARKER = '__CACHED_FALSE__';

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticSqlCacheIdProvider
     */
    private $sqlCacheIdProvider;

    /**
     * @var EnergeticSqlResultFromRedisProvider
     */
    private $sqlResultFromRedisProvider;

    /**
     * @param StringUtils $string
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     * @param SelectFactory $selectFactory
     * @param EnergeticConfigProvider $energeticConfigProvider
     * @param EnergeticRegistry $energeticRegistry
     * @param EnergeticSqlCacheIdProvider $energeticSqlCacheIdProvider
     * @param EnergeticSqlResultFromRedisProvider $energeticSqlResultFromRedisProvider
     * @param array $config
     * @param SerializerInterface|null $serializer
     */
    public function __construct(
        StringUtils $string,
        DateTime $dateTime,
        LoggerInterface $logger,
        SelectFactory $selectFactory,
        EnergeticConfigProvider $energeticConfigProvider,
        EnergeticRegistry $energeticRegistry,
        EnergeticSqlCacheIdProvider $energeticSqlCacheIdProvider,
        EnergeticSqlResultFromRedisProvider $energeticSqlResultFromRedisProvider,
        array $config = [],
        ?SerializerInterface $serializer = null
    ) {
        parent::__construct(
            $string,
            $dateTime,
            $logger,
            $selectFactory,
            $config,
            $serializer
        );
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticRegistry = $energeticRegistry;
        $this->sqlCacheIdProvider = $energeticSqlCacheIdProvider;
        $this->sqlResultFromRedisProvider = $energeticSqlResultFromRedisProvider;
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     *
     * @return mixed
     */
    public function fetchAll(
        $sql,
        $bind = [],
        $fetchMode = null
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_ALL,
            $sql,
            $bind,
            $fetchMode
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     *
     * @return mixed
     */
    public function fetchRow(
        $sql,
        $bind = [],
        $fetchMode = null
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_ROW,
            $sql,
            $bind,
            $fetchMode
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return mixed
     */
    public function fetchAssoc(
        $sql,
        $bind = []
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_ASSOC,
            $sql,
            $bind
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return mixed
     */
    public function fetchCol(
        $sql,
        $bind = []
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_COL,
            $sql,
            $bind
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return mixed
     */
    public function fetchPairs(
        $sql,
        $bind = []
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_PAIRS,
            $sql,
            $bind
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return mixed
     */
    public function fetchOne(
        $sql,
        $bind = []
    ) {
        return $this->fetchByResultType(
            ResultTypeMetadataInterface::FETCH_ONE,
            $sql,
            $bind
        );
    }

    /**
     * @param string $resultType
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param int $fetchMode
     *
     * @return mixed
     */
    private function fetchByResultType(
        $resultType,
        $sql,
        $bind = [],
        $fetchMode = null
    ) {
        if (
            (
                !$this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
                || !$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)
                || (
                    $this->energeticRegistry->get(RegistryMetadataInterface::IS_SCHEDULER_OFF)
                    && !$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES)
                )
            )
            && !$this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT)
        ) {
            return $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );
        }

        // TODO: remove me
        // try {
        //     $areaCode = $this->getAppState()->getAreaCode();
        // } catch (LocalizedException $e) {
        //     if ($e->getRawMessage() === 'Area code is not set') {
        //         $areaCode = null;
        //     } else {
        //         throw $e;
        //     }
        // }

        // if (null !== $areaCode
        //     && self::AREA_FRONTEND !== $areaCode
        // ) {
        //     return $this->fetchFromDbByResultType(
        //         $resultType,
        //         $sql,
        //         $bind,
        //         $fetchMode
        //     );
        // }

        if ($this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT)) {
            $result = $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );

            // QueryCollector is used only during collect
            // pull it from deferred dependencies
            $this->getQueryCollector()->execute(
                $sql,
                $bind,
                $fetchMode,
                $resultType,
                $result
            );

            return $result;
        }

        $shouldDoStats = $this->shouldDoStats();
        $tt = null;
        $ttWasCached = null;

        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
            if ($this->energeticRegistry->has(RegistryMetadataInterface::TRIGGER_TIME)) {
                $tt = microtime(true)
                    - $this->energeticRegistry->get(RegistryMetadataInterface::TRIGGER_TIME);
                $ttWasCached = false;
            }
        }

        $mt = null;
        if ($shouldDoStats) {
            $mt = microtime(true);
        }

        [$cacheId, $cacheIdParts] = $this->sqlCacheIdProvider->provide(
            $sql,
            $bind
        );
        $result = $this->sqlResultFromRedisProvider->provide($cacheId);
        if (false !== $result) {
            if (self::CACHED_FALSE_MARKER === $result) {
                $result = false;
            }

            if ($shouldDoStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::ENERGETIC] += microtime(true) - $mt;
                $stats[StatsMetadataInterface::ENERGETIC_COUNT] += 1;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }

            if ($this->energeticRegistry->has(RegistryMetadataInterface::SESSION_ID)) {
                if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_CACHED_QUERIES)) {
                    // QueryLogger is used only during logging
                    // pull it from deferred dependencies
                    $this->getQueryLogger()->logCachedQuery($sql, $bind);
                }
            }

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                if ($this->energeticRegistry->has(RegistryMetadataInterface::TRIGGER_TIME)) {
                    $ttWasCached = true;
                }
            }
        } else {
            $result = $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES)) {
                $isUncacheable = EnergeticSqlCacheIdProvider::UNCACHEABLE_MARKER === $cacheId;

                // QueryLogger is used only during logging
                // pull it from deferred dependencies
                $this->getQueryLogger()->logUncachedQuery(
                    $sql,
                    $bind,
                    $isUncacheable
                );
            }
        }

        if ($this->energeticRegistry->has(RegistryMetadataInterface::TRIGGER_TIME)) {
            /** @var bool $ttWasCached */
            /** @var float $tt */

            // TriggerTimeLogger is used only during logging
            // pull it from deferred dependencies
            $this->getTriggerTimeLogger()->log(
                $cacheId,
                $ttWasCached,
                $tt,
                $cacheIdParts,
                $sql
            );
        }

        return $result;
    }

    /**
     * @param string $resultType
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     *
     * @return mixed
     */
    private function fetchFromDbByResultType(
        $resultType,
        $sql,
        $bind = [],
        $fetchMode = null
    ) {
        $shouldDoStats = $this->shouldDoStats();

        if ($shouldDoStats) {
            if ($this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT)
                // during collect we do stats of sql_cache_id only from
                // the moment we have captured request attributes
                && $this->energeticRegistry->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES)
            ) {
                // this call is only for stats purposes
                $this->sqlCacheIdProvider->provide(
                    $sql,
                    $bind
                );
            }
        }

        $mt = null;
        if ($shouldDoStats) {
            $mt = microtime(true);
        }
        try {
            return parent::$resultType($sql, $bind, $fetchMode);
        } finally {
            if ($shouldDoStats) {
                if (!$this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT)
                    // during collect we count queries only from
                    // the moment we have captured request attributes
                    || $this->energeticRegistry->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES)
                ) {
                    $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                    $stats[StatsMetadataInterface::QUERY] += microtime(true) - $mt;
                    $stats[StatsMetadataInterface::QUERY_COUNT] += 1;
                    $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
                }
            }
        }
    }

    ///////////////////////////////////
    // TODO: reimplement this part
    // /**
    //  */
    // public function insertForce($table, array $bind)
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::insertForce($table, $bind);
    // }

    // /**
    //  */
    // public function insertOnDuplicate($table, array $data, array $fields = [])
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::insertOnDuplicate($table, $data, $fields);
    // }

    // /**
    //  */
    // public function insertMultiple($table, array $data)
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::insertMultiple($table, $data);
    // }

    // /**
    //  */
    // public function insertArray($table, array $columns, array $data, $strategy = 0)
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::insertArray($table, $columns, $data, $strategy);
    // }

    // /**
    //  */
    // public function insert($table, array $bind)
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::insert($table, $bind);
    // }

    // /**
    //  */
    // public function update($table, array $bind, $where = '')
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::update($table, $bind, $where);
    // }

    // /**
    //  */
    // public function delete($table, $where = '')
    // {
    //     $this->blacklistTable($table);

    //     // TODO: remove me
    //     if (self::CLEAN_CACHE_BY_TAG) {
    //         $this->getCache()->clean(
    //             // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
    //             $this->getTablesCacheTags([$table])
    //         );
    //     }

    //     return parent::delete($table, $where);
    // }

    // /**
    //  * @return CacheInterface
    //  */
    // private function getCache()
    // {
    //     if (null === $this->cache) {
    //         $this->cache = ObjectManager::getInstance()
    //             ->get(CacheInterface::class);
    //     }

    //     return $this->cache;
    // }

    // /**
    //  * @param string $sql
    //  *
    //  * @return string[]
    //  */
    // private function getSqlCacheTags($sql)
    // {
    //     return [];

    //     $tables = $this->getSqlTables($sql);

    //     return $this->getTablesCacheTags($tables);
    // }

    // /**
    //  * @param string|Zend_Db_Select $sql
    //  * @return string[]
    //  */
    // private function getSqlTables($sql)
    // {
    //     if ($sql instanceof Zend_Db_Select) {
    //         /** @var string|Zend_Db_Expr $sql */
    //         $sql = $sql->assemble();
    //         if ($sql instanceof Zend_Db_Expr) {
    //             $sql = (string) $sql;
    //         }
    //     }

    //     $sql = (string) $sql;

    //     $sqlParser = $this->getSqlParser();
    //     $sqlParser->setQuery($sql);

    //     return array_merge(
    //         $sqlParser->getAllTables(),
    //         $sqlParser->getJoinTables()
    //     );
    // }

    // /**
    //  * @param string[] $tables
    //  * @return string[]
    //  */
    // private function getTablesCacheTags($tables)
    // {
    //     $result = [];
    //     foreach ($tables as $table) {
    //         $result[] = CacheMetadataInterface::CACHE_TAG.'_'.$table;
    //     }

    //     return $result;
    // }

    // /**
    //  * @param string $table
    //  *
    //  * @return void
    //  */
    // private function blacklistTable($table)
    // {
    //     $registryKey = RegistryMetadataInterface::BLACKLISTED_TABLES;
    //     $registry = $this->getEnergeticRegistry();
    //     $data = $registry->get($registryKey) ?? [];
    //     $data[] = $table;
    //     $registry->set($registryKey, array_unique($data));
    // }

    // /**
    //  * @return LightSQLParser
    //  */
    // private function getSqlParser()
    // {
    //     if (null === $this->sqlParser) {
    //         $this->sqlParser = new LightSQLParser();
    //     }

    //     return $this->sqlParser;
    // }
}
