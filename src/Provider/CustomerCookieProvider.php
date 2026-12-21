<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace Energetic\M2Energetic\Provider;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Session\SaveHandlerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class CustomerCookieProvider
{
    use DeferredAssertTrait;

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

    public function __construct(
        SaveHandlerInterface $sessionSaveHandler,
        CustomerRepositoryInterface $customerRepository,
        StoreManagerInterface $storeManager,
        EnergeticConfigProvider $energeticConfigProvider
    ) {
        $this->sessionSaveHandler = $sessionSaveHandler;
        $this->customerRepository = $customerRepository;
        $this->storeManager = $storeManager;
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
     * @param int $customerId
     *
     * @return string cookie
     */
    public function provide($customerId)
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

        // Avoid Redis bot lifetime: the session generator must have a User-Agent.
        if (empty($_SERVER['HTTP_USER_AGENT'])) {
            $_SERVER['HTTP_USER_AGENT'] = 'M2Energetic';
        }

        $this->writeCustomerSessionData($sessionId, $sessionData);

        return 'Cookie: ' . $sessionName . '=' . $sessionId . ';';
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
     * @param int $customerId
     *
     * @return CustomerInterface
     */
    function findCustomerById($customerId)
    {
        return $this->customerRepository->getById($customerId);
    }
}
