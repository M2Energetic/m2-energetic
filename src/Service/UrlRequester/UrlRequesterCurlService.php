<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Service\UrlRequester;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\State;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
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
     * @var CustomerSession
     */
    private $customerSession;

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
        CustomerSession $customerSession,
        CustomerRepositoryInterface $customerRepository,
        StoreManagerInterface $storeManager,
        EnergeticConfigProvider $energeticConfigProvider,
        EnergeticSessionIdProvider $energeticSessionIdProvider
    ) {
        $this->appState = $appState;
        $this->customerSession = $customerSession;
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

        $this->flushAndPrepareCaches(
            $storeId,
            $path,
            $fullActionName,
            $customerId,
            $isColdRequest,
            $isInternalRefresh,
            $isDebug
        );

        $headers = [];
        $headers = array_merge(
            $headers,
            $this->prepareRequest(
                $fullActionName,
                $this->energeticSessionIdProvider->provide(),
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
            $isDebug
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
            UrlRequesterMetadataInterface::MODE_COLLECT,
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
        $this->customerSession->setCustomerDataAsLoggedIn($customer);

        $sessionName = $this->customerSession->getName() ?: session_name();
        $sessionId = $this->customerSession->getSessionId();
        if ($sessionId === '') {
            throw new \RuntimeException('Magento did not create customer session id.');
        }
        $this->customerSession->writeClose();

        $cookieHeader = 'Cookie: ' . $sessionName . '=' . $sessionId . ';' . ' XDEBUG_SESSION=XDEBUG_ECLIPSE;';

        return [
            $cookieHeader,
        ];
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param array $headers
     * @param bool $isDebug
     *
     * @return array
     */
    private function doRequest(
        $storeId,
        $path,
        $headers,
        $isDebug
    ) {
        $url = $this->buildUrl($storeId, $path);
        $curl = curl_init($url);
        if (false === $curl) {
            throw new \RuntimeException('Failed to initialize cURL request.');
        }

        curl_setopt_array(
            $curl,
            [
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_ENCODING => '',
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => UrlRequesterMetadataInterface::INTERNAL_REFRESH_PROCESS_TIMEOUT,
                CURLOPT_USERAGENT => 'M2Energetic',
            ]
        );

        if ($isDebug) {
            echo 'Making request:' . PHP_EOL;
            echo $this->formatCurlCommand($url, $headers) . PHP_EOL;
        }

        $html = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (false === $html) {
            $error = curl_error($curl);
            curl_close($curl);

            throw new \RuntimeException(
                sprintf(
                    'Failed to request url "%s" using cURL. Error: %s',
                    $url,
                    $error
                )
            );
        }

        curl_close($curl);

        return $this->makeRequestResult($status, $html);
    }

    /**
     * @param string $url
     * @param array $headers
     *
     * @return string
     */
    private function formatCurlCommand($url, $headers)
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
     *
     * @return string
     */
    private function buildUrl($storeId, $path)
    {
        $store = $this->storeManager->getStore($storeId);
        $isSecure = $store->isUrlSecure();
        $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $isSecure);

        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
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
