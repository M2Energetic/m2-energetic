<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\UrlRequesterTrait;

class HomepageProductIdsProvider
{
    use CollectTrait;
    use UrlRequesterTrait;

    private const BLOCK_HTML_CACHE_TAG = 'BLOCK_HTML';
    private const PRODUCT_CACHE_TAG_PATTERN = '/(?:^|_)CAT_P_([1-9][0-9]*)$/i';

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var CacheFrontendPool
     */
    private $cacheFrontendPool;

    public function __construct(
        CacheFrontendPool $cacheFrontendPool,
        EnergeticRegistry $energeticRegistry
    ) {
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->energeticRegistry = $energeticRegistry;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * Flush all caches, request the homepage (cold), then inspect cache
     * metadata for CAT_P_* tags and extract product IDs found on the homepage.
     *
     * The implementation deliberately uses Magento/Zend public cache APIs
     * instead of Redis internals. It works with both legacy Redis backends
     * (Magento 2.2.x / Cm_Cache_Backend_Redis) and the Symfony cache adapter
     * used by newer Magento versions.
     *
     * @param int $storeId
     *
     * @return int[]
     */
    public function provide($storeId)
    {
        // 1. Flush all caches and request the homepage (cold) to populate
        //    block_html cache tags.
        $this->flushAndPrepareCaches(
            $storeId,
            '',    // $path – empty; cold request uses homepage URL anyway
            '',    // $fullActionName – homepage is not a product view
            null,  // $customerId – generic warm-up, not customer-specific
            true,  // $isColdRequest
            false, // $isInternalRefresh
            false  // $isDebug
        );

        // 2. Scan block_html cache metadata through the low-level frontend API.
        //    Magento's block_html cache type is represented by the BLOCK_HTML
        //    tag. Using it keeps the scan backend-agnostic and avoids Redis
        //    internals while still limiting inspected cache IDs to block cache.
        $productIds = [];
        foreach ($this->cacheFrontendPool as $cacheFrontend) {
            $productIds = array_merge(
                $productIds,
                $this->getProductIdsFromCacheFrontend($cacheFrontend)
            );
        }

        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        sort($productIds, SORT_NUMERIC);

        return $productIds;
    }

    /**
     * @param mixed $cacheFrontend
     *
     * @return int[]
     */
    private function getProductIdsFromCacheFrontend($cacheFrontend)
    {
        $lowLevelFrontend = $this->getLowLevelCacheFrontend($cacheFrontend);
        if (!$this->supportsCacheMetadataScan($lowLevelFrontend)) {
            return [];
        }

        $cacheIds = $this->getCacheIdsMatchingBlockHtmlTag($lowLevelFrontend);
        $productIds = [];

        foreach ($cacheIds as $cacheId) {
            $metadata = $this->getCacheMetadata($lowLevelFrontend, $cacheId);
            if (!$metadata || !isset($metadata['tags']) || !is_array($metadata['tags'])) {
                continue;
            }

            foreach ($metadata['tags'] as $tag) {
                $productId = $this->extractProductIdFromCacheTag($tag);
                if (null !== $productId) {
                    $productIds[] = $productId;
                }
            }
        }

        return $productIds;
    }

    /**
     * @param mixed $cacheFrontend
     *
     * @return mixed
     */
    private function getLowLevelCacheFrontend($cacheFrontend)
    {
        if (method_exists($cacheFrontend, 'getLowLevelFrontend')) {
            return $cacheFrontend->getLowLevelFrontend();
        }

        return $cacheFrontend;
    }

    /**
     * @param mixed $lowLevelFrontend
     *
     * @return bool
     */
    private function supportsCacheMetadataScan($lowLevelFrontend)
    {
        return is_object($lowLevelFrontend)
            && method_exists($lowLevelFrontend, 'getIdsMatchingTags')
            && method_exists($lowLevelFrontend, 'getMetadatas');
    }

    /**
     * @param mixed $lowLevelFrontend
     *
     * @return string[]
     */
    private function getCacheIdsMatchingBlockHtmlTag($lowLevelFrontend)
    {
        try {
            $cacheIds = $lowLevelFrontend->getIdsMatchingTags([self::BLOCK_HTML_CACHE_TAG]);
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($cacheIds) ? $cacheIds : [];
    }

    /**
     * @param mixed $lowLevelFrontend
     * @param string $cacheId
     *
     * @return array|null
     */
    private function getCacheMetadata($lowLevelFrontend, $cacheId)
    {
        try {
            $metadata = $lowLevelFrontend->getMetadatas($cacheId);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($metadata) ? $metadata : null;
    }

    /**
     * @param mixed $tag
     *
     * @return int|null
     */
    private function extractProductIdFromCacheTag($tag)
    {
        if (!is_string($tag)) {
            return null;
        }

        if (!preg_match(self::PRODUCT_CACHE_TAG_PATTERN, $tag, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }
}
