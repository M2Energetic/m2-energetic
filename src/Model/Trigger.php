<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Model\StoreResolver;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Logger\QueryLogger;
use PCODE\M2Energetic\Model\Logger\TriggerTimeLogger;
use PCODE\M2Energetic\Model\Util;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\IsColdRequestProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider;
use Psr\Log\LoggerInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Trigger
{
    /**
     * @var DeploymentConfig
     */
    private $deploymentConfig;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var StoreResolver
     */
    private $storeResolver;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var SessionIdProvider
     */
    private $sessionIdProvider;

    /**
     * @var IsColdRequestProvider
     */
    private $isColdRequestProvider;

    /**
     * @var Util
     */
    private $energeticUtil;

    /**
     * @var QueryLogger
     */
    private $queryLogger;

    /**
     * @var TriggerTimeLogger
     */
    private $triggerTimeLogger;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        DeploymentConfig $deploymentConfig,
        RequestInterface $request,
        StoreResolver $storeResolver,
        ResourceConnection $resourceConnection,
        RemoteAddress $remoteAddress,
        Registry $registry,
        ConfigProvider $configProvider,
        SessionIdProvider $sessionIdProvider,
        IsColdRequestProvider $isColdRequestProvider,
        Util $energeticUtil,
        QueryLogger $queryLogger,
        TriggerTimeLogger $triggerTimeLogger,
        LoggerInterface $logger
    ) {
        $this->deploymentConfig = $deploymentConfig;
        $this->request = $request;
        $this->storeResolver = $storeResolver;
        $this->resourceConnection = $resourceConnection;
        $this->remoteAddress = $remoteAddress;
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->sessionIdProvider = $sessionIdProvider;
        $this->isColdRequestProvider = $isColdRequestProvider;
        $this->energeticUtil = $energeticUtil;
        $this->queryLogger = $queryLogger;
        $this->triggerTimeLogger = $triggerTimeLogger;
        $this->logger = $logger;
    }

    /**
     * @return void
     */
    public function execute()
    {
        // sleep(1); return;

        // 2ms
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)
            || $this->isCollect()
        ) {
            return;
        }

        // 1ms
        $uri = $this->getUri();
        if (!$uri) {
            return;
        }

        // 1ms
        if ($this->isBackendRequest($uri)) {
            return;
        }

        // 0ms
        $this->initializeStats();

        $mt = microtime(true);
        try {
            // remove any params from uri
            $uri = explode('?', $uri)[0];

            $storeId = (int) $this->storeResolver->getCurrentStoreId();

            $productId = $this->getProductId($storeId, $uri);
            if (!$productId) {
                return;
            }
            if (!$this->validateProductId($productId)) {
                return;
            }

            // clear log files
            $this->queryLogger->clearLogs();
            $this->triggerTimeLogger->clearLogs();

            // TODO: duplicate and use in scheduler, remove from here
            $isColdRequest = $this->isColdRequestProvider->provide($productId);

            // TODO: cache energeticConfigProvider->getConfig() in redis?
            // these take 76ms on older versions of \Magento\Framework\App\DeploymentConfig
            $connectionsConfig = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CONNECTIONS_CONFIG);
            $mysqlConnectionConfig = $connectionsConfig['mysql'];
            $redisConnectionConfig = $connectionsConfig['redis'];

            $phpSessionConfig = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::PHP_SESSION_CONFIG);
            $saveHandler = $phpSessionConfig['save_handler'];
            $phpSessionPayloadConfig = [
                'save_handler' => $saveHandler,
            ];
            if ('redis' === $saveHandler) {
                $phpSessionPayloadConfig = array_merge(
                    $phpSessionPayloadConfig,
                    [
                        'addr' => sprintf(
                            '%s:%s',
                            $phpSessionConfig['host'],
                            $phpSessionConfig['port']
                        ),
                        'password' => $phpSessionConfig['password'],
                        'database' => $phpSessionConfig['database'],
                    ]
                );
            } else {
                $phpSessionPayloadConfig['save_path'] = $phpSessionConfig['save_path'];
            }

            $energeticSessionId = $this->generateSessionId(
                $storeId,
                $productId,
                $uri
            );

            // 0.3ms
            $payload = [
                'session_id' => $energeticSessionId,
                'schedule' => $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::SCHEDULE_PREFIX)
                .($isColdRequest ? '_cold' : ''),
                'mysql_connection' => sprintf(
                    '%s:%s@tcp(%s:%s)/%s',
                    $mysqlConnectionConfig['username'],
                    $mysqlConnectionConfig['password'],
                    $mysqlConnectionConfig['host'],
                    $mysqlConnectionConfig['port'],
                    $mysqlConnectionConfig['dbname']
                ),
                'table_prefix' => $mysqlConnectionConfig['table_prefix'],
                'redis_connection' => [
                    'addr' => sprintf(
                        '%s:%s',
                        $redisConnectionConfig['host'],
                        $redisConnectionConfig['port']
                    ),
                    'password' => $redisConnectionConfig['password'],
                    'database' => $redisConnectionConfig['database'],
                    'prefix' => $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_ID_PREFIX),
                ],
                'php_session_config' => $phpSessionPayloadConfig,
                'cookie_header' => (string) $this->request->getServerValue('HTTP_COOKIE', ''),
                'product_id' => $productId,
                'store_id' => $storeId,

                // overrides
                'any.date.current' => date('Y-m-d'),
                'any.ip.client' => $this->remoteAddress->getRemoteAddress(),
            ];

            $this->sendPayload($payload);

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                $this->energeticRegistry->set(
                    RegistryMetadataInterface::TRIGGER_TIME,
                    microtime(true)
                );
            }
        } finally {
            $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
            $stats[StatsMetadataInterface::TRIGGER_PREPARE] += microtime(true) - $mt;
            $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
        }
    }

    /**
     * @return bool
     */
    private function isCollect()
    {
        return (bool) $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }

    /**
     * @return string|null
     */
    private function getUri()
    {
        $uri = $this->request->getServerValue('REQUEST_URI');
        if (!$uri) {
            return null;
        }

        if ('/' === substr($uri, 0, 1)) {
            $uri = substr($uri, 1);
        }

        return $uri;
    }

    /**
     * @param string $uri
     *
     * @return bool
     */
    private function isBackendRequest($uri)
    {
        $backendFrontName = $this->deploymentConfig->get('backend/frontName');
        if ($backendFrontName.'/' === substr($uri, 0, strlen($backendFrontName) + 1)) {
            return true;
        }

        return false;
    }

    /**
     * @param int $storeId
     * @param string $uri
     *
     * @return int|null
     */
    private function getProductId($storeId, $uri)
    {
        // if $uri contains /catalog/product/view/ then get ID from /id/NNNN/ part
        if (false !== strpos($uri, '/catalog/product/view/')) {
            preg_match('/\/id\/(\d+)\//', $uri, $matches);
            if (isset($matches[1])) {
                return (int) $matches[1];
            }
        }

        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();
            $sql = strtr(
                // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
                <<<SQL
                    SELECT *
                    FROM {url_rewrite_table}
                    WHERE store_id = :store_id
                        AND request_path = :uri
SQL
                // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
                ,
                [
                    '{url_rewrite_table}' => $connection->getTableName('url_rewrite'),
                ]
            );
            $row = $connection->fetchRow(
                $this->energeticUtil->normalizeEnergeticSql($sql, 'Trigger'),
                [
                    ':store_id' => $storeId,
                    ':uri' => $uri,
                ]
            );
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }

        if (!$row || 'product' !== $row['entity_type']) {
            return null;
        }

        return (int) $row['entity_id'];
    }

    /**
     * @param int $productId
     *
     * @return bool
     */
    private function validateProductId($productId)
    {
        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();

            $sql = strtr(
                // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
                <<<SQL
                    SELECT entity_id
                    FROM {catalog_product_entity_table}
                    WHERE entity_id = :product_id
                    LIMIT 1
SQL
                // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
                ,
                [
                    '{catalog_product_entity_table}' => $connection->getTableName('catalog_product_entity'),
                ]
            );

            return (bool) $connection->fetchOne(
                $this->energeticUtil->normalizeEnergeticSql($sql, 'Trigger'),
                [
                    ':product_id' => (int) $productId,
                ]
            );
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }
    }

    /**
     * @return void
     */
    private function initializeStats()
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::STATS,
            [
                StatsMetadataInterface::QUERY => 0,
                StatsMetadataInterface::QUERY_COUNT => 0,
                StatsMetadataInterface::ENERGETIC => 0,
                StatsMetadataInterface::ENERGETIC_COUNT => 0,
                StatsMetadataInterface::SQL_CACHE_ID => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_COUNT => 0,
                StatsMetadataInterface::LOAD_RESULT_FROM_CACHE_EMPTY_COUNT => 0,
                StatsMetadataInterface::TRIGGER_PREPARE => 0,
            ]
        );
    }

    /**
     * @param int $storeId
     * @param int $productId
     * @param string $uri
     *
     * @return string
     */
    private function generateSessionId(
        $storeId,
        $productId,
        $uri
    ) {
        $sessionId = $this->sessionIdProvider->provide();
        $this->energeticRegistry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);

        $this->energeticRegistry->set(RegistryMetadataInterface::STORE_ID, $storeId);
        $this->energeticRegistry->set(RegistryMetadataInterface::PRODUCT_ID, $productId);
        $this->energeticRegistry->set(RegistryMetadataInterface::URI, $uri);

        return $sessionId;
    }

    /**
     * @param array $payload
     *
     * @return void
     */
    private function sendPayload($payload)
    {
        $address = sprintf(
            'udp://%s:%d',
            $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_HOST),
            $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::TRIGGER_PORT)
        );

        $payload = json_encode($payload);
        if (false === $payload) {
            $this->logger->error('Failed to encode payload json');
            return;
        }

        // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
        // phpcs:disable Magento2.Exceptions.TryProcessSystemResources.MissingTryCatch
        // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
        $socket = @stream_socket_client($address, $errno, $errstr);
        // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
        // phpcs:enable Magento2.Exceptions.TryProcessSystemResources.MissingTryCatch
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged
        if ($socket) {
            try {
                // phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
                fwrite($socket, $payload);
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
            } finally {
                // phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
                fclose($socket);
                // phpcs:enable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
            }
        } else {
            $this->logger->error("Failed to create socket: $errstr ($errno)");
        }
    }
}
