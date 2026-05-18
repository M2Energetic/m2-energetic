<?php

declare(strict_types=1);

// TODO: duplicate and use in scheduler, remove from here

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;

class IsColdRequestProvider
{
    /**
     * @var CacheFrontendPool
     */
    private $cacheFrontendPool;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        CacheFrontendPool $cacheFrontendPool,
        ConfigProvider $configProvider
    ) {
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->energeticConfigProvider = $configProvider;
    }

    /**
     * @param int $productId
     *
     * @return bool
     */
    public function provide($productId)
    {
        $cacheIdPrefix = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_ID_PREFIX);
        foreach ($this->cacheFrontendPool as $cacheFrontend) {
            if ($cacheFrontend->getBackend()->getIdsMatchingTags(["{$cacheIdPrefix}CAT_P_{$productId}"])) {
                return false;
            }
        }

        return true;
    }
}
