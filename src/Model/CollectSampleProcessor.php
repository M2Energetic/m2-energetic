<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace Energetic\M2Energetic\Model;

use Energetic\M2Energetic\Api\ResultTypeMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Traits\CollectTrait;
use Zend_Db_Select;

class CollectSampleProcessor
{
    use CollectTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        Registry $energeticRegistry
    ) {
        $this->energeticRegistry = $energeticRegistry;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $resultType
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     * @param mixed $result
     * @param callable $fetchAll
     *
     * @return mixed
     */
    public function process(
        $resultType,
        $sql,
        $bind,
        $fetchMode,
        $result,
        callable $fetchAll
    ) {
        if (!$this->shouldStabilizeBundleSelectionLimitOneSample($resultType, $sql, $result)) {
            return $result;
        }

        $candidates = $this->fetchBundleSelectionLimitOneSampleCandidates($sql, $bind, $fetchMode, $fetchAll);
        if (!is_array($candidates) || count($candidates) === 0) {
            return $result;
        }

        usort($candidates, function ($left, $right) {
            return strcmp(
                $this->getStableSampleRowKey($left),
                $this->getStableSampleRowKey($right)
            );
        });

        return [reset($candidates)];
    }

    /**
     * @param string $resultType
     * @param string|Zend_Db_Select $sql
     * @param mixed $result
     *
     * @return bool
     */
    private function shouldStabilizeBundleSelectionLimitOneSample($resultType, $sql, $result)
    {
        if ($resultType !== ResultTypeMetadataInterface::FETCH_ALL
            || !is_array($result)
            || count($result) !== 1
        ) {
            return false;
        }

        $sqlStr = $this->assembleSqlForCollectSample($sql);
        return false !== stripos($sqlStr, 'catalog_product_bundle_selection')
            && false !== stripos($sqlStr, 'ORDER BY')
            && $this->hasLimitOne($sql, $sqlStr);
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     * @param callable $fetchAll
     *
     * @return mixed
     */
    private function fetchBundleSelectionLimitOneSampleCandidates($sql, $bind, $fetchMode, callable $fetchAll)
    {
        if ($sql instanceof Zend_Db_Select) {
            $sampleSql = clone $sql;
            $sampleSql->reset(Zend_Db_Select::LIMIT_COUNT);
            $sampleSql->reset(Zend_Db_Select::LIMIT_OFFSET);

            return $fetchAll($sampleSql, $bind, $fetchMode);
        }

        $sampleSql = preg_replace('/\s+LIMIT\s+1(?:\s+OFFSET\s+0)?\s*$/i', '', (string) $sql);
        if ($sampleSql === (string) $sql) {
            return null;
        }

        return $fetchAll($sampleSql, $bind, $fetchMode);
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param string $sqlStr
     *
     * @return bool
     */
    private function hasLimitOne($sql, $sqlStr)
    {
        if ($sql instanceof Zend_Db_Select) {
            return (int) $sql->getPart(Zend_Db_Select::LIMIT_COUNT) === 1;
        }

        return (bool) preg_match('/\bLIMIT\s+1(?:\s+OFFSET\s+0)?\s*$/i', $sqlStr);
    }

    /**
     * @param string|Zend_Db_Select $sql
     *
     * @return string
     */
    private function assembleSqlForCollectSample($sql)
    {
        if ($sql instanceof Zend_Db_Select) {
            return (string) $sql->assemble();
        }

        return (string) $sql;
    }

    /**
     * @param mixed $row
     *
     * @return string
     */
    private function getStableSampleRowKey($row)
    {
        if ($this->isBundleSelectionSampleRow($row)) {
            return implode('|', [
                $this->formatSortableSampleNumber(
                    (float) $row['selection_price_value'] * (float) $row['selection_qty'],
                    6
                ),
                $this->formatSortableSampleNumber((float) $row['position'], 4),
                $this->formatSortableSampleNumber((float) $row['selection_id'], 0),
                $this->formatSortableSampleNumber((float) $row['entity_id'], 0),
            ]);
        }

        return json_encode($this->sortSampleValueRecursive($row));
    }

    /**
     * @param mixed $row
     *
     * @return bool
     */
    private function isBundleSelectionSampleRow($row)
    {
        return is_array($row)
            && isset(
                $row['entity_id'],
                $row['selection_id'],
                $row['position'],
                $row['selection_price_value'],
                $row['selection_qty']
            );
    }

    /**
     * @param float $value
     * @param int $precision
     *
     * @return string
     */
    private function formatSortableSampleNumber($value, $precision)
    {
        return sprintf('%020.' . $precision . 'F', $value);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function sortSampleValueRecursive($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $nestedValue) {
            $value[$key] = $this->sortSampleValueRecursive($nestedValue);
        }
        ksort($value, SORT_STRING);

        return $value;
    }
}
