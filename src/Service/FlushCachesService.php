<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;

class FlushCachesService
{
    /**
     * @var CacheFrontendPool
     */
    private $cacheFrontendPool;

    public function __construct(
        CacheFrontendPool $cacheFrontendPool
    ) {
        $this->cacheFrontendPool = $cacheFrontendPool;
    }

    /**
     * @return void
     */
    public function execute()
    {
        foreach ($this->cacheFrontendPool as $cacheFrontend) {
            $backend = $cacheFrontend->getBackend();
            if (is_callable([$backend, 'clear'])) {
                $backend->clear();
            } else {
                $backend->clean(); // older Magento
            }
        }
    }
}
