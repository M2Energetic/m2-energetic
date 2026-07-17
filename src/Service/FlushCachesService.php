<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use Magento\Framework\App\Cache\Frontend\Pool as CacheFrontendPool;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class FlushCachesService
{
    use DeferredAssertTrait;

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

        if (PHP_SAPI !== 'cli') {
            // phpcs:disable Magento2.Security.InsecureFunction.Found
            assert(
                $this->isCollect(),
                'Should only be used when collect'
            );
            // phpcs:enable Magento2.Security.InsecureFunction.Found
        }
    }

    /**
     * @return void
     */
    public function execute()
    {
        // TODO: remove
        // shell_exec('printf "FLUSHALL\r\n" | ncat 172.141.0.16 6379');
        // TODO: remove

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
