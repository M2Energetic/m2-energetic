<?php

declare(strict_types=1);

namespace {
    use PCODE\M2Energetic\Provider\ConfigProvider;
    use PHPUnit\Framework\TestCase;

    final class ConfigProviderScheduleGenerationApiKeyTest extends TestCase
    {
        public function testScheduleGenerationApiKeyIsReadFromMagentoDeploymentConfiguration()
        {
            $provider = $this->createProvider([
                'energetic/schedule_generation_api_key' => 'sk-test-local-key',
            ]);

            $this->assertSame('sk-test-local-key', $provider->getScheduleGenerationApiKey());
        }

        public function testMissingScheduleGenerationApiKeyRemainsUnset()
        {
            $provider = $this->createProvider([]);

            $this->assertNull($provider->getScheduleGenerationApiKey());
        }

        private function createProvider(array $deploymentData)
        {
            $provider = (new \ReflectionClass(ConfigProvider::class))->newInstanceWithoutConstructor();
            $property = new \ReflectionProperty(ConfigProvider::class, 'cachedDeploymentData');
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($provider, $deploymentData);

            return $provider;
        }
    }
}
