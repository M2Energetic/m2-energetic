<?php

declare(strict_types=1);

namespace {
    use Energetic\M2Energetic\Api\ConfigMetadataInterface;
    use Energetic\M2Energetic\Api\RegistryMetadataInterface;
    use Energetic\M2Energetic\Model\Registry;
    use Energetic\M2Energetic\Provider\ConfigProvider;
    use Energetic\M2Energetic\Provider\SqlResultFromRedisProvider;
    use Energetic\M2Energetic\Service\RedisDataService;
    use PHPUnit\Framework\TestCase;

    final class SqlResultFromRedisProviderTest extends TestCase
    {
        public function testNumericCacheIdSurvivesRedisPartsMerge()
        {
            $cacheId = '9420201221497865';
            $result = [
                'cache_value' => 'numeric-cache-id-result',
                'all_tables' => [],
            ];
            $registry = new Registry();
            $registry->set(RegistryMetadataInterface::SESSION_ID, 'numeric-cache-id-session');
            $redisDataService = new SqlResultFromRedisProviderTestRedisDataService(
                [
                    'part_data_version' => 1,
                    'part_data_1' => [
                        $cacheId => $result,
                        SqlResultFromRedisProvider::NO_MORE_DATA_KEY => true,
                    ],
                ]
            );
            $subject = new SqlResultFromRedisProvider(
                $registry,
                new SqlResultFromRedisProviderTestConfigProvider(),
                $redisDataService
            );

            $this->assertSame($result, $subject->provide($cacheId));
            $this->assertArrayHasKey($cacheId, $subject->getAllData());
        }
    }

    final class SqlResultFromRedisProviderTestConfigProvider extends ConfigProvider
    {
        public function __construct()
        {
        }

        public function getConfig($key)
        {
            if (ConfigMetadataInterface::MAX_VERSION_EMPTY_LOAD_COUNT === $key) {
                return 10;
            }

            return false;
        }
    }

    final class SqlResultFromRedisProviderTestRedisDataService extends RedisDataService
    {
        private $responses;

        public function __construct(array $responses)
        {
            $this->responses = $responses;
        }

        public function get($key)
        {
            if (!array_key_exists($key, $this->responses)) {
                throw new \RuntimeException('Unexpected Redis data request: ' . $key);
            }

            return $this->responses[$key];
        }
    }
}
