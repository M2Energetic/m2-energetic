<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider\Payload;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SessionIdProvider;
use Energetic\M2Energetic\Provider\SqlCacheIdProvider;

class TriggerPayloadProvider
{
    // used in normal flow - not deferrable

    private const XML_PATH_PRICE_SCOPE = 'catalog/price/scope';
    private const PRICE_SCOPE_GLOBAL = 0;
    private const XML_PATH_CURRENCY_BASE = 'currency/options/base';
    private const XML_PATH_CURRENCY_ALLOW = 'currency/options/allow';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;


    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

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
        ResourceConnection $resourceConnection,
        RequestInterface $request,
        RemoteAddress $remoteAddress,
        ConfigProvider $energeticConfigProvider,
        SessionIdProvider $energeticSessionIdProvider,
        BasePayloadProvider $basePayloadProvider
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->request = $request;
        $this->remoteAddress = $remoteAddress;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $energeticSessionIdProvider;
        $this->basePayloadProvider = $basePayloadProvider;
    }

    /**
     * @param int $storeId
     * @param string $storeCode
     * @param int $websiteId
     * @param string $websiteCode
     * @param string $fullActionName
     * @param int $currentProductId
     * @param bool $isColdRequest
     * @param callable|null $generateSessionIdCallback
     *
     * @return array
     */
    public function provide(
        $storeId,
        $storeCode,
        $websiteId,
        $websiteCode,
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
                    'addr' => $phpSessionConfig['host'],
                    'port' => $phpSessionConfig['port'],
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

        $storeId = (int) $storeId;
        $websiteId = (int) $websiteId;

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
                    'addr' => $redisConnectionConfig['host'],
                    'port' => $redisConnectionConfig['port'],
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

                'store_code' => $storeCode, // required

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
            $this->getCurrencyOverrides($storeId, $websiteId)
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
     * @param int $websiteId
     *
     * @return array
     */
    private function getCurrencyOverrides($storeId, $websiteId)
    {
        $configRows = $this->getCurrencyConfigRows($storeId, $websiteId);
        $priceScope = $this->getScopedCurrencyConfigValue(
            self::XML_PATH_PRICE_SCOPE,
            $configRows,
            $storeId,
            $websiteId
        );

        if ((int) $priceScope === self::PRICE_SCOPE_GLOBAL) {
            $baseCurrency = $this->getDefaultCurrencyConfigValue(self::XML_PATH_CURRENCY_BASE);
        } else {
            $baseCurrency = $this->getScopedCurrencyConfigValue(
                self::XML_PATH_CURRENCY_BASE,
                $configRows,
                $storeId,
                $websiteId
            );
        }

        $allowedCurrencyCodes = $this->getScopedCurrencyConfigValue(
            self::XML_PATH_CURRENCY_ALLOW,
            $configRows,
            $storeId,
            $websiteId
        );
        $availableCurrencyCodes = explode(',', $allowedCurrencyCodes ?? '');

        return [
            'any.currency.base_currency' => $baseCurrency,
            'any.currency.available_currency_codes' => $availableCurrencyCodes,
        ];
    }

    /**
     * Read store and website currency configuration overrides in one query.
     *
     * @param int $storeId
     * @param int $websiteId
     * @return array
     */
    private function getCurrencyConfigRows($storeId, $websiteId)
    {
        $connection = $this->resourceConnection->getConnection();
        $scopeField = $connection->quoteIdentifier('scope');
        $scopeIdField = $connection->quoteIdentifier('scope_id');
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('core_config_data'),
                ['scope', 'scope_id', 'path', 'value']
            )
            ->where(
                '(' . $scopeField . ' = ' . $connection->quote('stores')
                . ' AND ' . $scopeIdField . ' = ' . (int) $storeId . ')'
                . ' OR (' . $scopeField . ' = ' . $connection->quote('websites')
                . ' AND ' . $scopeIdField . ' = ' . (int) $websiteId . ')'
            )
            ->where('path IN (?)', [
                self::XML_PATH_PRICE_SCOPE,
                self::XML_PATH_CURRENCY_BASE,
                self::XML_PATH_CURRENCY_ALLOW,
            ]);

        $configRows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $configRows[$row['scope']][(int) $row['scope_id']][$row['path']] = $row['value'];
        }

        return $configRows;
    }

    /**
     * Resolve a value with store, website, and default scope fallback.
     *
     * @param string $path
     * @param array $configRows
     * @param int $storeId
     * @param int $websiteId
     * @return mixed
     */
    private function getScopedCurrencyConfigValue($path, array $configRows, $storeId, $websiteId)
    {
        foreach ([
            'stores' => $storeId,
            'websites' => $websiteId,
        ] as $scope => $scopeId) {
            if (isset($configRows[$scope][$scopeId])
                && array_key_exists($path, $configRows[$scope][$scopeId])
            ) {
                return $configRows[$scope][$scopeId][$path];
            }
        }

        return $this->getDefaultCurrencyConfigValue($path);
    }

    /**
     * @param string $path
     * @return mixed
     */
    private function getDefaultCurrencyConfigValue($path)
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('core_config_data'),
                ['value']
            )
            ->where('scope = ?', 'default')
            ->where('scope_id = ?', 0)
            ->where('path = ?', $path)
            ->limit(1);

        $value = $connection->fetchOne($select);

        return false === $value ? null : $value;
    }
}
