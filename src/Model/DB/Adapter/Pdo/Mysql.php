<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace PCODE\M2Energetic\Model\DB\Adapter\Pdo;

use Magento\Framework\DB\Adapter\Pdo\Mysql as CoreMysql;
// use Magento\Framework\Exception\LocalizedException;
// use PCODE\M2Energetic\Api\CacheMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\ResultTypeMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\DependenciesTrait;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
// use Zend_Db_Expr;
use Zend_Db_Select;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Mysql extends CoreMysql
{
    use DependenciesTrait;

    const AREA_FRONTEND = 'frontend';

    const CLEAN_CACHE_BY_TAG = 0;

    const CACHED_FALSE_MARKER = '__CACHED_FALSE__';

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
        if (!$this->getEnergeticConfigProvider()->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            return $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );
        }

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

        if ($this->getEnergeticRegistry()->get(RegistryMetadataInterface::IS_COLLECT)) {
            $result = $this->fetchFromDbByResultType(
                $resultType,
                $sql,
                $bind,
                $fetchMode
            );

            $this->getQueryCollector()->execute(
                $sql,
                $bind,
                $fetchMode,
                $resultType,
                $result
            );

            return $result;
        }

        $tt = null;
        $ttWasCached = null;

        if ($this->getEnergeticConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
            if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::TRIGGER_TIME)) {
                $tt = microtime(true) - $this->getEnergeticRegistry()->get(RegistryMetadataInterface::TRIGGER_TIME);
                $ttWasCached = false;
            }
        }

        $mt = null;
        if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::STATS)) {
            $mt = microtime(true);
        }

        [$cacheId, $cacheIdParts] = $this->getSqlCacheIdProvider()->provide(
            $sql,
            $bind,
            $this->getEnergeticConfig(ConfigMetadataInterface::IS_ENABLE_FFI)
                ? SqlCacheIdProvider::MODE_ONLY_FFI
                : SqlCacheIdProvider::MODE_ONLY_PHP
        );
        $result = $this->getSqlResultFromCacheProvider()->provide($cacheId, $sql);
        if (false !== $result) {
            if (self::CACHED_FALSE_MARKER === $result) {
                $result = false;
            }

            if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::STATS)) {
                $stats = $this->getEnergeticRegistry()->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::ENERGETIC] += microtime(true) - $mt;
                $stats[StatsMetadataInterface::ENERGETIC_COUNT] += 1;
                $this->getEnergeticRegistry()->set(RegistryMetadataInterface::STATS, $stats);
            }

            if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::SESSION_ID)) {
                $this->getQueryLogger()->logCachedQuery($sql, $bind);
            }

            if ($this->getEnergeticConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::TRIGGER_TIME)) {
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

            $this->getQueryLogger()->logUncachedQuery($sql, $bind);
        }

        if ($this->getEnergeticRegistry()->has(RegistryMetadataInterface::TRIGGER_TIME)) {
            /** @var bool $ttWasCached */
            /** @var float $tt */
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
        $registryHasStats = $this->getEnergeticRegistry()->has(RegistryMetadataInterface::STATS);

        $mt = null;
        if ($registryHasStats) {
            $mt = microtime(true);
        }
        try {
            return parent::$resultType($sql, $bind, $fetchMode);
        } finally {
            if ($registryHasStats) {
                $stats = $this->getEnergeticRegistry()->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::QUERY] += microtime(true) - $mt;
                $stats[StatsMetadataInterface::QUERY_COUNT] += 1;
                $this->getEnergeticRegistry()->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
    }

    ///////////////////////////////////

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
}
