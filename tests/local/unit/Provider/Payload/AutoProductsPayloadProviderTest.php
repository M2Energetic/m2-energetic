<?php

declare(strict_types=1);

namespace {
    use PCODE\M2EnergeticCollector\Provider\Payload\AutoProductsPayloadProvider;
    use PHPUnit\Framework\TestCase;

    final class AutoProductsPayloadProviderTest extends TestCase
    {
        public function testProvideAddsExcludedLinkProductIds()
        {
            $subject = $this->createSubject();

            $result = $subject->provide(
                2,
                'simple',
                3,
                7,
                [10, 20],
                [30, 40]
            );

            $this->assertSame(
                [
                    'mysql_connection' => 'connection',
                    'store_id' => 2,
                    'product_type' => 'simple',
                    'limit' => 3,
                    'seed' => 7,
                    'exclude_product_ids' => [10, 20],
                    'exclude_link_product_ids' => [30, 40],
                ],
                $result
            );
        }

        private function createSubject()
        {
            $reflection = new \ReflectionClass(AutoProductsPayloadProvider::class);
            $subject = $reflection->newInstanceWithoutConstructor();
            $this->setProperty(
                $subject,
                'energeticConfigProvider',
                new AutoProductsPayloadProviderTestConfigProvider()
            );
            $this->setProperty(
                $subject,
                'basePayloadProvider',
                new AutoProductsPayloadProviderTestBasePayloadProvider()
            );

            return $subject;
        }

        private function setProperty(
            AutoProductsPayloadProvider $subject,
            $propertyName,
            $value
        )
        {
            $property = new \ReflectionProperty(
                AutoProductsPayloadProvider::class,
                $propertyName
            );
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($subject, $value);
        }
    }

    final class AutoProductsPayloadProviderTestConfigProvider
    {
        public function getConfig($path)
        {
            return [
                'mysql' => 'connection',
            ];
        }
    }

    final class AutoProductsPayloadProviderTestBasePayloadProvider
    {
        public function provide(
            $mysqlConnectionConfig,
            $storeId
        )
        {
            return [
                'mysql_connection' => $mysqlConnectionConfig,
                'store_id' => $storeId,
            ];
        }
    }
}
