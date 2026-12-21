<?php

declare(strict_types=1);

namespace {
    use Energetic\M2Energetic\Provider\ConfigProvider;
    use PHPUnit\Framework\TestCase;

    final class ConfigProviderRedisConnectionTest extends TestCase
    {
        public function testInternalAndPayloadConnectionsUseEnergeticHostAndPortOverrides()
        {
            $provider = (new \ReflectionClass(ConfigProvider::class))
                ->newInstanceWithoutConstructor();
            $this->setProperty(
                $provider,
                'cachedDeploymentData',
                [
                    'cache/frontend/default/backend_options/server' => 'redis',
                    'cache/frontend/default/backend_options/port' => 6379,
                    'cache/frontend/default/backend_options/password' => '',
                    'cache/frontend/default/backend_options/database' => 0,
                    'energetic/cache_redis/host' => '/run/redis/redis.sock',
                    'energetic/cache_redis/port' => 0,
                    'energetic/session_redis/host' => '/run/redis/session.sock',
                    'energetic/session_redis/port' => 0,
                    'session/redis/host' => 'redis',
                    'session/redis/port' => 6379,
                    'session/redis/database' => 2,
                ]
            );

            $internalConfig = $this->invokeRedisConfig(
                $provider,
                'cache',
                true
            );
            $cachePayloadConfig = $this->invokeRedisConfig(
                $provider,
                'cache',
                false
            );
            $sessionPayloadConfig = $this->invokeRedisConfig(
                $provider,
                'session',
                false
            );

            $this->assertSame('/run/redis/redis.sock', $internalConfig['host']);
            $this->assertSame(0, $internalConfig['port']);
            $this->assertSame('/run/redis/redis.sock', $cachePayloadConfig['host']);
            $this->assertSame(0, $cachePayloadConfig['port']);
            $this->assertSame('/run/redis/session.sock', $sessionPayloadConfig['host']);
            $this->assertSame(0, $sessionPayloadConfig['port']);
        }

        private function invokeRedisConfig(
            ConfigProvider $provider,
            $type,
            $isInternal
        ) {
            $method = new \ReflectionMethod(
                ConfigProvider::class,
                'getRedisConnectionConfig'
            );
            if (PHP_VERSION_ID < 80100) {
                $method->setAccessible(true);
            }

            return $method->invoke(
                $provider,
                $type,
                $isInternal
            );
        }

        private function setProperty(
            ConfigProvider $provider,
            $propertyName,
            $value
        ) {
            $property = new \ReflectionProperty(
                ConfigProvider::class,
                $propertyName
            );
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($provider, $value);
        }
    }
}
