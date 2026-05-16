<?php

declare(strict_types=1);

// phpcs:disable Magento2.Security.Superglobal.SuperglobalUsageWarning

namespace PCODE\M2Energetic\Console\Command;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\FrontControllerInterface as FrontController;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\State;
use Magento\Framework\App\Response\HttpFactory;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Event\Manager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ProfileProductUrlCommand extends Command
{
    private const ARG_STORE_ID = 'store_id';
    private const ARG_PATH = 'path';
    private const OPTION_CUSTOMER_ID = 'customer-id';

    private const SERVER_IP = '99.99.99.1';
    private const REMOTE_IP = '99.99.99.99';
    private const AREA_FRONTEND = 'frontend';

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
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        State $appState,
        FrontController $frontController,
        HttpRequest $request,
        StoreManagerInterface $storeManager,
        ObjectManagerInterface $objectManager,
        ConfigLoaderInterface $configLoader,
        HttpFactory $responseFactory,
        Manager $eventManager,
        Registry $registry,
        ConfigProvider $configProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->appState = $appState;
        $this->frontController = $frontController;
        $this->request = $request;
        $this->storeManager = $storeManager;
        $this->objectManager = $objectManager;
        $this->configLoader = $configLoader;
        $this->responseFactory = $responseFactory;
        $this->eventManager = $eventManager;
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
    }

    /**
     * @return void
     */
    protected function configure()
    {
        $this->setName('energetic:profile:product:url')
            ->setDescription('Dispatch product URL internally and dump SQL queries');

        $this->addArgument(
            self::ARG_STORE_ID,
            InputArgument::REQUIRED,
            'Store ID, e.g. 2'
        );

        $this->addArgument(
            self::ARG_PATH,
            InputArgument::REQUIRED,
            'Request path, e.g. /my-product.html'
        );

        $this->addOption(
            self::OPTION_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID to emulate as logged in before dispatching the frontend request'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            return 0;
        }

        $storeId = (int) $input->getArgument(self::ARG_STORE_ID);
        $path = $input->getArgument(self::ARG_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);

        try {
            $this->appState->setAreaCode(self::AREA_FRONTEND);
        // phpcs:disable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            // phpcs:enable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
            // area already set
        }

        // ensure frontend DI configuration is loaded (adds router list etc.)
        $this->objectManager->configure($this->configLoader->load('frontend'));

        // ensure correct store
        $this->storeManager->setCurrentStore($storeId);
        $baseUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        $baseParts = parse_url($baseUrl) ?: [];
        $scheme = $baseParts['scheme'] ?? 'http';
        $host = $baseParts['host'] ?? 'localhost';
        $port = $baseParts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $hostWithPort = $port && !in_array($port, [80, 443], true) ? $host . ':' . $port : $host;

        // prepare fake HTTP request
        // path *must* match a normal frontend URL path (like what you type in browser)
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
        $server->set('HTTP_USER_AGENT', 'M2Energetic profile command');
        // if you need GET params:
        // $this->request->setQueryValue('foo', 'bar');

        // populate $_SERVER
        $_SERVER['SERVER_NAME'] = $host;
        $_SERVER['SERVER_ADDR'] = self::SERVER_IP;

        $this->setIsCollect();

        if (!$this->emulateCustomerLogin($customerId, $output)) {
            return 1;
        }

        // $this->setIsCollect();
        $result = $this->frontController->dispatch($this->request);

        // normalize to ResponseInterface so we can read status/body
        if ($result instanceof ResponseInterface) {
            $response = $result;
        } elseif ($result instanceof \Magento\Framework\Controller\ResultInterface) {
            $response = $this->responseFactory->create();
            $result->renderResult($response);
        } else {
            $response = null;
        }

        $eventParams = ['request' => $this->request, 'response' => $response];
        $this->eventManager->dispatch('controller_front_send_response_before', $eventParams);

        if ($response) {
            $html = $response->getBody() ?? (string) $result;
        } else {
            $html = (string) $result;
        }
        $status = $response
            ? ($response->getHttpResponseCode() ?: $response->getStatusCode())
            : 'n/a';

        if ($output->isVeryVerbose()) {
            $output->writeln('');
            $output->writeln('<comment>Response body:</comment>');
            $output->writeln((string)$html);
        }
        $output->writeln('<info>Response status:</info> ' . $status);
        $output->writeln('<info>Response length:</info> ' . strlen((string)$html));

        return 0;
    }

    /**
     * @return void
     */
    private function setIsCollect()
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::IS_COLLECT,
            true
        );
    }

    /**
     * @param string|null $customerId
     * @param OutputInterface $output
     * @return bool
     */
    private function emulateCustomerLogin($customerId, OutputInterface $output)
    {
        if ($customerId === null) {
            return true;
        }

        if (!ctype_digit((string)$customerId) || (int)$customerId <= 0) {
            $output->writeln('<error>Customer ID must be a positive integer.</error>');
            return false;
        }

        try {
            /** @var CustomerRepositoryInterface $customerRepository */
            $customerRepository = $this->objectManager->get(CustomerRepositoryInterface::class);
            /** @var CustomerSession $customerSession */
            $customerSession = $this->objectManager->get(CustomerSession::class);

            $customerSession->setCustomerDataAsLoggedIn(
                $customerRepository->getById((int)$customerId)
            );
        } catch (NoSuchEntityException $e) {
            $output->writeln('<error>Customer with ID ' . (int)$customerId . ' does not exist.</error>');
            return false;
        } catch (\Exception $e) {
            $output->writeln('<error>Could not emulate customer login: ' . $e->getMessage() . '</error>');
            return false;
        }

        $output->writeln('<info>Logged in customer:</info> ' . (int)$customerId);

        return true;
    }
}
