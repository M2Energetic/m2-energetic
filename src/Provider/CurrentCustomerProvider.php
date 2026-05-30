<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Customer\Model\Session as CustomerSession;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;

/**
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 */
class CurrentCustomerProvider
{
    use DeferredAssertTrait;

    /**
     * @var CustomerSession
     */
    private $customerSession;

    public function __construct(
        CustomerSession $customerSession,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->customerSession = $customerSession;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @return array
     */
    public function provide()
    {
        $isLoggedIn = $this->customerSession->isLoggedIn();

        return [
            'entity_id' => $isLoggedIn ? (int) $this->customerSession->getCustomerId() : null,
            'customer_group_id' => $isLoggedIn ? (int) $this->customerSession->getCustomerGroupId() : null,
            'email' => $isLoggedIn ? $this->customerSession->getCustomerDataObject()->getEmail() : null,
        ];
    }
}
