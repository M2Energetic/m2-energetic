<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\Exception\LocalizedException;
use PCODE\M2Energetic\Api\MessageTypeMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\Payload\AutoProductsPayloadProvider;
use PCODE\M2Energetic\Service\SendPayloadService;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class AutoProductsProvider
{
    use DeferredAssertTrait;

    /**
     * @var AutoProductsPayloadProvider
     */
    private $autoProductsPayloadProvider;

    /**
     * @var SendPayloadService
     */
    private $sendPayloadService;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        AutoProductsPayloadProvider $autoProductsPayloadProvider,
        SendPayloadService $sendPayloadService
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->autoProductsPayloadProvider = $autoProductsPayloadProvider;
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
     *
     * @return array
     */
    public function provide(
        $storeId,
        $productType,
        $limit = 1,
        ?int $seed = null,
        ?array $excludeProductIDs = null
    ) {
        $payload = $this->autoProductsPayloadProvider->provide(
            $storeId,
            $productType,
            $limit,
            $seed,
            $excludeProductIDs ?: []
        );

        $result = [];
        $this->sendPayloadService->execute(
            $payload,
            function (
                array $data
            ) use (
                &$result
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

                $result = $data['product_ids'];
            }
        );

        return $result;
    }
}
