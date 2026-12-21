<?php

declare(strict_types=1);

namespace {
    use Energetic\M2Energetic\Api\ConfigMetadataInterface;
    use Energetic\M2Energetic\Provider\Payload\TriggerPayloadProvider;
    use PHPUnit\Framework\TestCase;

    final class TriggerPayloadProviderTest extends TestCase
    {
        public function testProvidePassesSocketHostAndZeroPortForCacheAndSessionRedis()
        {
            $socketPath = '/run/redis/redis.sock';
            $subject = $this->createSubject($socketPath, 0, $socketPath, 0);

            $payload = $subject->provide(
                1,
                'default',
                1,
                'base',
                'catalog_product_view',
                123,
                false
            );

            $this->assertSame(
                $socketPath,
                $payload['redis_connection']['addr']
            );
            $this->assertSame(0, $payload['redis_connection']['port']);
            $this->assertSame(
                $socketPath,
                $payload['php_session_config']['addr']
            );
            $this->assertSame(0, $payload['php_session_config']['port']);
            $this->assertSame(1, $payload['store_id']);
            $this->assertSame(1, $payload['website_id']);
            $this->assertSame('default', $payload['store_code']);
            $this->assertSame('base', $payload['website_code']);
        }

        public function testProvideKeepsTcpAddressAndPortForCacheAndSessionRedis()
        {
            $subject = $this->createSubject('redis', 6379, 'redis-session', 6380);

            $payload = $subject->provide(
                1,
                'default',
                1,
                'base',
                'catalog_product_view',
                123,
                false
            );

            $this->assertSame(
                'redis',
                $payload['redis_connection']['addr']
            );
            $this->assertSame(6379, $payload['redis_connection']['port']);
            $this->assertSame(
                'redis-session',
                $payload['php_session_config']['addr']
            );
            $this->assertSame(6380, $payload['php_session_config']['port']);
        }

        public function testCurrencyOverridesUseDefaultConfigForGlobalPriceScope()
        {
            $subject = $this->createSubject(
                'redis',
                6379,
                'redis-session',
                6380,
                [],
                [
                    'catalog/price/scope' => '0',
                    'currency/options/base' => 'USD',
                    'currency/options/allow' => 'USD,EUR',
                ]
            );

            $payload = $subject->provide(
                1,
                'default',
                1,
                'base',
                'catalog_product_view',
                123,
                false
            );

            $this->assertSame('USD', $payload['any.currency.base_currency']);
            $this->assertSame(['USD', 'EUR'], $payload['any.currency.available_currency_codes']);
        }

        public function testCurrencyOverridesResolveWebsiteAndStoreScopedConfig(): void
        {
            $subject = $this->createSubject(
                'redis',
                6379,
                'redis-session',
                6380,
                [
                    ['scope' => 'websites', 'scope_id' => 21, 'path' => 'currency/options/base', 'value' => 'GBP'],
                    ['scope' => 'websites', 'scope_id' => 21, 'path' => 'currency/options/allow', 'value' => 'GBP,CAD'],
                    ['scope' => 'stores', 'scope_id' => 17, 'path' => 'currency/options/allow', 'value' => 'GBP,CAD,AUD'],
                ],
                [
                    'catalog/price/scope' => '1',
                    'currency/options/base' => 'USD',
                    'currency/options/allow' => 'USD,EUR',
                ]
            );

            $payload = $subject->provide(
                17,
                'cz_store',
                21,
                'cz_website',
                'catalog_product_view',
                123,
                false
            );

            $this->assertSame('GBP', $payload['any.currency.base_currency']);
            $this->assertSame(['GBP', 'CAD', 'AUD'], $payload['any.currency.available_currency_codes']);
            $this->assertSame(17, $payload['store_id']);
            $this->assertSame('cz_store', $payload['store_code']);
            $this->assertSame(21, $payload['website_id']);
            $this->assertSame('cz_website', $payload['website_code']);
        }

        public function testGlobalPriceScopeUsesDefaultBaseCurrencyWithScopedAllowedCurrencies(): void
        {
            $subject = $this->createSubject(
                'redis',
                6379,
                'redis-session',
                6380,
                [
                    ['scope' => 'websites', 'scope_id' => 21, 'path' => 'currency/options/base', 'value' => 'GBP'],
                    ['scope' => 'websites', 'scope_id' => 21, 'path' => 'currency/options/allow', 'value' => 'GBP,CAD'],
                ],
                [
                    'catalog/price/scope' => '0',
                    'currency/options/base' => 'USD',
                    'currency/options/allow' => 'USD,EUR',
                ]
            );

            $payload = $subject->provide(
                17,
                'cz_store',
                21,
                'cz_website',
                'catalog_product_view',
                123,
                false
            );

            $this->assertSame('USD', $payload['any.currency.base_currency']);
            $this->assertSame(['GBP', 'CAD'], $payload['any.currency.available_currency_codes']);
        }

        private function createSubject(
            $cacheHost,
            $cachePort,
            $sessionHost,
            $sessionPort,
            array $currencyConfigRows = [],
            array $defaultConfig = []
        ) {
            $subject = (new \ReflectionClass(TriggerPayloadProvider::class))
                ->newInstanceWithoutConstructor();

            $this->setProperty(
                $subject,
                'request',
                new TriggerPayloadProviderTestRequest()
            );
            $this->setProperty(
                $subject,
                'remoteAddress',
                new TriggerPayloadProviderTestRemoteAddress()
            );
            $this->setProperty(
                $subject,
                'resourceConnection',
                new TriggerPayloadProviderTestResourceConnection($currencyConfigRows, $defaultConfig)
            );
            $this->setProperty(
                $subject,
                'energeticConfigProvider',
                new TriggerPayloadProviderTestConfigProvider(
                    $cacheHost,
                    $cachePort,
                    $sessionHost,
                    $sessionPort
                )
            );
            $this->setProperty(
                $subject,
                'energeticSessionIdProvider',
                new TriggerPayloadProviderTestSessionIdProvider()
            );
            $this->setProperty(
                $subject,
                'basePayloadProvider',
                new TriggerPayloadProviderTestBasePayloadProvider()
            );

            return $subject;
        }

        private function setProperty(
            TriggerPayloadProvider $subject,
            $propertyName,
            $value
        ) {
            $property = new \ReflectionProperty(
                TriggerPayloadProvider::class,
                $propertyName
            );
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($subject, $value);
        }


    }

    final class TriggerPayloadProviderTestConfigProvider
    {
        private $connectionsConfig;

        private $phpSessionConfig;

        public function __construct(
            $cacheHost,
            $cachePort,
            $sessionHost,
            $sessionPort
        ) {
            $this->connectionsConfig = [
                'mysql' => [
                    'host' => 'db',
                    'port' => 3306,
                    'username' => 'user',
                    'password' => 'password',
                    'dbname' => 'magento',
                    'table_prefix' => '',
                ],
                'redis' => [
                    'host' => $cacheHost,
                    'port' => $cachePort,
                    'password' => '',
                    'database' => 0,
                ],
            ];
            $this->phpSessionConfig = [
                'save_handler' => 'redis',
                'host' => $sessionHost,
                'port' => $sessionPort,
                'password' => '',
                'database' => 2,
            ];
        }

        public function getConfig($key)
        {
            if (ConfigMetadataInterface::CONNECTIONS_CONFIG === $key) {
                return $this->connectionsConfig;
            }
            if (ConfigMetadataInterface::PHP_SESSION_CONFIG === $key) {
                return $this->phpSessionConfig;
            }

            if (ConfigMetadataInterface::SCHEDULE_TYPE === $key) {
                return 'default';
            }
            if (ConfigMetadataInterface::IS_TABLES_BLACKLIST_ENABLED === $key) {
                return false;
            }
            if (ConfigMetadataInterface::IS_LOG_MISSED_QUERIES === $key) {
                return false;
            }
            if (ConfigMetadataInterface::CACHE_ID_PREFIX === $key) {
                return '69l_';
            }

            throw new \InvalidArgumentException('Unexpected config key: ' . $key);
        }
    }

    final class TriggerPayloadProviderTestRequest
    {
        public function getServerValue($key, $defaultValue = null)
        {
            return $defaultValue;
        }
    }

    final class TriggerPayloadProviderTestRemoteAddress
    {
        public function getRemoteAddress()
        {
            return '127.0.0.1';
        }
    }

    final class TriggerPayloadProviderTestResourceConnection
    {
        private $rows;

        public function __construct(array $rows, array $defaultConfig)
        {
            foreach ($defaultConfig as $path => $value) {
                $rows[] = [
                    'scope' => 'default',
                    'scope_id' => 0,
                    'path' => $path,
                    'value' => $value,
                ];
            }
            $this->rows = $rows;
        }

        public function getConnection()
        {
            return new TriggerPayloadProviderTestConnection($this->rows);
        }

        public function getTableName($tableName)
        {
            return $tableName;
        }
    }

    final class TriggerPayloadProviderTestConnection
    {
        private $rows;

        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function select()
        {
            return new TriggerPayloadProviderTestSelect();
        }

        public function quoteIdentifier($value)
        {
            return '`' . $value . '`';
        }

        public function quote($value)
        {
            return "'" . $value . "'";
        }

        public function fetchAll($select)
        {
            return $this->rows;
        }

        public function fetchOne($select)
        {
            foreach ($this->rows as $row) {
                if ($select->matches($row)) {
                    return $row['value'];
                }
            }

            return false;
        }
    }

    final class TriggerPayloadProviderTestSelect
    {
        private $conditions = [];

        public function from($table, $columns)
        {
            return $this;
        }

        public function where($condition, $value = null)
        {
            if (false !== strpos($condition, 'scope = ?')) {
                $this->conditions['scope'] = $value;
            } elseif (false !== strpos($condition, 'scope_id = ?')) {
                $this->conditions['scope_id'] = $value;
            } elseif (false !== strpos($condition, 'path = ?')) {
                $this->conditions['path'] = $value;
            }

            return $this;
        }

        public function limit($count)
        {
            return $this;
        }

        public function matches(array $row)
        {
            foreach ($this->conditions as $key => $value) {
                if (!isset($row[$key]) || $row[$key] != $value) {
                    return false;
                }
            }

            return true;
        }
    }


    final class TriggerPayloadProviderTestSessionIdProvider
    {
        public function provide()
        {
            return 'session-id';
        }
    }

    final class TriggerPayloadProviderTestBasePayloadProvider
    {
        public function provide($mysqlConnectionConfig, $storeId)
        {
            return [
                'mysql_connection' => 'user:password@tcp(db:3306)/magento',
                'table_prefix' => '',
                'store_id' => $storeId,
            ];
        }
    }
}
