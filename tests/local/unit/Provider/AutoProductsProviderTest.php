<?php

declare(strict_types=1);

namespace {
    use PCODE\M2EnergeticCollector\Provider\AutoProductsProvider;
    use PCODE\M2EnergeticCollector\Provider\ProductsDataByIdsProvider;
    use PHPUnit\Framework\TestCase;

    final class AutoProductsProviderTest extends TestCase
    {
        public function testProvideFallsBackToControllerPathWhenProductHasNoUrlRewrite()
        {
            $productsDataByIdsProvider = new AutoProductsProviderTestProductsDataByIdsProvider(
                []
            );
            $subject = $this->createSubject(
                new AutoProductsProviderTestPayloadProvider(),
                $productsDataByIdsProvider,
                new AutoProductsProviderTestSendPayloadService([123])
            );

            $result = $subject->provide(1, 'simple');

            $this->assertSame(
                [
                    [
                        'entity_id' => 123,
                        'request_path' => 'catalog/product/view/id/123',
                    ],
                ],
                $result
            );
            $this->assertSame(
                [
                    1,
                    [123],
                    ProductsDataByIdsProvider::DATA_KEY_REQUEST_PATH,
                ],
                $productsDataByIdsProvider->arguments
            );
        }

        public function testProvidePrefersProductUrlRewrite()
        {
            $subject = $this->createSubject(
                new AutoProductsProviderTestPayloadProvider(),
                new AutoProductsProviderTestProductsDataByIdsProvider(
                    ['product.html']
                ),
                new AutoProductsProviderTestSendPayloadService([123])
            );

            $result = $subject->provide(1, 'simple');

            $this->assertSame(
                [
                    [
                        'entity_id' => 123,
                        'request_path' => 'product.html',
                    ],
                ],
                $result
            );
        }

        public function testProvidePassesExcludedProductAndLinkProductIdsToPayload()
        {
            $payloadProvider = new AutoProductsProviderTestPayloadProvider();
            $subject = $this->createSubject(
                $payloadProvider,
                new AutoProductsProviderTestProductsDataByIdsProvider([]),
                new AutoProductsProviderTestSendPayloadService([])
            );

            $subject->provide(
                2,
                'configurable',
                3,
                7,
                [10, 20],
                [30, 40]
            );

            $this->assertSame(
                [
                    2,
                    'configurable',
                    3,
                    7,
                    [10, 20],
                    [30, 40],
                ],
                $payloadProvider->arguments
            );
        }

        private function createSubject(
            AutoProductsProviderTestPayloadProvider $payloadProvider,
            AutoProductsProviderTestProductsDataByIdsProvider $productsDataByIdsProvider,
            AutoProductsProviderTestSendPayloadService $sendPayloadService
        )
        {
            $reflection = new \ReflectionClass(AutoProductsProvider::class);
            $subject = $reflection->newInstanceWithoutConstructor();
            $this->setProperty(
                $subject,
                'autoProductsPayloadProvider',
                $payloadProvider
            );
            $this->setProperty(
                $subject,
                'productsDataByIdsProvider',
                $productsDataByIdsProvider
            );
            $this->setProperty(
                $subject,
                'sendPayloadService',
                $sendPayloadService
            );

            return $subject;
        }

        private function setProperty(
            AutoProductsProvider $subject,
            $propertyName,
            $value
        )
        {
            $property = new \ReflectionProperty(
                AutoProductsProvider::class,
                $propertyName
            );
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($subject, $value);
        }
    }

    final class AutoProductsProviderTestPayloadProvider
    {
        /**
         * @var array
         */
        public $arguments = [];

        public function provide(
            $storeId,
            $productType,
            $limit,
            $seed,
            array $excludeProductIds,
            array $excludeLinkProductIds
        )
        {
            $this->arguments = [
                $storeId,
                $productType,
                $limit,
                $seed,
                $excludeProductIds,
                $excludeLinkProductIds,
            ];

            return [];
        }
    }

    final class AutoProductsProviderTestProductsDataByIdsProvider
    {
        /**
         * @var array
         */
        private $requestPaths;

        /**
         * @var array
         */
        public $arguments = [];

        public function __construct(array $requestPaths)
        {
            $this->requestPaths = $requestPaths;
        }

        public function provide(
            $storeId,
            array $productIds,
            $dataKey
        )
        {
            $this->arguments = [
                $storeId,
                $productIds,
                $dataKey,
            ];

            return $this->requestPaths;
        }
    }

    final class AutoProductsProviderTestSendPayloadService
    {
        /**
         * @var int[]
         */
        private $productIds;

        public function __construct(array $productIds)
        {
            $this->productIds = $productIds;
        }

        public function execute(
            array $payload,
            callable $getResultCallback
        )
        {
            $getResultCallback(
                [
                    'message_type' => 'auto_products_provider',
                    'product_ids' => $this->productIds,
                ]
            );
        }
    }
}
