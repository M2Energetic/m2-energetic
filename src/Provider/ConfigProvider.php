<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Filesystem;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Traits\CollectTrait;
use Energetic\M2Energetic\Traits\DeferredDependenciesTrait;

class ConfigProvider
{
    // used in normal flow - not deferrable

    use CollectTrait;
    use DeferredDependenciesTrait;

    // mysql
    private const MYSQL_DEFAULT_PORT = 3306;
    private const MYSQL_HOST_KEY = 'db/connection/default/host';
    private const MYSQL_USERNAME_KEY = 'db/connection/default/username';
    private const MYSQL_PASSWORD_KEY = 'db/connection/default/password';
    private const MYSQL_DBNAME_KEY = 'db/connection/default/dbname';

    // cache
    private const CACHE_BACKEND = 'cache/frontend/default/backend';
    private const CACHE_REDIS_HOST_KEY = 'cache/frontend/default/backend_options/server';
    private const CACHE_REDIS_PORT_KEY = 'cache/frontend/default/backend_options/port';
    private const CACHE_REDIS_PASSWORD_KEY = 'cache/frontend/default/backend_options/password';
    private const CACHE_REDIS_DATABASE_KEY = 'cache/frontend/default/backend_options/database';
    private const CACHE_ID_PREFIX_KEY = 'cache/frontend/default/id_prefix';

    // session
    private const PHP_SESSION_SAVE_HANDLER_KEY = 'session/save';
    private const PHP_SESSION_SAVE_PATH_KEY = 'session/save_path';
    private const SESSION_REDIS_HOST_KEY = 'session/redis/host';
    private const SESSION_REDIS_PORT_KEY = 'session/redis/port';
    private const SESSION_REDIS_PASSWORD_KEY = 'session/redis/password';
    private const SESSION_REDIS_DATABASE_KEY = 'session/redis/database';

    // misc
    private const TRIGGER_DEFAULT_HOST = '127.0.0.1';
    private const TRIGGER_DEFAULT_PORT = 9456;
    private const TCP_DEFAULT_PORT = 9456;
    private const TCP_DEFAULT_WAIT_TIME = 10;
    private const BACKTRACE_DEFAULT_DEPTH = 12;
    public const DEFAULT_SCHEDULE_TYPE = 'default';
    private const DEFAULT_MAX_VERSION_EMPTY_LOAD_COUNT = 20;

    private const URL_REQUESTER_MODES = [
        ConfigMetadataInterface::URL_REQUESTER_MODE_CURL,
        ConfigMetadataInterface::URL_REQUESTER_MODE_NATIVE,
    ];
    private const DEFAULT_URL_REQUESTER_MODE = ConfigMetadataInterface::URL_REQUESTER_MODE_CURL;

    // stats keys, that are owned by this config provider
    public const OWNED_STATS_DATA = [
        // key => initial value
        StatsMetadataInterface::DEPLOYMENT_CONFIG_GET => 0,
        StatsMetadataInterface::GENERATE_CACHED_CONFIG => 0,
    ];

    private const IS_LOADED_FOR_COLLECT = 'is_loaded_for_collect';

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var ProductMetadataInterface
     */
    private $productMetadata;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var array|null
     */
    private $cachedConfig = null;

    /**
     * @var array|null
     */
    private $cachedDeploymentData = null;

    public function __construct(
        DeploymentConfig $deploymentConfig,
        Filesystem $filesystem,
        ProductMetadataInterface $productMetadata,
        Registry $energeticRegistry
    ) {
        $this->deploymentConfig = $deploymentConfig;
        $this->filesystem = $filesystem;
        $this->productMetadata = $productMetadata;
        $this->energeticRegistry = $energeticRegistry;
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    public function getConfig($key)
    {
        if (null === $this->cachedConfig) {
            $isCollect = null;
            $mt = microtime(true);
            try {
                $isCollect = $this->isCollect();

                $this->ensureOwnedStatsData();
                $this->ensureRedis();

                $this->cachedConfig = [
                    ConfigMetadataInterface::IS_ENABLED => $this->isEnabled(),
                    ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED => $this->isTablesBlacklistEnabled(),
                    ConfigMetadataInterface::CONNECTIONS_CONFIG => $this->getConnectionsConfig(),
                    ConfigMetadataInterface::PHP_SESSION_CONFIG => $this->getPhpSessionConfig(),
                    ConfigMetadataInterface::CACHE_ID_PREFIX => $this->getCacheIdPrefix(),
                    ConfigMetadataInterface::SCHEDULE_TYPE => $this->getScheduleType(),
                    ConfigMetadataInterface::TRIGGER_HOST => $this->getTriggerHost(),
                    ConfigMetadataInterface::TRIGGER_PORT => $this->getTriggerPort(),
                    ConfigMetadataInterface::TCP_PORT => $this->getTcpPort(),
                    ConfigMetadataInterface::TCP_WAIT_TIME => $this->getTcpWaitTime(),
                    ConfigMetadataInterface::MAX_VERSION_EMPTY_LOAD_COUNT => $this->getMaxVersionEmptyLoadCount(),
                    ConfigMetadataInterface::EXCLUDE_BLOCKS => $this->getExcludeBlocks(),
                    ConfigMetadataInterface::URL_REQUESTER_MODE => $this->getUrlRequesterMode(),
                    ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES => $this->isLogUncachedQueries(),
                    ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES_ONLY_CACHEABLE => $this->isLogUncachedQueriesOnlyCacheable(),
                    ConfigMetadataInterface::IS_LOG_CACHED_QUERIES => $this->isLogCachedQueries(),
                    ConfigMetadataInterface::IS_LOG_MISSED_QUERIES => $this->isLogMissedQueries(),
                    ConfigMetadataInterface::IS_LOG_TRIGGER_TIME => $this->isLogTriggerTime(),
                    ConfigMetadataInterface::IS_LOG_STATS => $this->isLogStats(),
                    ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE => $this->isLogEnableBacktrace(),
                    ConfigMetadataInterface::LOG_BACKTRACE_DEPTH => $this->getLogBacktraceDepth(),
                    ConfigMetadataInterface::IS_LOG_PER_SESSION => $this->isLogPerSession(),
                    ConfigMetadataInterface::BACKEND_FRONT_NAME => $this->getBackendFrontName(),
                    ConfigMetadataInterface::CRYPT_KEY => $this->getCryptKey(),
                    ConfigMetadataInterface::DEBUG_WAIT_AFTER_TRIGGER => $this->getDebugWaitAfterTrigger(),
                ];

                if ($isCollect) {
                    // some config entries are only needed during collect
                    $this->reconfigureForCollect();
                }

            } finally {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG] = (
                    $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG] ?? 0
                ) + microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }

        return $this->cachedConfig[$key];
    }

    public function reconfigureForCollect()
    {
        $isCollect = null;
        $mt = microtime(true);
        try {
            $isCollect = $this->isCollect();

            if (!($this->cachedConfig[self::IS_LOADED_FOR_COLLECT] ?? false)) {
                $this->cachedConfig = array_merge(
                    $this->cachedConfig,
                    [
                        ConfigMetadataInterface::MAGENTO_METADATA => $this->getMagentoMetadata(),
                        ConfigMetadataInterface::MAGE_MODE => $this->getMageMode(),
                        ConfigMetadataInterface::CACHE_TYPES => $this->getCacheTypes(),
                        self::IS_LOADED_FOR_COLLECT => true,
                    ]
                );
            }

        } finally {
            if ($this->cachedConfig[ConfigMetadataInterface::IS_LOG_STATS]
                || $isCollect
            ) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG] = (
                    $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG] ?? 0
                ) + microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
    }

    /**
     * @return bool
     */
    public function isEnabled()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/enabled',
            true
        );
    }

    /**
     * @return bool
     */
    private function isTablesBlacklistEnabled()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/tables_blacklist_enabled',
            true
        );
    }

    /**
     * @return array
     */
    private function getConnectionsConfig()
    {
        return [
            'mysql' => $this->getMysqlConnectionConfig(),
            'redis' => $this->getRedisConnectionConfig('cache', false),
            'redis_internal' => $this->getRedisConnectionConfig('cache', true),
        ];
    }

    /**
     * @return array
     */
    private function getPhpSessionConfig()
    {
        $saveHandler = $this->getFromDeploymentData(self::PHP_SESSION_SAVE_HANDLER_KEY);

        $result = [
            'save_handler' => $saveHandler,
        ];
        if ('redis' === $saveHandler) {
            $result = array_merge(
                $result,
                $this->getRedisConnectionConfig('session', false)
            );
        } elseif ('files' === $saveHandler) {
            $savePath = $this->getFromDeploymentData(
                'energetic/session_files/save_path',
                $this->getFromDeploymentData(self::PHP_SESSION_SAVE_PATH_KEY)
            );
            if (!$savePath) {
                $savePath = $this
                    ->filesystem
                    ->getDirectoryRead(DirectoryList::SESSION)
                    ->getAbsolutePath();
            }
            $result['save_path'] = $savePath;
        } else {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('Unknown save handler: '.$saveHandler);
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        return $result;
    }

    /**
     * @return string
     */
    private function getCacheIdPrefix()
    {
        $result = $this->getFromDeploymentData(self::CACHE_ID_PREFIX_KEY);

        if (!$result) {
            // this mirrors how Magento computes default prefix
            $configDirPath = $this
                ->filesystem
                ->getDirectoryRead(DirectoryList::CONFIG)->getAbsolutePath();

            // md5() here is not for cryptographic use.
            // phpcs:disable Magento2.Security.InsecureFunction
            $result = substr(
                md5($configDirPath),
                0,
                3
            ) . '_';
            // phpcs:enable Magento2.Security.InsecureFunction
        }

        return $result;
    }

    /**
     * @return string
     */
    private function getScheduleType()
    {
        return $this->getFromDeploymentData(
            'energetic/schedule_type',
            self::DEFAULT_SCHEDULE_TYPE
        );
    }

    /**
     * @return string|null
     */
    public function getApiKey()
    {
        $value = $this->getFromDeploymentData('energetic/api_key');

        return is_string($value) && '' !== trim($value) ? $value : null;
    }

    /**
     * @return string
     */
    private function getTriggerHost()
    {
        return $this->getFromDeploymentData(
            'energetic/trigger/host',
            self::TRIGGER_DEFAULT_HOST
        );
    }

    /**
     * @return int
     */
    private function getTriggerPort()
    {
        return (int) $this->getFromDeploymentData(
            'energetic/trigger/port',
            self::TRIGGER_DEFAULT_PORT
        );
    }

    /**
     * @return int
     */
    private function getTcpPort()
    {
        return (int) $this->getFromDeploymentData(
            'energetic/tcp/port',
            self::TCP_DEFAULT_PORT
        );
    }

    /**
     * @return int
     */
    private function getTcpWaitTime()
    {
        return (int) $this->getFromDeploymentData(
            'energetic/tcp/wait_time',
            self::TCP_DEFAULT_WAIT_TIME
        );
    }

    /**
     * @return int
     */
    private function getMaxVersionEmptyLoadCount()
    {
        return (int) $this->getFromDeploymentData(
            'energetic/max_version_empty_load_count',
            self::DEFAULT_MAX_VERSION_EMPTY_LOAD_COUNT
        );
    }

    /**
     * @return string[]
     */
    private function getExcludeBlocks()
    {
        $blocks = $this->getFromDeploymentData(
            'energetic/exclude_blocks',
            []
        );

        if (!is_array($blocks)) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"energetic/exclude_blocks" must be an array');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $result = [];
        foreach ($blocks as $block) {
            if (!is_string($block)) {
                // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
                throw new \Exception('"energetic/exclude_blocks" values must be strings');
                // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            }

            $block = trim($block);
            if ('' !== $block) {
                $result[] = $block;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return string
     */
    private function getUrlRequesterMode()
    {
        $mode = $this->getFromDeploymentData(
            'energetic/url_requester_mode',
            self::DEFAULT_URL_REQUESTER_MODE
        );

        if (!in_array($mode, self::URL_REQUESTER_MODES)) {
            throw new \Exception(
                'Unknown url requester mode: ' . $mode
            );
        }

        return $mode;
    }

    /**
     * @return bool
     */
    private function isLogUncachedQueries()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/uncached_queries',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogUncachedQueriesOnlyCacheable()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/uncached_queries_only_cacheable',
            true
        );
    }

    /**
     * @return bool
     */
    private function isLogCachedQueries()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/cached_queries',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogMissedQueries()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/missed_queries',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogTriggerTime()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/trigger_time',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogStats()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/stats',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogEnableBacktrace()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/enable_backtrace',
            false
        );
    }

    /**
     * @return int
     */
    private function getLogBacktraceDepth()
    {
        return (int) $this->getFromDeploymentData(
            'energetic/log/backtrace_depth',
            self::BACKTRACE_DEFAULT_DEPTH
        );
    }

    /**
     * @return bool
     */
    private function isLogPerSession()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/log/per_session',
            false
        );
    }

    /**
     * @return string
     */
    private function getBackendFrontName()
    {
        return $this->getFromDeploymentData('backend/frontName');
    }

    /**
     * @return string
     */
    private function getCryptKey()
    {
        return $this->getFromDeploymentData('crypt/key');
    }

    /**
     * @return bool
     */
    private function getDebugWaitAfterTrigger()
    {
        return (bool) $this->getFromDeploymentData(
            'energetic/debug/wait_after_trigger',
            false
        );
    }

    /**
     * @return array
     */
    private function getMagentoMetadata()
    {
        $resutl = [
            'name' => $this->productMetadata->getName(),
            'edition' => $this->productMetadata->getEdition(),
            'version' => $this->productMetadata->getVersion(),
        ];

        // ReflectionUtil is used only during collect
        // pull it from deferred dependencies
        $reflectionUtil = $this->getReflectionUtil();
        if ($reflectionUtil->hasMethod($this->productMetadata, 'getDistributionName')) {
            $resutl['distribution'] = $this->productMetadata->getDistributionName();
        }

        return $resutl;
    }

    /**
     * @return string
     */
    private function getMageMode()
    {
        return $this->getFromDeploymentData('MAGE_MODE');
    }

    /**
     * @return array
     */
    private function getCacheTypes()
    {
        return $this->getFromDeploymentData('cache_types');
    }

    /**
     * @return array
     */
    private function getMysqlConnectionConfig()
    {
        $host = $this->getFromDeploymentData(self::MYSQL_HOST_KEY);
        if (null === $host) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_HOST_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $port = self::MYSQL_DEFAULT_PORT;
        if (strpos($host, ':') !== false) {
            [$host, $port] = explode(':', $host);
        }

        $username = $this->getFromDeploymentData(self::MYSQL_USERNAME_KEY);
        if (null === $username) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_USERNAME_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $password = $this->getFromDeploymentData(self::MYSQL_PASSWORD_KEY);
        if (null === $password) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_PASSWORD_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $dbname = $this->getFromDeploymentData(self::MYSQL_DBNAME_KEY);
        if (null === $dbname) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_DBNAME_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        return [
            'host' => $this->getFromDeploymentData(
                'energetic/mysql/host',
                $host
            ),
            'port' => $this->getFromDeploymentData(
                'energetic/mysql/port',
                $port
            ),
            'username' => $this->getFromDeploymentData(
                'energetic/mysql/username',
                $username
            ),
            'password' => $this->getFromDeploymentData(
                'energetic/mysql/password',
                $password
            ),
            'dbname' => $this->getFromDeploymentData(
                'energetic/mysql/dbname',
                $dbname
            ),
            'table_prefix' => $this->getFromDeploymentData(
                'db/table_prefix',
                ''
            ),
        ];
    }

    /**
     * @param string $type
     * @param bool $isInternal
     *
     * @return array
     */
    private function getRedisConnectionConfig($type, $isInternal)
    {
        $key = 'cache' === $type ? self::CACHE_REDIS_HOST_KEY : self::SESSION_REDIS_HOST_KEY;
        $host = $this->getFromDeploymentData($key);
        if (null === $host) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $key = 'cache' === $type ? self::CACHE_REDIS_PORT_KEY : self::SESSION_REDIS_PORT_KEY;
        $port = $this->getFromDeploymentData($key);
        if (null === $port) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $key = 'cache' === $type ? self::CACHE_REDIS_PASSWORD_KEY : self::SESSION_REDIS_PASSWORD_KEY;
        $password = $this->getFromDeploymentData($key, '');

        $key = 'cache' === $type ? self::CACHE_REDIS_DATABASE_KEY : self::SESSION_REDIS_DATABASE_KEY;
        $database = $this->getFromDeploymentData($key);
        if (null === $database) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $typePart = 'cache' === $type ? 'cache' : 'session';

        if ($isInternal) {
            return [
                'host' => $this->getFromDeploymentData(
                    'energetic/'.$typePart.'_redis/host',
                    $host
                ),
                'port' => (int) $this->getFromDeploymentData(
                    'energetic/'.$typePart.'_redis/port',
                    $port
                ),
                'password' => $password,
                'database' => (int) $database,
            ];
        }

        return [
            'host' => $this->getFromDeploymentData(
                'energetic/'.$typePart.'_redis/host',
                $host
            ),
            'port' => (int) $this->getFromDeploymentData(
                'energetic/'.$typePart.'_redis/port',
                $port
            ),
            'password' => $this->getFromDeploymentData(
                'energetic/'.$typePart.'_redis/password',
                $password
            ),
            'database' => (int) $this->getFromDeploymentData(
                'energetic/'.$typePart.'_redis/database',
                $database
            ),
        ];
    }

    /**
     * @param string $key
     * @param mixed $defaultValue
     *
     * @return mixed
     */
    private function getFromDeploymentData($key, $defaultValue = null)
    {
        if (null === $this->cachedDeploymentData) {
            $mt = microtime(true);
            try {
                $this->cachedDeploymentData = $this->deploymentConfig->get();
            } finally {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS) ?? [];
                $stats[StatsMetadataInterface::DEPLOYMENT_CONFIG_GET] = (
                    $stats[StatsMetadataInterface::DEPLOYMENT_CONFIG_GET] ?? 0
                ) + microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }

        return $this->cachedDeploymentData[$key] ?? $defaultValue;
    }

    /**
     * @return void
     */
    private function ensureOwnedStatsData()
    {
        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS) ?? [];
        foreach (self::OWNED_STATS_DATA as $key => $initialValue) {
            $stats[$key] = $initialValue;
        }
        $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
    }

    private function ensureRedis()
    {
        $cacheBackend = $this->getFromDeploymentData(self::CACHE_BACKEND);
        $allowedCacheBackends = [
            'redis', // new in Magento 2.4.9+
            'Cm_Cache_Backend_Redis',
            'Magento\Framework\Cache\Backend\Redis',
            'Magento\\Framework\\Cache\\Backend\\Redis',
        ];

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            in_array(
                $cacheBackend,
                $allowedCacheBackends,
                true
            ),
            "Non-redis cache backend ($cacheBackend) is not supported"
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }
}
