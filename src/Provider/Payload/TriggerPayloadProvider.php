<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider\Payload;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider;
use PCODE\M2Energetic\Provider\SqlCacheIdProvider;

class TriggerPayloadProvider
{
    // used in normal flow - not deferrable

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var SessionIdProvider
     */
    private $energeticSessionIdProvider;

    /**
     * @var BasePayloadProvider
     */
    private $basePayloadProvider;

    public function __construct(
        RequestInterface $request,
        RemoteAddress $remoteAddress,
        StoreManagerInterface $storeManager,
        ConfigProvider $energeticConfigProvider,
        SessionIdProvider $energeticSessionIdProvider,
        BasePayloadProvider $basePayloadProvider
    ) {
        $this->request = $request;
        $this->remoteAddress = $remoteAddress;
        $this->storeManager = $storeManager;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $energeticSessionIdProvider;
        $this->basePayloadProvider = $basePayloadProvider;
    }

    /**
     * @param StoreInterface $store
     * @param WebsiteInterface $website
     * @param string $fullActionName
     * @param int $currentProductId
     * @param bool $isColdRequest
     * @param callable|null $generateSessionIdCallback
     *
     * @return array
     */
    public function provide(
        $store,
        $website,
        $fullActionName,
        $currentProductId,
        $isColdRequest,
        $generateSessionIdCallback = null
    ) {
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

        $energeticSessionId = $this->generateSessionId(
            $generateSessionIdCallback
        );

        $storeId = (int) $store->getId();

        return array_merge(
            $this->basePayloadProvider->provide(
                $mysqlConnectionConfig,
                $storeId
            ),
            [
                // config
                'schedule_type' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::SCHEDULE_TYPE
                ), // required
                'is_tables_blacklist_enabled' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED
                ), // required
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

                'website_id' => (int) $store->getWebsiteId(), // required
                'website_code' => $website->getCode(), // required

                'store_code' => $store->getCode(), // required

                'full_action_name' => $fullActionName, // required
                'current_product_id' => $currentProductId, // optional
                'cookie_header' => (string) $this->request->getServerValue('HTTP_COOKIE', ''), // required
                'is_cold_request' => $isColdRequest, // required
                'is_log_missed_queries' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::IS_LOG_MISSED_QUERIES
                ), // required

                // overrides
                'any.date.current' => date('Y-m-d'), // required
                'any.ip.client' => $this->remoteAddress->getRemoteAddress(), // required
            ],
            $this->getCurrencyOverrides($storeId)
        );
    }

    /**
     * @param callable|null $generateSessionIdCallback
     *
     * @return string
     */
    private function generateSessionId(
        $generateSessionIdCallback = null
    ) {
        $sessionId = $this->energeticSessionIdProvider->provide();
        if ($generateSessionIdCallback) {
            $generateSessionIdCallback($sessionId);
        }

        return $sessionId;
    }

    /**
     * @param int $storeId
     *
     * @return array
     */
    private function getCurrencyOverrides($storeId)
    {
        $store = $this->storeManager->getStore($storeId);

        $baseCurrency = $store->getBaseCurrency();
        if ($baseCurrency instanceof Currency) {
            $baseCurrency = $baseCurrency->getCode();
        }
        $availableCurrencyCodes = $store->getAvailableCurrencyCodes(true);

        return [
            'any.currency.base_currency' => $baseCurrency,
            'any.currency.available_currency_codes' => $availableCurrencyCodes,
        ];
    }
}
