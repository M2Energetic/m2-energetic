<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class HomePageUrlProvider
{
    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    public function __construct(
        StoreManagerInterface $storeManager
    ) {
        $this->storeManager = $storeManager;
    }

    /**
     * @param int $storeId
     * @param bool $isFullUrl
     *
     * @return string
     */
    public function provide($storeId, $isFullUrl = false): string
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->storeManager->getStore($storeId);
        $isSecure = $store->isUrlSecure();

        $url = rtrim(
            $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $isSecure),
            '/'
        ) . '/';

        if ($isFullUrl) {
            return $url;
        }

        $baseParts = parse_url($url) ?: [];

        return $baseParts['path'];
    }
}
