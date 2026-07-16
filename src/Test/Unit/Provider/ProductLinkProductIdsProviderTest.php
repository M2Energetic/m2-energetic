<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Test\Unit\Provider;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ProductLinkProductIdsProvider;
use PHPUnit\Framework\TestCase;

final class ProductLinkProductIdsProviderTest extends TestCase
{
    public function testProvideReturnsUniqueProductIdsFromLinksInBothDirections()
    {
        $select = new ProductLinkProductIdsProviderTestSelect();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('select')
            ->willReturn($select);
        $connection->expects($this->once())
            ->method('fetchCol')
            ->with(
                'SELECT DISTINCT CASE WHEN product_link.product_id = :product_id '
                . 'THEN product_link.linked_product_id ELSE product_link.product_id END '
                . 'AS linked_product_id FROM resolved_catalog_product_link AS product_link '
                . 'WHERE product_link.product_id = :product_id '
                . 'OR product_link.linked_product_id = :product_id',
                [
                    ':product_id' => 10,
                ]
            )
            ->willReturn([20, 30, 20]);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($this->once())
            ->method('getConnection')
            ->willReturn($connection);
        $resourceConnection->expects($this->once())
            ->method('getTableName')
            ->with('catalog_product_link')
            ->willReturn('resolved_catalog_product_link');

        $subject = new ProductLinkProductIdsProvider(
            $resourceConnection,
            $this->createCollectRegistry()
        );

        $this->assertSame([20, 30], $subject->provide(10));
    }

    public function testProvideDoesNotQueryForInvalidProductId()
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($this->never())
            ->method('getConnection');
        $resourceConnection->expects($this->never())
            ->method('getTableName');

        $subject = new ProductLinkProductIdsProvider(
            $resourceConnection,
            $this->createCollectRegistry()
        );

        $this->assertSame([], $subject->provide(0));
    }

    private function createCollectRegistry()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::IS_COLLECT, true);

        return $registry;
    }
}

final class ProductLinkProductIdsProviderTestSelect
{
    /**
     * @var string|null
     */
    private $table;

    /**
     * @var string|null
     */
    private $alias;

    /**
     * @var array
     */
    private $columns = [];

    /**
     * @var string|null
     */
    private $where;

    /**
     * @var bool
     */
    private $distinct = false;

    public function distinct($flag = true)
    {
        $this->distinct = $flag;

        return $this;
    }

    public function from(array $table, array $columns)
    {
        $this->alias = (string) key($table);
        $this->table = (string) current($table);
        $this->columns = $columns;

        return $this;
    }

    public function where($where)
    {
        $this->where = $where;

        return $this;
    }

    public function __toString()
    {
        $columns = [];
        foreach ($this->columns as $alias => $column) {
            $columns[] = (string) $column . ' AS ' . $alias;
        }

        return sprintf(
            'SELECT%s %s FROM %s AS %s WHERE %s',
            $this->distinct ? ' DISTINCT' : '',
            implode(', ', $columns),
            $this->table,
            $this->alias,
            $this->where
        );
    }
}
