<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Locale\Resolver as LocaleResolver;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\DeferredDependenciesTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider;

class SetRequestAttributesOnPredispatch implements ObserverInterface
{
    use DeferredDependenciesTrait;

    const FULL_ACTION_NAME = 'catalog_product_view';
    const FORWARD_MARK = '__';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LocaleResolver
     */
    private $localeResolver;

    /**
     * @var SessionIdProvider
     */
    private $sessionIdProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider,
        StoreManagerInterface $storeManager,
        LocaleResolver $localeResolver,
        SessionIdProvider $sessionIdProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
        $this->sessionIdProvider = $sessionIdProvider;
    }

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

        if (self::FULL_ACTION_NAME !== $fullActionName) {
            return;
        }

        if ($this->isCollect()) {
            $this->setRequestAttributesForCollect(
                $request,
                $fullActionName
            );

            return;
        }

        // set simplified request attributes for normal requests
        $requestAttributes = [
            'full_action_name' => $fullActionName,
        ];
        $this->energeticRegistry->set(
            RegistryMetadataInterface::REQUEST_ATTRIBUTES,
            $requestAttributes
        );
    }

    /**
     * @return bool
     */
    private function isCollect()
    {
        return (bool) $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }

    /**
     * @param mixed $request
     * @param string $fullActionName
     *
     * @return void
     */
    private function setRequestAttributesForCollect(
        $request,
        $fullActionName
    ) {
        $params = $request->getParams();

        $productId = $params['id'];
        $storeId = (int) $this->storeManager->getStore()->getId();

        // CurrentCustomerProvider is used only during collect
        // pull it from deferred dependencies
        $currentCustomerData = $this->getCurrentCustomerProvider()->provide();

        $requestAttributes = [
            'session_id' => $this->sessionIdProvider->provide(),
            'date' => date('Y-m-d'),
            'client_ip' => $request->getServerValue('REMOTE_ADDR'),
            'website_id' => (int) $this->storeManager->getWebsite()->getId(),
            'store_id' => $storeId,
            'locale' => $this->localeResolver->getLocale(),
            'customer_id' => $currentCustomerData['customer_id'],
            'customer_group_id' => $currentCustomerData['customer_group_id'],
            'customer_email' => $currentCustomerData['customer_email'],
            'uri' => $request->getUri()->getPath(),
            'full_action_name' => $fullActionName,
            'params' => $params,

            // IsColdRequestProvider is used only during collect
            // pull it from deferred dependencies
            'is_cold_request' => $this->getIsColdRequestProvider()->provide($productId),
            // TODO: maybe some other request attributes, like accept-language headers?

            // CurrentProductProvider is used only during collect or logging
            // pull it from deferred dependencies
            'current_product' => $this->getCurrentProductProvider()->provide($storeId, $productId),
        ];
        $this->energeticRegistry->set(
            RegistryMetadataInterface::REQUEST_ATTRIBUTES,
            $requestAttributes
        );
    }
}
