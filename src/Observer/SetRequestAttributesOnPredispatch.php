<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Traits\RequestAttributesTrait;

class SetRequestAttributesOnPredispatch implements ObserverInterface
{
    use RequestAttributesTrait;

    /**
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            return;
        }

        $request = $observer->getRequest();
        $method = $request->getMethod();
        if ('GET' !== $method) {
            return;
        }

        $fullActionName = $request->getFullActionName();
        if (self::FORWARD_MARK === $fullActionName) {
            return;
        }

        $this->setRequestAttributes($request, $fullActionName);
    }

    /**
     * @param RequestInterface $request
     * @param array $params
     *
     * @return int
     */
    private function getProductId(
        RequestInterface $request,
        array $params
    ) {
        return (int)($params['id']);
    }
}
