<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Test\Unit\Provider;

use Energetic\M2Energetic\Provider\CurrentProductProvider;
use Energetic\M2Energetic\Provider\SystemEntitiesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class RequestScopedProviderResetTest extends TestCase
{
    public function testCurrentProductProviderClearsItsRequestCache()
    {
        $provider = $this->createProviderWithCachedData(CurrentProductProvider::class);

        $provider->_resetState();

        $this->assertNull($this->getCache($provider, CurrentProductProvider::class));
    }

    public function testSystemEntitiesProviderClearsItsRequestCache()
    {
        $provider = $this->createProviderWithCachedData(SystemEntitiesProvider::class);

        $provider->_resetState();

        $this->assertNull($this->getCache($provider, SystemEntitiesProvider::class));
    }

    private function createProviderWithCachedData($className)
    {
        $provider = (new ReflectionClass($className))->newInstanceWithoutConstructor();
        $cacheProperty = $this->getCacheProperty($className);
        $cacheProperty->setValue($provider, ['request' => 'previous']);

        return $provider;
    }

    private function getCache($provider, $className)
    {
        return $this->getCacheProperty($className)->getValue($provider);
    }

    private function getCacheProperty($className)
    {
        $cacheProperty = new ReflectionProperty($className, 'cache');
        if (PHP_VERSION_ID < 80100) {
            $cacheProperty->setAccessible(true);
        }

        return $cacheProperty;
    }
}
