<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider\Payload;

use Magento\Store\Api\Data\StoreInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class AutoProductsPayloadProvider
{
    use DeferredAssertTrait;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var BasePayloadProvider
     */
    private $basePayloadProvider;

    public function __construct(
        ConfigProvider $energeticConfigProvider,
        BasePayloadProvider $basePayloadProvider
    ) {
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->basePayloadProvider = $basePayloadProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param StoreInterface $store
     * @param string $productType
     * @param int $limit
     * @param int|null $seed
     * @param array $excludeProductIDs
     *
     * @return array
     */
    public function provide(
        $store,
        $productType,
        $limit,
        $seed,
        $excludeProductIDs,
    ) {
        // TODO: cache ->energeticConfigProvider->getConfig() in redis?
        $connectionsConfig = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::CONNECTIONS_CONFIG
        );
        $mysqlConnectionConfig = $connectionsConfig['mysql'];

        return array_merge(
            $this->basePayloadProvider->provide(
                $mysqlConnectionConfig,
                $store
            ),
            [
                // config
                'product_type' => $productType, // required
                'limit' => $limit, // required
                'seed' => $seed, // required
                'exclude_product_ids' => $excludeProductIDs, // required
            ]
        );
    }
}
