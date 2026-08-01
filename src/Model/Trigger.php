<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\MessageTypeMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Util\Sql as SqlUtil;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\IsColdRequestProvider;
use PCODE\M2Energetic\Provider\Payload\TriggerPayloadProvider;
use PCODE\M2Energetic\Service\SendPayloadService;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;

class Trigger
{
    // used in normal flow - not deferrable

    use CollectTrait;
    use DeferredDependenciesTrait;
    use StatsTrait;

    private const INDEX_PHP_PREFIX = '/index.php';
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
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Registry
     */
    private $energeticRegistry;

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
     * @var TriggerPayloadProvider
     */
    private $triggerPayloadProvider;

    /**
     * @var SendPayloadService
     */
    private $sendPayloadService;

    public function __construct(
        RequestInterface $request,
        StoreManagerInterface $storeManager,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        ConfigProvider $energeticConfigProvider,
        Registry $energeticRegistry,
        // TODO: duplicate and use in scheduler, remove from here
        IsColdRequestProvider $isColdRequestProvider,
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
        // TODO: duplicate and use in scheduler, remove from here
        $this->isColdRequestProvider = $isColdRequestProvider;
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

            $payload[MessageTypeMetadataInterface::FIELD_NAME] = MessageTypeMetadataInterface::TRIGGER;
            $this->sendPayloadService->execute($payload);

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
                $this->energeticRegistry->set(
                    RegistryMetadataInterface::TRIGGER_TIME,
                    microtime(true)
                );
            }

            if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::DEBUG_WAIT_AFTER_TRIGGER)) {
                // has to match DefaultMaxExecutionTime / MaxExecutionTime
                // set in scheduler / config.toml
                sleep(10);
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
     * @param string $fullUri
     * @param StoreInterface $store
     * @param WebsiteInterface $website
     * @param string $fullActionName
     * @param int $currentProductId
     *
     * @return array
     */
    public function generatePayload(
        $fullUri,
        $store,
        $website,
        $fullActionName,
        $currentProductId
    ) {
        // TODO: duplicate and use in scheduler, remove from here
        $isColdRequest = $this->isColdRequestProvider->provide($currentProductId);
        $this->energeticRegistry->set(RegistryMetadataInterface::IS_COLD_REQUEST, $isColdRequest);

        return $this->triggerPayloadProvider->provide(
            $store,
            $website,
            $fullActionName,
            $currentProductId,
            $isColdRequest,
            function (
                $sessionId
            ) use (
                $store,
                $currentProductId,
                $fullUri
            ) {
                $this->energeticRegistry->set(RegistryMetadataInterface::SESSION_ID, $sessionId);
                $this->energeticRegistry->set(RegistryMetadataInterface::STORE_ID, (int) $store->getId());
                $this->energeticRegistry->set(RegistryMetadataInterface::CURRENT_PRODUCT_ID, $currentProductId);
                $this->energeticRegistry->set(RegistryMetadataInterface::URI, $fullUri);
            }
        );
    }
}
