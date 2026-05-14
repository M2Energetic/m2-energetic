<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Customer\Model\Session as CustomerSession;

/**
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 */
class CurrentCustomerProvider
{
    /**
     * @var CustomerSession
     */
    private $customerSession;

    public function __construct(
        CustomerSession $customerSession
    ) {
        $this->customerSession = $customerSession;
    }

    /**
     * @return array
     */
    public function provide()
    {
        $isLoggedIn = $this->customerSession->isLoggedIn();

        return [
            'customer_id' => $isLoggedIn ? (int) $this->customerSession->getCustomerId() : null,
            'customer_group_id' => $isLoggedIn ? (int) $this->customerSession->getCustomerGroupId() : null,
            'customer_email' => $isLoggedIn ? $this->customerSession->getCustomerDataObject()->getEmail() : null,
        ];
    }
}
