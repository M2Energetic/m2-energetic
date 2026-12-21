<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Framework\Exception\LocalizedException;
use Energetic\M2Energetic\Api\MessageTypeMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\Payload\AutoProductsPayloadProvider;
use Energetic\M2Energetic\Provider\ProductsDataByIdsProvider;
use Energetic\M2Energetic\Service\SendPayloadService;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class AutoProductsProvider
{
    use DeferredAssertTrait;

    /**
     * @var AutoProductsPayloadProvider
     */
    private $autoProductsPayloadProvider;

    /**
     * @var ProductsDataByIdsProvider
     */
    private $productsDataByIdsProvider;

    /**
     * @var SendPayloadService
     */
    private $sendPayloadService;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        AutoProductsPayloadProvider $autoProductsPayloadProvider,
        ProductsDataByIdsProvider $productsDataByIdsProvider,
        SendPayloadService $sendPayloadService
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->autoProductsPayloadProvider = $autoProductsPayloadProvider;
        $this->productsDataByIdsProvider = $productsDataByIdsProvider;
        $this->sendPayloadService = $sendPayloadService;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     * @param string $productType
     * @param int $limit
     * @param int|null $seed
     * @param array|null $excludeProductIDs
     * @param array|null $excludeLinkProductIds
     *
     * @return array
     */
    public function provide(
        $storeId,
        $productType,
        $limit = 1,
        ?int $seed = null,
        ?array $excludeProductIDs = null,
        ?array $excludeLinkProductIds = null
    ) {
        $payload = $this->autoProductsPayloadProvider->provide(
            $storeId,
            $productType,
            $limit,
            $seed,
            $excludeProductIDs ?: [],
            $excludeLinkProductIds ?: []
        );
        $payload[MessageTypeMetadataInterface::FIELD_NAME] = MessageTypeMetadataInterface::AUTO_PRODUCTS_PROVIDER;

        $productIds = [];
        $this->sendPayloadService->execute(
            $payload,
            function (
                array $data
            ) use (
                &$productIds
            ) {
                // check for errors
                if (isset($data['error'])) {
                    throw new LocalizedException(__($data['error']));
                }

                // validate message type
                if ($data['message_type'] !== MessageTypeMetadataInterface::AUTO_PRODUCTS_PROVIDER) {
                    throw new LocalizedException(
                        __(
                            'Unexpected message type "%s"',
                            $data['message_type']
                        )
                    );
                }

                $productIds = $data['product_ids'];
            }
        );

        $result = [];
        foreach ($productIds as $productId) {
            $requestPaths = $this->productsDataByIdsProvider->provide(
                $storeId,
                [$productId],
                ProductsDataByIdsProvider::DATA_KEY_REQUEST_PATH
            );
            $product = [
                'entity_id' => $productId,
                'request_path' => $requestPaths[0] ?? sprintf(
                    'catalog/product/view/id/%d',
                    $productId
                ),
            ];
            $result[] = $product;
        }

        return $result;
    }
}
