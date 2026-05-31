<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Catalog\Model\ResourceModel\Product\BaseSelectProcessorInterface;
use Magento\Framework\DB\Select;

class StableLowestPriceOptionsSortPlugin
{
    /**
     * @param mixed $subject
     * @param Select[] $result
     *
     * @return Select[]
     */
    public function afterBuild($subject, array $result)
    {
        foreach ($result as $select) {
            if (!$this->hasEntityIdTieBreaker($select)) {
                $select->order($this->getEntityIdTieBreakerOrder());
            }
        }

        return $result;
    }

    /**
     * @param Select $select
     *
     * @return bool
     */
    private function hasEntityIdTieBreaker($select)
    {
        foreach ($select->getPart(Select::ORDER) as $order) {
            $expression = is_array($order) ? (string) $order[0] : (string) $order;
            if ($this->normalizeOrderExpression($expression) === $this->getEntityIdTieBreakerField()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $expression
     *
     * @return string
     */
    private function normalizeOrderExpression($expression)
    {
        $expression = strtolower(str_replace('`', '', trim($expression)));
        $expression = preg_replace('/\s+/', ' ', $expression);
        $expression = preg_replace('/\s+(asc|desc)$/', '', $expression);

        return str_replace(' ', '', $expression);
    }

    /**
     * @return string
     */
    private function getEntityIdTieBreakerField()
    {
        return BaseSelectProcessorInterface::PRODUCT_TABLE_ALIAS . '.entity_id';
    }

    /**
     * @return string
     */
    private function getEntityIdTieBreakerOrder()
    {
        return $this->getEntityIdTieBreakerField() . ' ASC';
    }
}
