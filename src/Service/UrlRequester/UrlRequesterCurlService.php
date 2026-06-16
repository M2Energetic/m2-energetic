<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Service\UrlRequester;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\EnergeticHeaderMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Session\SaveHandlerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterServiceInterface;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider as EnergeticSessionIdProvider;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Traits\UrlRequesterTrait;

class UrlRequesterCurlService implements UrlRequesterServiceInterface
{
    use DeferredAssertTrait;
    use UrlRequesterTrait;

    /**
     * @var State
     */
    private $appState;

    /**
     * @var SaveHandlerInterface
     */
    private $sessionSaveHandler;

    /**
     * @var CustomerRepositoryInterface
     */
    private $customerRepository;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var EnergeticSessionIdProvider
     */
    private $energeticSessionIdProvider;

    public function __construct(
        State $appState,
        SaveHandlerInterface $sessionSaveHandler,
        CustomerRepositoryInterface $customerRepository,
        StoreManagerInterface $storeManager,
        EnergeticConfigProvider $energeticConfigProvider,
        EnergeticSessionIdProvider $energeticSessionIdProvider
    ) {
        $this->appState = $appState;
        $this->sessionSaveHandler = $sessionSaveHandler;
        $this->customerRepository = $customerRepository;
        $this->storeManager = $storeManager;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $energeticSessionIdProvider;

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
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
     * @param bool $isInternalRefresh
     * @param bool $isDebug
     *
     * @return array
     */
    public function execute(
        $storeId,
        $path,
        $fullActionName,
        $customerId = null,
        $isColdRequest = false,
        $isInternalRefresh = false,
        $isDebug = false
    ) {
        try {
            $this->appState->setAreaCode(UrlRequesterMetadataInterface::AREA_FRONTEND);
        // phpcs:disable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
        } catch (LocalizedException $e) {
            // phpcs:enable CodingStandards.CodeAnalysis.EmptyBlock.DetectedCatch
            // area already set
        }

        $this->storeManager->setCurrentStore($storeId);

        $this->flushAndPrepareCaches(
            $storeId,
            $path,
            $fullActionName,
            $customerId,
            $isColdRequest,
            $isInternalRefresh,
            $isDebug
        );

        $collectRequestId = $this->energeticSessionIdProvider->provide();
        $headers = [];
        $headers = array_merge(
            $headers,
            $this->prepareRequest(
                $fullActionName,
                $collectRequestId,
                $isInternalRefresh
            )
        );

        if (null !== $customerId) {
            $headers = array_merge(
                $headers,
                $this->emulateCustomerLogin($customerId)
            );
        }

        return $this->doRequest(
            $storeId,
            $path,
            $headers,
            $isDebug,
            $collectRequestId,
            $isInternalRefresh
        );
    }

    /**
     * @param string $fullActionName
     * @param string $sessionId
     * @param bool $isInternalRefresh
     *
     * @return array headers to set
     */
    private function prepareRequest(
        $fullActionName,
        $sessionId,
        $isInternalRefresh
    ) {
        $energeticHeader = $this->generateEnergeticHeader(
            EnergeticHeaderMetadataInterface::MODE_COLLECT,
            $fullActionName,
            $sessionId,
            $isInternalRefresh
        );

        return [
            $energeticHeader,
        ];
    }

    /**
     * @param int $customerId
     *
     * @return array headers to set
     */
    private function emulateCustomerLogin($customerId)
    {
        $customer = $this->findCustomerById($customerId);
        $sessionName = session_name() ?: 'PHPSESSID';
        $sessionId = bin2hex(random_bytes(16));
        $customerSessionData = [
            'customer_id' => (int) $customer->getId(),
            'customer_group_id' => (int) $customer->getGroupId(),
        ];
        $sessionData = $this->encodeSessionData(
            [
                'customer' => $customerSessionData,
                $this->getWebsiteCustomerSessionNamespace() => $customerSessionData,
            ]
        );

        $this->writeCustomerSessionData($sessionId, $sessionData);

        $cookieHeader = 'Cookie: ' . $sessionName . '=' . $sessionId . ';';

        return [
            $cookieHeader,
        ];
    }

    /**
     * @return string
     */
    private function getWebsiteCustomerSessionNamespace()
    {
        return 'customer_' . $this->storeManager->getWebsite()->getCode();
    }

    /**
     * @param string $sessionId
     * @param string $sessionData
     *
     * @return void
     */
    private function writeCustomerSessionData($sessionId, $sessionData)
    {
        $sessionConfig = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::PHP_SESSION_CONFIG);
        if ('files' === ($sessionConfig['save_handler'] ?? null)) {
            $this->writeCustomerSessionFile($sessionId, $sessionData, $sessionConfig);
            return;
        }

        if (!$this->sessionSaveHandler->write($sessionId, $sessionData)) {
            throw new \RuntimeException('Magento did not write customer session data.');
        }
    }

    /**
     * @param string $sessionId
     * @param string $sessionData
     * @param array $sessionConfig
     *
     * @return void
     */
    private function writeCustomerSessionFile($sessionId, $sessionData, $sessionConfig)
    {
        $savePath = $sessionConfig['save_path'] ?? '';
        if (!is_dir($savePath) && defined('BP')) {
            $savePath = BP . '/var/session';
        }

        if (!is_dir($savePath)) {
            throw new \RuntimeException('Magento session save path does not exist: ' . $savePath);
        }

        $sessionFile = rtrim($savePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
        if (false === file_put_contents($sessionFile, $sessionData, LOCK_EX)) {
            throw new \RuntimeException('Magento did not write customer session data.');
        }
    }

    /**
     * @param array $sessionData
     *
     * @return string
     */
    private function encodeSessionData($sessionData)
    {
        $encoded = '';
        foreach ($sessionData as $key => $value) {
            $encoded .= $key . '|' . serialize($value);
        }

        return $encoded;
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param array $headers
     * @param bool $isDebug
     * @param string $collectRequestId
     * @param bool $isInternalRefresh
     *
     * @return array
     */
    private function doRequest(
        $storeId,
        $path,
        $headers,
        $isDebug,
        $collectRequestId,
        $isInternalRefresh
    ) {
        $url = $this->buildUrl($storeId, $path, $collectRequestId);
        $curl = curl_init($url);
        if (false === $curl) {
            throw new \RuntimeException('Failed to initialize cURL request.');
        }

        $curlResolve = $this->prepareCurlResolve($url);
        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => UrlRequesterMetadataInterface::INTERNAL_REFRESH_PROCESS_TIMEOUT,
            CURLOPT_USERAGENT => 'M2Energetic',
        ];
        if (count($curlResolve) > 0) {
            $curlOptions[CURLOPT_RESOLVE] = $curlResolve;
        }

        curl_setopt_array($curl, $curlOptions);

        if ($isDebug) {
            $this->writeDebugOutput($isInternalRefresh ? 'Making internal refresh request:' : 'Making request:');
            $this->writeDebugOutput($this->formatCurlCommand($url, $headers, $curlResolve));
        }

        $html = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (false === $html) {
            $error = curl_error($curl);
            $this->closeCurl($curl);

            throw new \RuntimeException(
                sprintf(
                    'Failed to request url "%s" using cURL. Error: %s',
                    $url,
                    $error
                )
            );
        }

        $this->closeCurl($curl);

        return $this->makeRequestResult($status, $html);
    }

    /**
     * @param string $message
     *
     * @return void
     */
    private function writeDebugOutput($message)
    {
        file_put_contents('php://stderr', $message . PHP_EOL);
    }

    /**
     * @param resource $curl
     *
     * @return void
     */
    private function closeCurl($curl)
    {
        if (PHP_VERSION_ID < 80000) {
            curl_close($curl);
        }
    }

    /**
     * Builds cURL host resolution overrides for an unresolved URL host.
     *
     * @param string $url
     *
     * @return array
     */
    private function prepareCurlResolve($url)
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || false !== gethostbynamel($host)) {
            return [];
        }

        $resolvedParentHost = $this->findResolvableParentHost($host);
        if (null === $resolvedParentHost) {
            return [];
        }

        $resolvedParentHostAddresses = gethostbynamel($resolvedParentHost);
        if (false === $resolvedParentHostAddresses || count($resolvedParentHostAddresses) === 0) {
            return [];
        }

        return [
            sprintf(
                '%s:%d:%s',
                $host,
                $this->resolveUrlPort($url),
                $resolvedParentHostAddresses[0]
            ),
        ];
    }

    /**
     * @param string $host
     *
     * @return string|null
     */
    private function findResolvableParentHost($host)
    {
        $parts = explode('.', $host);
        while (count($parts) > 2) {
            array_shift($parts);
            $candidate = implode('.', $parts);
            if (false !== gethostbynamel($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param string $url
     *
     * @return int
     */
    private function resolveUrlPort($url)
    {
        $port = parse_url($url, PHP_URL_PORT);
        if (is_int($port)) {
            return $port;
        }

        return parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443;
    }

    /**
     * @param string $url
     * @param array $headers
     * @param array $curlResolve
     *
     * @return string
     */
    private function formatCurlCommand($url, $headers, $curlResolve)
    {
        $command = [
            'curl',
            '--request',
            'GET',
            '--compressed',
            '--location',
            '--max-redirs',
            '5',
            '--max-time',
            (string) UrlRequesterMetadataInterface::INTERNAL_REFRESH_PROCESS_TIMEOUT,
            '--user-agent',
            'M2Energetic',
        ];

        foreach ($headers as $header) {
            $command[] = '--header';
            $command[] = $header;
        }

        foreach ($curlResolve as $resolve) {
            $command[] = '--resolve';
            $command[] = $resolve;
        }

        $command[] = $url;

        $parts = [];
        foreach ($command as $index => $argument) {
            if (0 === $index) {
                $parts[] = $argument;
                continue;
            }

            $parts[] = escapeshellarg($argument);
        }

        return implode(' ', $parts);
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $collectRequestId
     *
     * @return string
     */
    private function buildUrl($storeId, $path, $collectRequestId)
    {
        $store = $this->storeManager->getStore($storeId);
        $isSecure = $store->isUrlSecure();
        $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $isSecure);
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        $separator = false === strpos($url, '?') ? '?' : '&';

        return $url . $separator
            . UrlRequesterMetadataInterface::COLLECT_CACHE_BYPASS_PARAM
            . '='
            . rawurlencode($collectRequestId);
    }

    /**
     * @param int $customerId
     *
     * @return CustomerInterface
     */
    function findCustomerById($customerId)
    {
        return $this->customerRepository->getById($customerId);
    }
}
