<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace PCODE\M2Energetic\Model\DB\Adapter\Pdo;

use Magento\Framework\DB\Adapter\Pdo\Mysql as CoreMysql;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\DB\SelectFactory;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\StringUtils;
// use Magento\Framework\Exception\LocalizedException; // TODO: remove
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\ResultTypeMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider as EnergeticSqlCacheIdProvider;
use PCODE\M2Energetic\Provider\SqlResultFromRedisProvider as EnergeticSqlResultFromRedisProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use Zend_Db_Select;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Mysql extends CoreMysql
{
    // used in normal flow - not deferrable

    use CollectTrait;
    use DeferredDependenciesTrait;
    use StatsTrait;

    // private const AREA_FRONTEND = 'frontend'; // TODO: remove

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
            && !$this->isCollect()
        ) {
            return $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );
        }

        // TODO: remove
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

        if ($this->isCollect()) {
            $result = $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );

            // CollectSampleProcessor is used only during collect
            // pull it from deferred dependencies
            $sampleResult = $this->getCollectSampleProcessor()->process(
                $resultType,
                $sql,
                $bind,
                $fetchMode,
                $result,
                function ($sampleSql, $sampleBind, $sampleFetchMode) {
                    return parent::fetchAll($sampleSql, $sampleBind, $sampleFetchMode);
                }
            );

            // QueryCollector is used only during collect
            // pull it from deferred dependencies
            $this->getQueryCollector()->execute(
                $sql,
                $bind,
                $fetchMode,
                $resultType,
                $sampleResult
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

                if (!isset($stats[StatsMetadataInterface::ENERGETIC])) {
                    $stats[StatsMetadataInterface::ENERGETIC] = 0;
                }
                $stats[StatsMetadataInterface::ENERGETIC] += microtime(true) - $mt;

                if (!isset($stats[StatsMetadataInterface::ENERGETIC_COUNT])) {
                    $stats[StatsMetadataInterface::ENERGETIC_COUNT] = 0;
                }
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
                $fetchMode,
                $cacheId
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
     * @param string|null $cacheId
     *
     * @return mixed
     */
    private function fetchFromDbByResultType(
        $resultType,
        $sql,
        $bind = [],
        $fetchMode = null,
        $cacheId = null
    ) {
        $shouldDoStats = $this->shouldDoStats();

        if ($shouldDoStats) {
            if ($this->isCollect()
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
                $hasRequestAttributes = $this
                    ->energeticRegistry
                    ->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES);

                if (!$this->isCollect()
                    // during collect we count queries only from
                    // the moment we have captured request attributes
                    || $hasRequestAttributes
                ) {
                    $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);

                    if (!isset($stats[StatsMetadataInterface::QUERY])) {
                        $stats[StatsMetadataInterface::QUERY] = 0;
                    }
                    $stats[StatsMetadataInterface::QUERY] += microtime(true) - $mt;

                    if (!isset($stats[StatsMetadataInterface::QUERY_COUNT])) {
                        $stats[StatsMetadataInterface::QUERY_COUNT] = 0;
                    }
                    $stats[StatsMetadataInterface::QUERY_COUNT] += 1;

                    if ($cacheId) {
                        $isCacheable = EnergeticSqlCacheIdProvider::UNCACHEABLE_MARKER !== $cacheId;
                        if ($isCacheable
                            && $hasRequestAttributes
                            && !$this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY)
                        ) {
                            if (!isset($stats[StatsMetadataInterface::CACHEABLE_QUERY_COUNT])) {
                                $stats[StatsMetadataInterface::CACHEABLE_QUERY_COUNT] = 0;
                            }
                            $stats[StatsMetadataInterface::CACHEABLE_QUERY_COUNT] += 1;
                        }
                    }

                    $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
                }
            }
        }
    }

    /**
     * @param string $table
     * @param array $bind
     *
     * @return int
     */
    public function insertForce($table, array $bind)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::insertForce($table, $bind);
    }

    /**
     * @param string $table
     * @param array $data
     * @param array $fields
     *
     * @return int
     */
    public function insertOnDuplicate($table, array $data, array $fields = [])
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::insertOnDuplicate($table, $data, $fields);
    }

    /**
     * @param string|\Zend_Db_Expr $table
     * @param array $data
     *
     * @return int
     */
    public function insertMultiple($table, array $data)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::insertMultiple($table, $data);
    }

    /**
     * @param string $table
     * @param string[] $columns
     * @param array $data
     * @param int $strategy
     *
     * @return int
     */
    public function insertArray($table, array $columns, array $data, $strategy = 0)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::insertArray($table, $columns, $data, $strategy);
    }

    /**
     * @param mixed $table
     * @param array $bind
     *
     * @return int
     */
    public function insert($table, array $bind)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::insert($table, $bind);
    }

    /**
     * @param mixed $table
     * @param array $bind
     * @param mixed $where
     *
     * @return int
     */
    public function update($table, array $bind, $where = '')
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::update($table, $bind, $where);
    }

    /**
     * @param mixed $table
     * @param mixed $where
     *
     * @return int
     */
    public function delete($table, $where = '')
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED)) {
            $this->blacklistTable($table);
        }

        return parent::delete($table, $where);
    }

    /**
     * @param mixed $table
     *
     * @return void
     */
    private function blacklistTable($table)
    {
        $registryKey = RegistryMetadataInterface::BLACKLISTED_TABLES;
        $data = $this->energeticRegistry->get($registryKey) ?? [];
        $data = array_merge($data, $this->extractTableNames($table));
        $this->energeticRegistry->set($registryKey, array_unique($data));
    }

    /**
     * @param mixed $table
     *
     * @return string[]
     */
    private function extractTableNames($table)
    {
        if (is_array($table)) {
            $result = [];
            foreach ($table as $tablePart) {
                $result = array_merge($result, $this->extractTableNames($tablePart));
            }

            return $result;
        }

        if (is_object($table) && !method_exists($table, '__toString')) {
            return [];
        }

        if (!is_scalar($table) && !is_object($table)) {
            return [];
        }

        $tableName = trim((string) $table);
        if ($tableName === '') {
            return [];
        }

        return [$tableName];
    }
}
