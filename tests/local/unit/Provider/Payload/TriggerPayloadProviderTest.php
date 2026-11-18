<?php

declare(strict_types=1);

namespace {
    use PCODE\M2Energetic\Api\ConfigMetadataInterface;
    use PCODE\M2Energetic\Provider\Payload\TriggerPayloadProvider;
    use PHPUnit\Framework\TestCase;

    final class TriggerPayloadProviderTest extends TestCase
    {
        public function testProvidePassesSocketHostAndZeroPortForCacheAndSessionRedis()
        {
            $socketPath = '/run/redis/redis.sock';
            $subject = $this->createSubject($socketPath, 0, $socketPath, 0);

            $payload = $subject->provide(
                new TriggerPayloadProviderTestStore(),
                new TriggerPayloadProviderTestWebsite(),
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
        }

        public function testProvideKeepsTcpAddressAndPortForCacheAndSessionRedis()
        {
            $subject = $this->createSubject('redis', 6379, 'redis-session', 6380);

            $payload = $subject->provide(
                new TriggerPayloadProviderTestStore(),
                new TriggerPayloadProviderTestWebsite(),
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

        private function createSubject(
            $cacheHost,
            $cachePort,
            $sessionHost,
            $sessionPort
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
                'storeManager',
                new TriggerPayloadProviderTestStoreManager()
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

    final class TriggerPayloadProviderTestStoreManager
    {
        public function getStore($storeId)
        {
            return new TriggerPayloadProviderTestStore();
        }
    }

    final class TriggerPayloadProviderTestStore
    {
        public function getId()
        {
            return 1;
        }

        public function getWebsiteId()
        {
            return 1;
        }

        public function getCode()
        {
            return 'default';
        }

        public function getBaseCurrency()
        {
            return 'USD';
        }

        public function getAvailableCurrencyCodes($includeBaseCurrency = false)
        {
            return ['USD'];
        }
    }

    final class TriggerPayloadProviderTestWebsite
    {
        public function getCode()
        {
            return 'base';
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
