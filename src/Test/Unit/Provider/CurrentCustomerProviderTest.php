<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Test\Unit\Provider;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Model\Util\Sql as SqlUtil;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Provider\CurrentCustomerProvider;
use PHPUnit\Framework\TestCase;

final class CurrentCustomerProviderTest extends TestCase
{
    public function testProvideReadsCustomerEmailUsingMagentoCustomerMetadata()
    {
        $registry = $this->createCollectRegistry();
        $select = new CurrentCustomerProviderTestSelect();

        $customerSession = $this->createMock(CustomerSession::class);
        $customerSession->expects($this->once())
            ->method('isLoggedIn')
            ->willReturn(true);
        $customerSession->expects($this->once())
            ->method('getCustomerId')
            ->willReturn(123);
        $customerSession->expects($this->once())
            ->method('getCustomerGroupId')
            ->willReturn(7);

        $metadata = $this->createMock(EntityMetadataInterface::class);
        $metadata->expects($this->once())
            ->method('getEntityTable')
            ->willReturn('resolved_customer_entity');
        $metadata->expects($this->once())
            ->method('getIdentifierField')
            ->willReturn('resolved_customer_id');

        $metadataPool = $this->createMock(MetadataPool::class);
        $metadataPool->expects($this->once())
            ->method('getMetadata')
            ->with(CustomerInterface::class)
            ->willReturn($metadata);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('select')
            ->willReturn($select);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with(
                'normalized customer email query',
                [
                    ':entity_id' => 123,
                ]
            )
            ->willReturn('customer@example.test');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($this->once())
            ->method('getConnection')
            ->willReturn($connection);

        $energeticUtil = $this->createMock(SqlUtil::class);
        $energeticUtil->expects($this->once())
            ->method('normalizeEnergeticSql')
            ->with(
                'SELECT email FROM resolved_customer_entity WHERE resolved_customer_id = :entity_id',
                'CurrentCustomerProvider'
            )
            ->willReturn('normalized customer email query');

        $subject = $this->createSubject(
            $customerSession,
            $resourceConnection,
            $metadataPool,
            $registry,
            $this->createConfigProviderMock(),
            $energeticUtil
        );

        $this->assertSame(
            [
                'entity_id' => 123,
                'customer_group_id' => 7,
                'email' => 'customer@example.test',
            ],
            $subject->provide()
        );
        $this->assertFalse($registry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY));
    }

    public function testProvideDoesNotReadCustomerEmailWhenCustomerIsNotLoggedIn()
    {
        $registry = $this->createCollectRegistry();

        $customerSession = $this->createMock(CustomerSession::class);
        $customerSession->expects($this->once())
            ->method('isLoggedIn')
            ->willReturn(false);
        $customerSession->expects($this->never())
            ->method('getCustomerId');
        $customerSession->expects($this->never())
            ->method('getCustomerGroupId');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($this->never())
            ->method('getConnection');

        $metadataPool = $this->createMock(MetadataPool::class);
        $metadataPool->expects($this->never())
            ->method('getMetadata');

        $energeticUtil = $this->createMock(SqlUtil::class);
        $energeticUtil->expects($this->never())
            ->method('normalizeEnergeticSql');

        $subject = $this->createSubject(
            $customerSession,
            $resourceConnection,
            $metadataPool,
            $registry,
            $this->createConfigProviderMock(),
            $energeticUtil
        );

        $this->assertSame(
            [
                'entity_id' => null,
                'customer_group_id' => null,
                'email' => null,
            ],
            $subject->provide()
        );
    }

    public function testResetStateClearsCachedCustomerData()
    {
        $registry = $this->createCollectRegistry();

        $customerSession = $this->createMock(CustomerSession::class);
        $customerSession->expects($this->exactly(2))
            ->method('isLoggedIn')
            ->willReturnOnConsecutiveCalls(false, false);
        $customerSession->expects($this->never())
            ->method('getCustomerId');
        $customerSession->expects($this->never())
            ->method('getCustomerGroupId');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($this->never())
            ->method('getConnection');

        $metadataPool = $this->createMock(MetadataPool::class);
        $metadataPool->expects($this->never())
            ->method('getMetadata');

        $energeticUtil = $this->createMock(SqlUtil::class);
        $energeticUtil->expects($this->never())
            ->method('normalizeEnergeticSql');

        $subject = $this->createSubject(
            $customerSession,
            $resourceConnection,
            $metadataPool,
            $registry,
            $this->createConfigProviderMock(),
            $energeticUtil
        );

        $expected = [
            'entity_id' => null,
            'customer_group_id' => null,
            'email' => null,
        ];

        $this->assertSame($expected, $subject->provide());
        $subject->_resetState();
        $this->assertSame($expected, $subject->provide());
    }

    private function createSubject(
        CustomerSession $customerSession,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        Registry $registry,
        ConfigProvider $configProvider,
        SqlUtil $energeticUtil
    ) {
        $objectManager = new ObjectManager($this);

        return $objectManager->getObject(
            CurrentCustomerProvider::class,
            [
                'customerSession' => $customerSession,
                'resourceConnection' => $resourceConnection,
                'metadataPool' => $metadataPool,
                'energeticRegistry' => $registry,
                'energeticConfigProvider' => $configProvider,
                'energeticSqlUtil' => $energeticUtil,
            ]
        );
    }

    private function createCollectRegistry()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::IS_COLLECT, true);

        return $registry;
    }

    private function createConfigProviderMock()
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->expects($this->never())
            ->method('getConfig');

        return $configProvider;
    }
}

final class CurrentCustomerProviderTestSelect
{
    /**
     * @var string|null
     */
    private $table;

    /**
     * @var string[]
     */
    private $columns = [];

    /**
     * @var string|null
     */
    private $where;

    public function from($table, array $columns)
    {
        $this->table = $table;
        $this->columns = array_values($columns);

        return $this;
    }

    public function where($where)
    {
        $this->where = $where;

        return $this;
    }

    public function __toString()
    {
        return sprintf(
            'SELECT %s FROM %s WHERE %s',
            implode(', ', $this->columns),
            $this->table,
            $this->where
        );
    }
}
