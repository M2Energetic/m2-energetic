<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Test\Unit\Provider;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SqlResultFromRedisProvider;
use Energetic\M2Energetic\Service\RedisDataService;
use PHPUnit\Framework\TestCase;

final class SqlResultFromRedisProviderResetTest extends TestCase
{
    public function testResetStateReloadsRedisDataForNextSession()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::SESSION_ID, 'request-one');

        $firstCacheId = 'FIRST-CACHE-ID';
        $secondCacheId = 'SECOND-CACHE-ID';
        $firstResult = [
            'cache_value' => 'first-session-result',
            'all_tables' => [],
        ];
        $secondResult = [
            'cache_value' => 'second-session-result',
            'all_tables' => [],
        ];
        $redisDataService = new SqlResultFromRedisProviderResetTestRedisDataService(
            [
                ['part_data_version', 1],
                [
                    'part_data_1',
                    [
                        $firstCacheId => $firstResult,
                        SqlResultFromRedisProvider::NO_MORE_DATA_KEY => true,
                    ],
                ],
                ['part_data_version', 1],
                [
                    'part_data_1',
                    [
                        $secondCacheId => $secondResult,
                        SqlResultFromRedisProvider::NO_MORE_DATA_KEY => true,
                    ],
                ],
            ]
        );
        $subject = new SqlResultFromRedisProvider(
            $registry,
            new SqlResultFromRedisProviderResetTestConfigProvider(),
            $redisDataService
        );

        $this->assertSame($firstResult, $subject->provide($firstCacheId));

        $subject->_resetState();
        $registry->_resetState();
        $registry->set(RegistryMetadataInterface::SESSION_ID, 'request-two');

        $this->assertSame($secondResult, $subject->provide($secondCacheId));
        $this->assertSame(
            [
                'part_data_version',
                'part_data_1',
                'part_data_version',
                'part_data_1',
            ],
            $redisDataService->getCalls()
        );
    }
}

final class SqlResultFromRedisProviderResetTestConfigProvider extends ConfigProvider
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

final class SqlResultFromRedisProviderResetTestRedisDataService extends RedisDataService
{
    private $responses;
    private $calls = [];

    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function get($key)
    {
        $this->calls[] = $key;
        $response = array_shift($this->responses);
        if (!$response || $response[0] !== $key) {
            throw new \RuntimeException('Unexpected Redis data request: ' . $key);
        }

        return $response[1];
    }

    public function getCalls()
    {
        return $this->calls;
    }
}
