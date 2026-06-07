<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util\Sql as SqlUtil;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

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

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    /**
     * @var SqlUtil
     */
    private $energeticSqlUtil;

    /**
     * @var array|null
     */
    private $cache = null;

    public function __construct(
        CustomerSession $customerSession,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        SqlUtil $energeticSqlUtil
    ) {
        $this->customerSession = $customerSession;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSqlUtil = $energeticSqlUtil;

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
        if (null === $this->cache) {
            $isLoggedIn = $this->customerSession->isLoggedIn();
            $entityId = $isLoggedIn ? (int) $this->customerSession->getCustomerId() : null;
            $email = null;
            if ($entityId) {
                // we do not use $this->customerSession->getCustomerDataObject()->[getEmail()]
                // because this would "eat" queries done by Magento, which should appear in sample
                $email = $this->getCustomerEmail($entityId);
            }

            $this->cache = [
                'entity_id' => $entityId,
                'customer_group_id' => $isLoggedIn ? (int) $this->customerSession->getCustomerGroupId() : null,
                'email' => $isLoggedIn ? $email : null,
            ];
        }

        return $this->cache;
    }

    /**
     * @param int $entityId
     *
     * @return string|null
     */
    private function getCustomerEmail($entityId)
    {
        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();
            $metadata = $this->metadataPool->getMetadata(CustomerInterface::class);

            $select = $connection->select()
                ->from($metadata->getEntityTable(), [CustomerInterface::EMAIL])
                ->where($metadata->getIdentifierField() . ' = :entity_id');

            $email = $connection->fetchOne(
                $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentCustomerProvider'),
                [
                    ':entity_id' => $entityId,
                ]
            );
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }

        return false === $email ? null : $email;
    }
}
