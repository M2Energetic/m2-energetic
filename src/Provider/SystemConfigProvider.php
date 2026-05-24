<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;

class SystemConfigProvider
{
    use DeferredAssertTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var array|null
     */
    private $cache = null;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @return array
     */
    public function provide()
    {
        if (null === $this->cache) {
            $this->cache = [
                'product_metadata' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::PRODUCT_METADATA
                ),
                'cache_types' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::CACHE_TYPES
                ),
            ];
        }

        return $this->cache;
    }
}
