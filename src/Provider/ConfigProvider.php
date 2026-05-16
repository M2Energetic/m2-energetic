<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;

class ConfigProvider
{
    // mysql
    const MYSQL_DEFAULT_PORT = 3306;
    const MYSQL_HOST_KEY = 'db/connection/default/host';
    const MYSQL_USERNAME_KEY = 'db/connection/default/username';
    const MYSQL_PASSWORD_KEY = 'db/connection/default/password';
    const MYSQL_DBNAME_KEY = 'db/connection/default/dbname';

    // cache
    const CACHE_REDIS_HOST_KEY = 'cache/frontend/default/backend_options/server';
    const CACHE_REDIS_PORT_KEY = 'cache/frontend/default/backend_options/port';
    const CACHE_REDIS_PASSWORD_KEY = 'cache/frontend/default/backend_options/password';
    const CACHE_REDIS_DATABASE_KEY = 'cache/frontend/default/backend_options/database';
    const CACHE_ID_PREFIX_KEY = 'cache/frontend/default/id_prefix';

    // session
    const PHP_SESSION_SAVE_HANDLER_KEY = 'session/save';
    const PHP_SESSION_SAVE_PATH_KEY = 'session/save_path';
    const SESSION_REDIS_HOST_KEY = 'session/redis/host';
    const SESSION_REDIS_PORT_KEY = 'session/redis/port';
    const SESSION_REDIS_PASSWORD_KEY = 'session/redis/password';
    const SESSION_REDIS_DATABASE_KEY = 'session/redis/database';

    // misc
    const TRIGGER_DEFAULT_HOST = '127.0.0.1';
    const TRIGGER_DEFAULT_PORT = 9444;
    const BACKTRACE_DEFAULT_DEPTH = 12;

    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var array|null
     */
    private $cacheConfig = null;

    public function __construct(
        DeploymentConfig $deploymentConfig,
        Filesystem $filesystem
    ) {
        $this->deploymentConfig = $deploymentConfig;
        $this->filesystem = $filesystem;
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    public function getConfig($key)
    {
        if (null === $this->cacheConfig) {
            $this->cacheConfig = [
                ConfigMetadataInterface::IS_ENABLED => $this->isEnabled(),
                ConfigMetadataInterface::CONNECTIONS_CONFIG => $this->getConnectionsConfig(),
                ConfigMetadataInterface::PHP_SESSION_CONFIG => $this->getPhpSessionConfig(),
                ConfigMetadataInterface::CACHE_ID_PREFIX => $this->getCacheIdPrefix(),
                ConfigMetadataInterface::SCHEDULE_PREFIX => $this->getSchedulePrefix(),
                ConfigMetadataInterface::TRIGGER_HOST => $this->getTriggerHost(),
                ConfigMetadataInterface::TRIGGER_PORT => $this->getTriggerPort(),
                ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES => $this->isLogUncachedQueries(),
                ConfigMetadataInterface::IS_LOG_CACHED_QUERIES => $this->isLogCachedQueries(),
                ConfigMetadataInterface::IS_LOG_TRIGGER_TIME => $this->isLogTriggerTime(),
                ConfigMetadataInterface::IS_LOG_STATS => $this->isLogStats(),
                ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE => $this->isLogEnableBacktrace(),
                ConfigMetadataInterface::LOG_BACKTRACE_DEPTH => $this->getLogBacktraceDepth(),
                ConfigMetadataInterface::IS_LOG_PER_SESSION => $this->isLogPerSession(),
            ];
        }

        return $this->cacheConfig[$key];
    }

    /**
     * @return bool
     */
    private function isEnabled()
    {
        return (bool) $this->deploymentConfig->get(
            'energetic/enabled',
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
            'redis' => $this->getRedisConnectionConfig('cache'),
        ];
    }

    /**
     * @return array
     */
    private function getPhpSessionConfig()
    {
        $saveHandler = $this->deploymentConfig->get(self::PHP_SESSION_SAVE_HANDLER_KEY);

        $result = [
            'save_handler' => $saveHandler,
        ];
        if ('redis' === $saveHandler) {
            $result = array_merge(
                $result,
                $this->getRedisConnectionConfig('session')
            );
        } elseif ('files' === $saveHandler) {
            $savePath = $this->deploymentConfig->get(
                'energetic/session_files/save_path',
                $this->deploymentConfig->get(self::PHP_SESSION_SAVE_PATH_KEY)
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
        $result = $this->deploymentConfig->get(self::CACHE_ID_PREFIX_KEY);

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
    private function getSchedulePrefix()
    {
        return $this->deploymentConfig->get('energetic/schedule_prefix');
    }

    /**
     * @return string
     */
    private function getTriggerHost()
    {
        return $this->deploymentConfig->get(
            'energetic/trigger/host',
            self::TRIGGER_DEFAULT_HOST
        );
    }

    /**
     * @return int
     */
    private function getTriggerPort()
    {
        return (int) $this->deploymentConfig->get(
            'energetic/trigger/port',
            self::TRIGGER_DEFAULT_PORT
        );
    }

    /**
     * @return bool
     */
    private function isLogUncachedQueries()
    {
        return $this->deploymentConfig->get(
            'energetic/log/uncached_queries',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogCachedQueries()
    {
        return $this->deploymentConfig->get(
            'energetic/log/cached_queries',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogTriggerTime()
    {
        return $this->deploymentConfig->get(
            'energetic/log/trigger_time',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogStats()
    {
        return $this->deploymentConfig->get(
            'energetic/log/stats',
            false
        );
    }

    /**
     * @return bool
     */
    private function isLogEnableBacktrace()
    {
        return $this->deploymentConfig->get(
            'energetic/log/enable_backtrace',
            false
        );
    }

    /**
     * @return int
     */
    private function getLogBacktraceDepth()
    {
        return (int) $this->deploymentConfig->get(
            'energetic/log/backtrace_depth',
            self::BACKTRACE_DEFAULT_DEPTH
        );
    }

    /**
     * @return bool
     */
    private function isLogPerSession()
    {
        return $this->deploymentConfig->get(
            'energetic/log/per_session',
            false
        );
    }

    /**
     * @return array
     */
    private function getMysqlConnectionConfig()
    {
        $host = $this->deploymentConfig->get(self::MYSQL_HOST_KEY);
        if (null === $host) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_HOST_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $port = self::MYSQL_DEFAULT_PORT;
        if (strpos($host, ':') !== false) {
            [$host, $port] = explode(':', $host);
        }

        $username = $this->deploymentConfig->get(self::MYSQL_USERNAME_KEY);
        if (null === $username) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_USERNAME_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $password = $this->deploymentConfig->get(self::MYSQL_PASSWORD_KEY);
        if (null === $password) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_PASSWORD_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $dbname = $this->deploymentConfig->get(self::MYSQL_DBNAME_KEY);
        if (null === $dbname) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.self::MYSQL_DBNAME_KEY.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        return [
            'host' => $this->deploymentConfig->get(
                'energetic/mysql/host',
                $host
            ),
            'port' => $this->deploymentConfig->get(
                'energetic/mysql/port',
                $port
            ),
            'username' => $this->deploymentConfig->get(
                'energetic/mysql/username',
                $username
            ),
            'password' => $this->deploymentConfig->get(
                'energetic/mysql/password',
                $password
            ),
            'dbname' => $this->deploymentConfig->get(
                'energetic/mysql/dbname',
                $dbname
            ),
            'table_prefix' => $this->deploymentConfig->get(
                'db/table_prefix',
                ''
            ),
        ];
    }

    /**
     * @param string $type
     *
     * @return array
     */
    private function getRedisConnectionConfig($type)
    {
        $key = 'cache' === $type ? self::CACHE_REDIS_HOST_KEY : self::SESSION_REDIS_HOST_KEY;
        $host = $this->deploymentConfig->get($key);
        if (null === $host) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $key = 'cache' === $type ? self::CACHE_REDIS_PORT_KEY : self::SESSION_REDIS_PORT_KEY;
        $port = $this->deploymentConfig->get($key);
        if (null === $port) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $key = 'cache' === $type ? self::CACHE_REDIS_PASSWORD_KEY : self::SESSION_REDIS_PASSWORD_KEY;
        $password = $this->deploymentConfig->get($key, '');

        $key = 'cache' === $type ? self::CACHE_REDIS_DATABASE_KEY : self::SESSION_REDIS_DATABASE_KEY;
        $database = $this->deploymentConfig->get($key);
        if (null === $database) {
            // phpcs:disable Magento2.Exceptions.DirectThrow.FoundDirectThrow
            throw new \Exception('"'.$key.'" is not defined in env.php');
            // phpcs:enable Magento2.Exceptions.DirectThrow.FoundDirectThrow
        }

        $typePart = 'cache' === $type ? 'cache' : 'session';

        return [
            'host' => $this->deploymentConfig->get(
                'energetic/'.$typePart.'_redis/host',
                $host
            ),
            'port' => (int) $this->deploymentConfig->get(
                'energetic/'.$typePart.'_redis/port',
                $port
            ),
            'password' => $this->deploymentConfig->get(
                'energetic/'.$typePart.'_redis/password',
                $password
            ),
            'database' => (int) $this->deploymentConfig->get(
                'energetic/'.$typePart.'_redis/database',
                $database
            ),
        ];
    }
}
