<?php

declare(strict_types=1);

// TODO: duplicate and use in scheduler

namespace Energetic\M2Energetic\Provider;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;
use Energetic\M2Energetic\Model\Registry;

class IsColdRequestProvider
{
    use DeferredAssertTrait;

    private const TEST_CACHE_IDS_LIMIT = 3;

    /**
     * @var CacheFrontendPool
     */
    private $cacheFrontendPool;

    public function __construct(
        CacheFrontendPool $cacheFrontendPool,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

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
        $tag = 'CAT_P_' . (int) $productId;

        // TODO: get rid of foreach (if possible)
        foreach ($this->cacheFrontendPool as $cacheFrontend) {
            $lowLevelFrontend = $cacheFrontend->getLowLevelFrontend();
            $ids = $lowLevelFrontend->getIdsMatchingTags([$tag]);

            foreach (array_slice($ids, 0, self::TEST_CACHE_IDS_LIMIT) as $id) {
                if ($this->cacheEntryExists($cacheFrontend, $lowLevelFrontend, $id)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param mixed $cacheFrontend
     * @param mixed $lowLevelFrontend
     * @param string $id
     *
     * @return bool
     */
    private function cacheEntryExists($cacheFrontend, $lowLevelFrontend, $id)
    {
        if (false !== $cacheFrontend->test($id)) {
            return true;
        }

        $prefix = $lowLevelFrontend->getOption('cache_id_prefix');
        if ($prefix && 0 === strpos($id, $prefix)) {
            return false !== $cacheFrontend->test(substr($id, strlen($prefix)));
        }

        return false;
    }
}
