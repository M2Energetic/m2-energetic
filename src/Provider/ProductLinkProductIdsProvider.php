<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Traits\CollectTrait;
use Zend_Db_Expr;

class ProductLinkProductIdsProvider
{
    use CollectTrait;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    public function __construct(
        ResourceConnection $resourceConnection,
        EnergeticRegistry $energeticRegistry
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $energeticRegistry;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $productId
     *
     * @return int[]
     */
    public function provide($productId)
    {
        $productId = (int) $productId;
        if ($productId <= 0) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from(
                ['product_link' => $this->resourceConnection->getTableName('catalog_product_link')],
                [
                    'linked_product_id' => new Zend_Db_Expr(
                        'CASE WHEN product_link.product_id = :product_id '
                        . 'THEN product_link.linked_product_id ELSE product_link.product_id END'
                    ),
                ]
            )
            ->where(
                'product_link.product_id = :product_id '
                . 'OR product_link.linked_product_id = :product_id'
            );

        return array_values(array_unique(array_map(
            'intval',
            $connection->fetchCol(
                (string) $select,
                [
                    ':product_id' => $productId,
                ]
            )
        )));
    }
}
