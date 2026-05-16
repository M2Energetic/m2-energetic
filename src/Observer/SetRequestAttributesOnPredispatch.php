<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Locale\Resolver as LocaleResolver;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Provider\CurrentCustomerProvider;
use PCODE\M2Energetic\Provider\CurrentProductProvider;
use PCODE\M2Energetic\Provider\IsColdRequestProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider;

class SetRequestAttributesOnPredispatch implements ObserverInterface
{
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
     * @var IsColdRequestProvider
     */
    private $isColdRequestProvider;

    /**
     * @var SessionIdProvider
     */
    private $sessionIdProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider,
        StoreManagerInterface $storeManager,
        LocaleResolver $localeResolver,
        IsColdRequestProvider $isColdRequestProvider,
        SessionIdProvider $sessionIdProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
        $this->isColdRequestProvider = $isColdRequestProvider;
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

        // CurrentProductProvider is used only during collect or logging, hence ObjectManager usage
        $currentProductProvider = ObjectManager::getInstance()->get(CurrentProductProvider::class);
        $currentProductData = $currentProductProvider->provide($storeId, $productId);

        // CurrentCustomerProvider is used only during collect, hence ObjectManager usage
        $currentCustomerProvider = ObjectManager::getInstance()->get(CurrentCustomerProvider::class);
        $currentCustomerData = $currentCustomerProvider->provide();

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
            'is_cold_request' => $this->isColdRequestProvider->provide($productId),
            // TODO: maybe some other request attributes, like accept-language headers?
            'current_product' => $currentProductData,
        ];
        $this->energeticRegistry->set(
            RegistryMetadataInterface::REQUEST_ATTRIBUTES,
            $requestAttributes
        );
    }
}
