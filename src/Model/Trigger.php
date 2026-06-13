<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Util\Sql as SqlUtil;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\IsColdRequestProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use Psr\Log\LoggerInterface;

class Trigger
{
    // used in normal flow - not deferrable

    use CollectTrait;
    use DeferredDependenciesTrait;
    use StatsTrait;

    private const INDEX_PHP_PREFIX = '/index.php';
    private const SCHEMA_TYPE_MAGENTO = 'magento';
    private const SCHEMA_TYPE_MAGEOS = 'mageos';
    private const SCHEMA_TYPE_EE = 'ee';
    private const SCHEMA_TYPE_B2B = 'b2b';
    private const SCHEMA_TYPE_AUTO = '__auto__';

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @var ProductMetadataInterface
     */
    private $productMetadata;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var SessionIdProvider
     */
    private $energeticSessionIdProvider;

    // TODO: duplicate and use in scheduler, remove from here
    /**
     * @var IsColdRequestProvider
     */
    private $isColdRequestProvider;

    /**
     * @var SqlUtil
     */
    private $energeticSqlUtil;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        RequestInterface $request,
        StoreManagerInterface $storeManager,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        RemoteAddress $remoteAddress,
        ProductMetadataInterface $productMetadata,
        ConfigProvider $energeticConfigProvider,
        Registry $energeticRegistry,
        SessionIdProvider $sessionIdProvider,
        // TODO: duplicate and use in scheduler, remove from here
        IsColdRequestProvider $isColdRequestProvider,
        SqlUtil $energeticSqlUtil,
        LoggerInterface $logger
    ) {
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->remoteAddress = $remoteAddress;
        $this->productMetadata = $productMetadata;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticSessionIdProvider = $sessionIdProvider;
        // TODO: duplicate and use in scheduler, remove from here
        $this->isColdRequestProvider = $isColdRequestProvider;
        $this->energeticSqlUtil = $energeticSqlUtil;
        $this->logger = $logger;
    }

    /**
     * @return void
     */
    public function execute()
    {
        if ('GET' !== $this->request->getMethod()) {
            return;
        }

        $isLogStats = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_STATS);

        $mt = null;
        if ($isLogStats) {
            $this->initializeStats();
            $mt = microtime(true);
        }
        try {
            if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)
                || $this->isCollect()
            ) {
                return;
            }

            $fullUri = $this->getUri();
            if (!$fullUri) {
                return;
            }

            if ($this->isRestApiRequest($fullUri)
                || $this->isGraphqlRequest($fullUri)
                || $this->isBackendRequest($fullUri)
            ) {
                return;
            }

            // remove any params from uri
            $uri = explode('?', $fullUri)[0];

            // 20ms TODO: optimize?
            // we may introduce static map:
            // host => [storeId, websiteId] in configuration
            //
            // But storeManager->getStore() will be executed
            // either in our code or in core code, so there
            // might not be any performance gain
            //
            $mtSMGS = null;
            if ($isLogStats) {
                $mtSMGS = microtime(true);
            }
            try {
                $store = $this->storeManager->getStore();
                $website = $this->storeManager->getWebsite();
            } finally {
                if ($isLogStats) {
                    $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                    $stats[StatsMetadataInterface::STORE_MANAGER_GET_STORE] += microtime(true) - $mtSMGS;
                    $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
                }
            }

            $currentProductId = $this->getCurrentProductId(
                (int) $store->getId(),
                $uri
            );

            if (!$currentProductId) {
                return;
            }

            // 1ms
            if (!$this->validateProductId($currentProductId)) {
                return;
            }

            $this->clearLogs();

            $payload = $this->generatePayload(
                $fullUri,
                $store,
                $website,
                CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW,
                $currentProductId
            );
            $this->sendPayload($payload);

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                $this->energeticRegistry->set(
                    RegistryMetadataInterface::TRIGGER_TIME,
                    microtime(true)
                );
            }

        } finally {
            if ($isLogStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::TRIGGER_EXECUTE] += microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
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

        if (strpos($uri, self::INDEX_PHP_PREFIX) === 0) {
            $uri = substr($uri, strlen(self::INDEX_PHP_PREFIX));
        }

        return $uri;
    }

    /**
     * @param string $fullUri
     *
     * @return bool
     */
    private function isRestApiRequest($fullUri)
    {
        return 0 === strpos($fullUri, '/rest/');
    }

    /**
     * @param string $fullUri
     *
     * @return bool
     */
    private function isGraphqlRequest($fullUri)
    {
        return '/graphql' === $fullUri;
    }

    /**
     * @param string $fullUri
     *
     * @return bool
     */
    private function isBackendRequest($fullUri)
    {
        $backendFrontName = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::BACKEND_FRONT_NAME);
        if ('/'.$backendFrontName.'/' === substr($fullUri, 0, strlen($backendFrontName) + 2)) {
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
    private function getCurrentProductId($storeId, $uri)
    {
        // if $uri contains /catalog/product/view/ then get ID from /id/NNNN/ part
        if (0 === strpos($uri, '/catalog/product/view/')) {
            preg_match('/\/id\/(\d+)\//', $uri, $matches);
            if (isset($matches[1])) {
                return (int) $matches[1];
            }
        }

        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('url_rewrite'),
                    [
                        'entity_type',
                        'entity_id',
                    ]
                )
                ->where('store_id = :store_id')
                ->where('request_path = :uri');

            $row = $connection->fetchRow(
                $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'Trigger'),
                [
                    ':store_id' => $storeId,
                    ':uri' => (isset($uri[0]) && '/' === $uri[0]) ? substr($uri, 1) : $uri,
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
            $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
            $identifierField = $metadata->getIdentifierField();

            $select = $connection->select()
                ->from(
                    $metadata->getEntityTable(),
                    [$identifierField]
                )
                ->where($identifierField . ' = :product_id')
                ->limit(1);

            return (bool) $connection->fetchOne(
                $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'Trigger'),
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
    private function clearLogs()
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_PER_SESSION)
            && (
                $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES)
                || $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_CACHED_QUERIES)
            )
        ) {
            // QueryLogger is used only during logging
            // pull it from deferred dependencies
            $this->getQueryLogger()->clearLogs();
        }

        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)
            && !$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_PER_SESSION)
        ) {
            // TriggerTimeLogger is used only during logging
            // pull it from deferred dependencies
            $this->getTriggerTimeLogger()->clearLogs();
        }
    }

    /**
     * @param int $storeId
     * @param int $currentProductId
     * @param string $fullUri
     *
     * @return string
     */
    private function generateSessionId(
        $storeId,
        $currentProductId,
        $fullUri
    ) {
        $sessionId = $this->energeticSessionIdProvider->provide();
        $this->energeticRegistry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);

        $this->energeticRegistry->set(RegistryMetadataInterface::STORE_ID, $storeId);
        $this->energeticRegistry->set(RegistryMetadataInterface::CURRENT_PRODUCT_ID, $currentProductId);
        $this->energeticRegistry->set(RegistryMetadataInterface::URI, $fullUri);

        return $sessionId;
    }

    /**
     * @param string $fullUri
     * @param StoreInterface $store
     * @param WebsiteInterface $website
     * @param string $fullActionName
     * @param int $currentProductId
     *
     * @return array
     */
    private function generatePayload(
        $fullUri,
        $store,
        $website,
        $fullActionName,
        $currentProductId
    ) {
        // TODO: duplicate and use in scheduler, remove from here
        $isColdRequest = $this->isColdRequestProvider->provide($currentProductId);
        $this->energeticRegistry->set(RegistryMetadataInterface::IS_COLD_REQUEST, $isColdRequest);

        // TODO: cache ->energeticConfigProvider->getConfig() in redis?
        $connectionsConfig = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::CONNECTIONS_CONFIG
        );
        $mysqlConnectionConfig = $connectionsConfig['mysql'];
        $redisConnectionConfig = $connectionsConfig['redis'];

        $phpSessionConfig = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::PHP_SESSION_CONFIG
        );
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

        $websiteId = (int) $store->getWebsiteId();
        $websiteCode = $website->getCode();

        $storeId = (int) $store->getId();
        $storeCode = $store->getCode();

        $energeticSessionId = $this->generateSessionId(
            $storeId,
            $currentProductId,
            $fullUri
        );

        return [
            // config
            'schedule_name' => $this->energeticConfigProvider->getConfig(
                ConfigMetadataInterface::SCHEDULE_NAME
            ), // required
            'is_tables_blacklist_enabled' => $this->energeticConfigProvider->getConfig(
                ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED
            ), // required
            'mysql_connection' => sprintf(
                '%s:%s@tcp(%s:%s)/%s',
                $mysqlConnectionConfig['username'],
                $mysqlConnectionConfig['password'],
                $mysqlConnectionConfig['host'],
                $mysqlConnectionConfig['port'],
                $mysqlConnectionConfig['dbname']
            ), // required
            'table_prefix' => $mysqlConnectionConfig['table_prefix'], // required
            'schema_type' => $this->getSchemaType(), // required
            'redis_connection' => [
                'addr' => sprintf(
                    '%s:%s',
                    $redisConnectionConfig['host'],
                    $redisConnectionConfig['port']
                ),
                'password' => $redisConnectionConfig['password'],
                'database' => $redisConnectionConfig['database'],
                'prefix' => $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_ID_PREFIX),
            ], // required
            'php_session_config' => $phpSessionPayloadConfig, // required
            'cache_hash_algorithm' => SqlCacheIdProvider::getHashAlgorithm(), // required

            // request data
            'session_id' => $energeticSessionId, // required

            'website_id' => $websiteId, // required
            'website_code' => $websiteCode, // required

            'store_id' => $storeId, // required
            'store_code' => $storeCode, // required

            'full_action_name' => $fullActionName, // required
            'current_product_id' => $currentProductId, // optional
            'cookie_header' => (string) $this->request->getServerValue('HTTP_COOKIE', ''), // required
            'is_cold_request' => $isColdRequest, // required

            // overrides
            'any.date.current' => date('Y-m-d'), // required
            'any.ip.client' => $this->remoteAddress->getRemoteAddress(), // required
        ];
    }

    /**
     * @return string
     */
    private function getSchemaType()
    {
        $scheduleName = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::SCHEDULE_NAME);
        if (ConfigProvider::DEFAULT_SCHEDULE_NAME === $scheduleName) {
            return self::SCHEMA_TYPE_AUTO;
        }

        $distributionNameMethod = 'getDistributionName';
        if (method_exists($this->productMetadata, $distributionNameMethod)
            && 'Mage-OS' === $this->productMetadata->{$distributionNameMethod}()
        ) {
            return self::SCHEMA_TYPE_MAGEOS;
        }

        $catalogProductEntityTable = $this->resourceConnection->getTableName('catalog_product_entity');
        if (!$this->tableColumnExists($catalogProductEntityTable, 'row_id')) {
            return self::SCHEMA_TYPE_MAGENTO;
        }

        $companyAdvancedCustomerEntityTable = $this->resourceConnection->getTableName(
            'company_advanced_customer_entity'
        );
        if ($this->tableExists($companyAdvancedCustomerEntityTable)) {
            return self::SCHEMA_TYPE_B2B;
        }

        return self::SCHEMA_TYPE_EE;
    }

    /**
     * @param string $tableName
     * @param string $columnName
     *
     * @return bool
     */
    private function tableColumnExists($tableName, $columnName)
    {
        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(
                    ['c' => 'INFORMATION_SCHEMA.COLUMNS'],
                    ['COLUMN_NAME']
                )
                ->where('c.TABLE_SCHEMA = DATABASE()')
                ->where('c.TABLE_NAME = :table_name')
                ->where('c.COLUMN_NAME = :column_name')
                ->limit(1);

            return (bool) $connection->fetchOne(
                $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'Trigger'),
                [
                    ':table_name' => $tableName,
                    ':column_name' => $columnName,
                ]
            );
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }
    }

    /**
     * @param string $tableName
     *
     * @return bool
     */
    private function tableExists($tableName)
    {
        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(
                    ['t' => 'INFORMATION_SCHEMA.TABLES'],
                    ['TABLE_NAME']
                )
                ->where('t.TABLE_SCHEMA = DATABASE()')
                ->where('t.TABLE_NAME = :table_name')
                ->limit(1);

            return (bool) $connection->fetchOne(
                $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'Trigger'),
                [
                    ':table_name' => $tableName,
                ]
            );
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }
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

        /** @var string $payloadJson */
        $payloadJson = json_encode($payload);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error(
                sprintf('Failed to encode payload json: %s', json_last_error_msg())
            );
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
                fwrite($socket, $payloadJson);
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
