<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\StoreManagerInterface;
use Energetic\M2Energetic\Api\CollectMetadataInterface;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\MessageTypeMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\StatsMetadataInterface;
use Energetic\M2Energetic\Model\Util\Sql as SqlUtil;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\IsColdRequestProvider;
use Energetic\M2Energetic\Provider\Payload\TriggerPayloadProvider;
use Energetic\M2Energetic\Service\SendPayloadService;
use Energetic\M2Energetic\Traits\CollectTrait;
use Energetic\M2Energetic\Traits\DeferredDependenciesTrait;
use Energetic\M2Energetic\Traits\StatsTrait;

class Trigger
{
    // used in normal flow - not deferrable

    use CollectTrait;
    use DeferredDependenciesTrait;
    use StatsTrait;

    protected const INDEX_PHP_PREFIX = '/index.php';

    /**
     * @var RequestInterface
     */
    protected $request;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * @var MetadataPool
     */
    protected $metadataPool;

    /**
     * @var ConfigProvider
     */
    protected $energeticConfigProvider;

    /**
     * @var Registry
     */
    protected $energeticRegistry;

    // TODO: remove
    // // TODO: duplicate and use in scheduler, remove from here
    // /**
    //  * @var IsColdRequestProvider
    //  */
    // protected $isColdRequestProvider;

    /**
     * @var SqlUtil
     */
    protected $energeticSqlUtil;

    /**
     * @var TriggerPayloadProvider
     */
    protected $triggerPayloadProvider;

    /**
     * @var SendPayloadService
     */
    protected $sendPayloadService;

    public function __construct(
        RequestInterface $request,
        StoreManagerInterface $storeManager,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        ConfigProvider $energeticConfigProvider,
        Registry $energeticRegistry,
        // TODO: remove
        // TODO: duplicate and use in scheduler, remove from here
        // IsColdRequestProvider $isColdRequestProvider,
        SqlUtil $energeticSqlUtil,
        TriggerPayloadProvider $triggerPayloadProvider,
        SendPayloadService $sendPayloadService
    ) {
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticRegistry = $energeticRegistry;
        // TODO: remove
        // TODO: duplicate and use in scheduler, remove from here
        // $this->isColdRequestProvider = $isColdRequestProvider;
        $this->energeticSqlUtil = $energeticSqlUtil;
        $this->triggerPayloadProvider = $triggerPayloadProvider;
        $this->sendPayloadService = $sendPayloadService;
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

            // 20ms (hard to optimize further)
            list(
                $storeId,
                $storeCode,
                $websiteId,
                $websiteCode
            ) = $this->getStoreAndWebsite($isLogStats);

            $currentProductId = $this->getCurrentProductId(
                $storeId,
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
                $storeId,
                $storeCode,
                $websiteId,
                $websiteCode,
                CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW,
                $currentProductId
            );

            $payload[MessageTypeMetadataInterface::FIELD_NAME] = MessageTypeMetadataInterface::TRIGGER;
            $this->sendPayloadService->execute($payload);

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                $this->energeticRegistry->set(
                    RegistryMetadataInterface::TRIGGER_TIME,
                    microtime(true)
                );
            }

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::DEBUG_WAIT_AFTER_TRIGGER)) {
                // give scheduler time to finish schedule processing
                sleep(3);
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
     * @param bool $isLogStats
     *
     * @return array
     */
    protected function getStoreAndWebsite($isLogStats)
    {
        $mtSMGS = null;
        if ($isLogStats) {
            $mtSMGS = microtime(true);
        }
        try {
            $store = $this->storeManager->getStore();
            $website = $this->storeManager->getWebsite();

            $storeId = (int) $store->getId();
            $storeCode = $store->getCode();
            $websiteId = (int) $website->getId();
            $websiteCode = $website->getCode();
        } finally {
            if ($isLogStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::STORE_MANAGER_GET_STORE] += microtime(true) - $mtSMGS;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }

        return [
            $storeId,
            $storeCode,
            $websiteId,
            $websiteCode
        ];
    }

    /**
     * @return string|null
     */
    protected function getUri()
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
    protected function isRestApiRequest($fullUri)
    {
        return 0 === strpos($fullUri, '/rest/');
    }

    /**
     * @param string $fullUri
     *
     * @return bool
     */
    protected function isGraphqlRequest($fullUri)
    {
        return '/graphql' === $fullUri;
    }

    /**
     * @param string $fullUri
     *
     * @return bool
     */
    protected function isBackendRequest($fullUri)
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
    protected function getCurrentProductId($storeId, $uri)
    {
        // if $uri contains /catalog/product/view/ then get ID from /id/NNNN part
        // (with or without trailing slash)
        if (0 === strpos($uri, '/catalog/product/view/')) {
            preg_match('#/id/(\d+)(?=/|$)#', $uri, $matches);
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
    protected function validateProductId($productId)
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
    protected function clearLogs()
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
     * @param string $fullUri
     * @param int $storeId
     * @param string $storeCode
     * @param int $websiteId
     * @param string $websiteCode
     * @param string $fullActionName
     * @param int $currentProductId
     *
     * @return array
     */
    public function generatePayload(
        $fullUri,
        $storeId,
        $storeCode,
        $websiteId,
        $websiteCode,
        $fullActionName,
        $currentProductId
    ) {
        // TODO: duplicate and use in scheduler, remove from here
        $isColdRequest = $this->getIsColdRequestProvider()->provide($currentProductId);
        $this->energeticRegistry->set(RegistryMetadataInterface::IS_COLD_REQUEST, $isColdRequest);

        return $this->triggerPayloadProvider->provide(
            $storeId,
            $storeCode,
            $websiteId,
            $websiteCode,
            $fullActionName,
            $currentProductId,
            $isColdRequest,
            function (
                $sessionId
            ) use (
                $storeId,
                $currentProductId,
                $fullUri
            ) {
                $this->energeticRegistry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);
                $this->energeticRegistry->set(RegistryMetadataInterface::STORE_ID, $storeId);
                $this->energeticRegistry->set(RegistryMetadataInterface::CURRENT_PRODUCT_ID, $currentProductId);
                $this->energeticRegistry->set(RegistryMetadataInterface::URI, $fullUri);
            }
        );
    }
}
