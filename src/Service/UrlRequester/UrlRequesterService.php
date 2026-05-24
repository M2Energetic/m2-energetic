<?php

declare(strict_types=1);

// phpcs:disable Magento2.Security.Superglobal.SuperglobalUsageWarning
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Service\UrlRequester;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\FrontControllerInterface as FrontController;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\State;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Event\Manager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Provider\HomePageUrlProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider as EnergeticSessionIdProvider;
use PCODE\M2Energetic\Service\FlushCachesService;
use PCODE\M2Energetic\Service\UrlFetcherService;
use PCODE\M2Energetic\Traits\StatsTrait;

class UrlRequesterService
{
    use StatsTrait;

    private const SERVER_IP = '99.99.99.1';
    private const REMOTE_IP = '99.99.99.99';
    private const AREA_FRONTEND = 'frontend';
    private const INTERNAL_REFRESH_PROCESS_TIMEOUT = 60;
    private const HTML_MAX_CHARS = 2 * 1024; // 2kB

    /**
     * @var State
     */
    private $appState;

    /**
     * @var FrontController
     */
    private $frontController;

    /**
     * @var HttpRequest
     */
    private $request;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ObjectManagerInterface
     */
    private $objectManager;

    /**
     * @var ConfigLoaderInterface
     */
    private $configLoader;

    /**
     * @var HttpFactory
     */
    private $responseFactory;

    /**
     * @var Manager
     */
    private $eventManager;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var EnergeticSessionIdProvider
     */
    private $energeticSessionIdProvider;

    /**
     * @var HomePageUrlProvider
     */
    private $homePageUrlProvider;

    /**
     * @var FlushCachesService
     */
    private $flushCachesService;

    /**
     * @var UrlFetcherService
     */
    private $urlFetcherService;

    public function __construct(
        State $appState,
        FrontController $frontController,
        HttpRequest $request,
        StoreManagerInterface $storeManager,
        ObjectManagerInterface $objectManager,
        ConfigLoaderInterface $configLoader,
        HttpFactory $responseFactory,
        Manager $eventManager,
        EnergeticRegistry $energeticRegistry,
        EnergeticConfigProvider $energeticConfigProvider,
        EnergeticSessionIdProvider $energeticSessionIdProvider,
        HomePageUrlProvider $homePageUrlProvider,
        FlushCachesService $flushCachesService,
        UrlFetcherService $urlFetcherService
    ) {
        $this->appState = $appState;
        $this->frontController = $frontController;
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->objectManager = $objectManager;
        $this->configLoader = $configLoader;
        $this->responseFactory = $responseFactory;
        $this->eventManager = $eventManager;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $energeticSessionIdProvider;
        $this->homePageUrlProvider = $homePageUrlProvider;
        $this->flushCachesService = $flushCachesService;
        $this->urlFetcherService = $urlFetcherService;
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
     * @param bool $isInternalRefresh
     *
     * @return array
     */
    public function execute(
        $storeId,
        $path,
        $fullActionName,
        $customerId = null,
        $isColdRequest = false,
        $isInternalRefresh = false
    ) {
        $this->setIsCollect($fullActionName);

        if ($isInternalRefresh) {
            $this->energeticRegistry->set(RegistryMetadataInterface::IS_INTERNAL_REFRESH, true);
        }

        try {
            $this->appState->setAreaCode(self::AREA_FRONTEND);
        // phpcs:disable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
        } catch (LocalizedException $e) {
            // phpcs:enable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
            // area already set
        }

        // ensure frontend DI configuration is loaded (adds router list etc.)
        $this->objectManager->configure(
            $this->configLoader->load('frontend')
        );

        $this->flushCachesService->execute();
        if (!$isInternalRefresh) {
            $this->internalRefresh(
                $storeId,
                $isColdRequest ?
                    $this->homePageUrlProvider->provide($storeId)
                    : $path,
                $fullActionName,
                $customerId
            );
        }

        $this->prepareRequest($storeId, $path);

        $this->initializeStats();
        $this->setEnergeticSessionId(); // only for stats purposes
        if (null !== $customerId) {
            $this->emulateCustomerLogin($customerId);
        }

        return $this->doRequest();
    }

    /**
     * @param int $storeId
     * @param string $path
     *
     * @return void
     */
    private function prepareRequest($storeId, $path)
    {
        // ensure correct store
        $this->storeManager->setCurrentStore($storeId);
        $baseUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        $baseParts = parse_url($baseUrl) ?: [];
        $scheme = $baseParts['scheme'] ?? 'http';
        $host = $baseParts['host'] ?? 'localhost';
        $port = $baseParts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $hostWithPort = $port
            && !in_array($port, [80, 443], true)
                ? $host . ':' . $port
                : $host;

        $this->request->setMethod('GET');
        $this->request->setRequestUri($path);
        $this->request->setPathInfo($path);
        $fullUrl = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        $this->request->setUri($fullUrl);

        // emulate basic server data so downstream checks (host/scheme) pass
        $server = $this->request->getServer();
        $server->set('HTTP_HOST', $hostWithPort);
        $server->set('SERVER_NAME', $host);
        $server->set('SERVER_PORT', (string)$port);
        $server->set('REQUEST_SCHEME', $scheme);
        $server->set('HTTPS', $scheme === 'https' ? 'on' : '');
        $server->set('HTTP_X_FORWARDED_PROTO', $scheme);
        $server->set('HTTP_X_FORWARDED_FOR', self::REMOTE_IP);
        $server->set('REMOTE_ADDR', self::REMOTE_IP);
        $server->set('HTTP_USER_AGENT', 'M2Energetic');
        // if you need GET params:
        // $this->request->setQueryValue('foo', 'bar');

        // populate $_SERVER
        $_SERVER['SERVER_NAME'] = $host;
        $_SERVER['SERVER_ADDR'] = self::SERVER_IP;
    }

    /**
     * @return array
     */
    private function doRequest()
    {
        $result = $this->frontController->dispatch($this->request);

        // normalize to ResponseInterface so we can read status/body
        if ($result instanceof ResponseInterface) {
            $response = $result;
        // @phpstan-ignore-next-line
        } elseif ($result instanceof ResultInterface) {
            $response = $this->responseFactory->create();
            $result->renderResult($response);
        // @phpstan-ignore-next-line
        } else {
            $response = null;
        }

        $eventParams = [
            'request' => $this->request,
            'response' => $response,
        ];
        $this->eventManager->dispatch(
            'controller_front_send_response_before',
            $eventParams
        );

        // @phpstan-ignore-next-line
        if ($response) {
            // @phpstan-ignore-next-line
            $html = $response->getBody() ?? (string) $result;
        } else {
            $html = (string) $result;
        }
        // @phpstan-ignore-next-line
        $status = $response
            ? ($response->getHttpResponseCode() ?: $response->getStatusCode())
            : 'n/a';

        return [
            'status' => $status,
            'html_length' => strlen($html),
            'html' => substr($html, 0, self::HTML_MAX_CHARS),
        ];
    }

    /**
     * @param string $fullActionName
     *
     * @return void
     */
    private function setIsCollect($fullActionName)
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::IS_COLLECT,
            true
        );
        $this->energeticRegistry->set(
            RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME,
            $fullActionName
        );
    }

    /**
     * @return void
     */
    private function setEnergeticSessionId()
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::SESSION_ID,
            $this->energeticSessionIdProvider->provide()
        );
    }

    /**
     * @param int|null $customerId
     *
     * @return void
     */
    private function emulateCustomerLogin($customerId)
    {
        /** @var CustomerRepositoryInterface $customerRepository */
        $customerRepository = $this->objectManager->get(CustomerRepositoryInterface::class);

        /** @var CustomerSession $customerSession */
        $customerSession = $this->objectManager->get(CustomerSession::class);

        $customerSession->setCustomerDataAsLoggedIn(
            $customerRepository->getById((int)$customerId)
        );
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     *
     * @return void
     */
    private function internalRefresh(
        $storeId,
        $path,
        $fullActionName,
        $customerId
    ) {
        $this->urlFetcherService->execute(
            $storeId,
            $path,
            $fullActionName,
            $customerId,
            false,
            self::INTERNAL_REFRESH_PROCESS_TIMEOUT,
            true
        );
    }
}
