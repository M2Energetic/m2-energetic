<?php

declare(strict_types=1);

// TODO: duplicate and use in scheduler

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;

class IsColdRequestProvider
{
    use DeferredAssertTrait;

    /**
     * @var CacheFrontendPool
     */
    private $cacheFrontendPool;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        CacheFrontendPool $cacheFrontendPool,
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;

        // TODO: reenable when IsColdRequestProvider is removed
        // from Trigger (as a dependency)
        // phpcs:disable Magento2.Security.InsecureFunction.Found
        // assert(
        //     $this->isCollect(),
        //     'Should only be used when collect'
        // );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $productId
     *
     * @return bool
     */
    public function provide($productId)
    {
        // TODO: get rid of foreach (if possible)
        foreach ($this->cacheFrontendPool as $cacheFrontend) {
            if ($cacheFrontend->getLowLevelFrontend()->getIdsMatchingTags(["CAT_P_{$productId}"])) {
                return false;
            }
        }

        return true;
    }
}
