<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Locale\Resolver as LocaleResolver;
use Magento\Store\Model\StoreManagerInterface;
use Energetic\M2Energetic\Api\CollectMetadataInterface;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\UrlRequesterMetadataInterface;
use Energetic\M2Energetic\Traits\CollectTrait;
use Energetic\M2Energetic\Traits\DeferredDependenciesTrait;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SessionIdProvider;
use Psr\Log\LoggerInterface;

trait RequestAttributesTrait
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LocaleResolver
     */
    private $localeResolver;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var SessionIdProvider
     */
    private $energeticSessionIdProvider;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        StoreManagerInterface $storeManager,
        LocaleResolver $localeResolver,
        RemoteAddress $remoteAddress,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        SessionIdProvider $sessionIdProvider,
        LoggerInterface $logger
    ) {
        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
        $this->remoteAddress = $remoteAddress;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $sessionIdProvider;
        $this->logger = $logger;
    }

    private function setRequestAttributes(
        RequestInterface $request,
        string $fullActionName
    ) {
        if (self::FORWARD_MARK === $fullActionName) {
            return;
        }

        if (!in_array(
            $fullActionName,
            CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES,
            true
        )) {
            return;
        }

        if ($this->isCollect()) {
            if (!$this->energeticRegistry->get(RegistryMetadataInterface::IS_INTERNAL_REFRESH)) {
                $this->setRequestAttributesForCollect(
                    $request,
                    $fullActionName
                );
            }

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
     * @param RequestInterface $request
     * @param string $fullActionName
     *
     * @return void
     */
    private function setRequestAttributesForCollect(
        RequestInterface $request,
        string $fullActionName
    ) {
        $params = $request->getParams();
        unset($params[UrlRequesterMetadataInterface::COLLECT_CACHE_BYPASS_PARAM]);

        $website = $this->storeManager->getWebsite();
        $websiteId = (int) $website->getId();
        $websiteCode = $website->getCode();

        $productId = $this->getProductId($request, $params);

        $store = $this->storeManager->getStore();
        $storeId = (int) $store->getId();
        $storeCode = $store->getCode();

        // CurrentProductProvider is used only during logging or collect
        // pull it from deferred dependencies
        $currentProductData = $this->getCurrentProductProvider()->provide($storeId, $productId);
        // 'attribute_option_ids' is not used used in samples, only in logging
        unset($currentProductData['attribute_option_ids']);

        $requestAttributes = [
            'session_id' => $this->energeticSessionIdProvider->provide(),
            'date' => date('Y-m-d'),

            'client_ip' => $this->remoteAddress->getRemoteAddress(),

            'website_id' => $websiteId,
            'website_code' => $websiteCode,

            'store_id' => $storeId,
            'store_code' => $storeCode,

            'locale' => $this->localeResolver->getLocale(),

            // CurrentCustomerProvider is used only during collect
            // pull it from deferred dependencies
            'current_customer' => $this->getCurrentCustomerProvider()->provide(),

            'uri' => $request->getUri()->getPath(),
            'full_action_name' => $fullActionName,
            'params' => $params,

            // IsColdRequestProvider is used only during collect
            // pull it from deferred dependencies
            'is_cold_request' => $this->getIsColdRequestProvider()->provide($productId),
            // TODO: maybe some other request attributes, like accept-language headers?

            // CurrentProductProvider is used only during collect or logging
            // pull it from deferred dependencies
            'current_product' => $currentProductData,
        ];
        $this->energeticRegistry->set(
            RegistryMetadataInterface::REQUEST_ATTRIBUTES,
            $requestAttributes
        );
    }
}
