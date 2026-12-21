<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider\Payload;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Model\Registry as EnergeticRegistry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\Payload\BasePayloadProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class AutoProductsPayloadProvider
{
    use DeferredAssertTrait;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var BasePayloadProvider
     */
    private $basePayloadProvider;

    public function __construct(
        EnergeticRegistry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        BasePayloadProvider $basePayloadProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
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
     * @param int $storeId
     * @param string $productType
     * @param int $limit
     * @param int|null $seed
     * @param array $excludeProductIDs
     * @param int[] $excludeLinkProductIds
     *
     * @return array
     */
    public function provide(
        $storeId,
        $productType,
        $limit,
        $seed,
        $excludeProductIDs,
        $excludeLinkProductIds
    ) {
        // TODO: cache ->energeticConfigProvider->getConfig() in redis?
        $connectionsConfig = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::CONNECTIONS_CONFIG
        );
        $mysqlConnectionConfig = $connectionsConfig['mysql'];

        return array_merge(
            $this->basePayloadProvider->provide(
                $mysqlConnectionConfig,
                $storeId
            ),
            [
                // config
                'product_type' => $productType, // required
                'limit' => $limit, // required
                'seed' => $seed, // required
                'exclude_product_ids' => $excludeProductIDs, // required
                'exclude_link_product_ids' => $excludeLinkProductIds, // required
            ]
        );
    }
}
