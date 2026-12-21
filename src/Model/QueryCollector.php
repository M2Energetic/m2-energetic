<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect

namespace Energetic\M2Energetic\Model;

use InvalidArgumentException;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\ResultTypeMetadataInterface;
use Energetic\M2Energetic\Model\MySqlComments;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;
use Energetic\M2Energetic\Traits\DeferredDependenciesTrait;
use Energetic\M2Energetic\Traits\HtmlBlockExclusionTrait;
use Energetic\M2Energetic\Traits\SqlTrait;
use Zend_Db_Expr;
use Zend_Db_Select;

class QueryCollector
{
    use DeferredAssertTrait;
    use DeferredDependenciesTrait;
    use HtmlBlockExclusionTrait;
    use SqlTrait;

    private const MAX_RESULT_SIZE = 1024 * 5000;
    private const HTML_PLACEHOLDER = '__HTML__';
    private const SAMPLE_BACKTRACE_DEPTH = 256;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        MySqlComments $mySqlComments
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->mySqlComments = $mySqlComments;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     * @param mixed $fetchMode
     * @param string $resultType
     * @param mixed $result
     *
     * @return void
     */
    public function execute(
        $sql,
        $bind,
        $fetchMode,
        $resultType,
        $result
    ) {
        if (!($this->energeticRegistry->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES))) {
            return;
        }

        if ($this->isCurrentHtmlBlockExcluded()) {
            return;
        }

        if ($sql instanceof Zend_Db_Select) {
            if (empty($bind)) {
                $bind = $sql->getBind();
            }

            /** @var string|Zend_Db_Expr $sql */
            $sql = $sql->assemble();
            if ($sql instanceof Zend_Db_Expr) {
                $sql = (string) $sql;
            }
        }

        $sqlStr = (string) $sql;

        // make sure $bind is an array;
        // don't use (array) typecasting because
        // $bind may be a Zend_Db_Expr object
        if (!is_array($bind)) {
            // phpcs:disable Generic.Arrays.DisallowLongArraySyntax.Found
            $bind = array($bind);
            // phpcs:enable Generic.Arrays.DisallowLongArraySyntax.Found
        }

        // remove leading colons from bind keys
        foreach ($bind as $key => $value) {
            if (substr($key, 0, 1) === ':') {
                $bind[substr($key, 1)] = $value;
                unset($bind[$key]);
            }
        }

        if ($fetchMode === null) {
            $fetchMode = \Zend_Db::FETCH_ASSOC;
        }

        $registryKey = RegistryMetadataInterface::COLLECTED_QUERIES;
        $collectedQueries = $this->energeticRegistry->get($registryKey) ?? [];

        $result = $this->filterResult($result, $resultType);
        $resultLength = $this->getResultLength($result, $resultType);

        // enforce MAX_RESULT_SIZE as a binary size limit on $result
        if (is_array($result)) {
            $currentSize = 0;
            foreach ($result as $key => $value) {
                if ($currentSize > self::MAX_RESULT_SIZE) {
                    unset($result[$key]);
                }
                $currentSize += $this->getBinarySize($value);
            }
        } elseif (is_string($result)) {
            $result = substr($result, 0, self::MAX_RESULT_SIZE);
        }

        // CollectionIteratorManager is used only during collect
        // pull it from deferred dependencies
        $collectionIteratorManager = $this->getCollectionIteratorManager();
        $currentQueryIndex = count($collectedQueries);

        // BacktraceProvider is used only during collect or logging
        // pull it from deferred dependencies
        $trace = $this->getBacktraceProvider()->provide(self::SAMPLE_BACKTRACE_DEPTH);

        $isMagentoCollectionDriverQuery = $collectionIteratorManager
            ->isInsideDriverQuery() ?? false;
        $isMagentoCollectionMainDriverQuery = $isMagentoCollectionDriverQuery
            && $this->isMagentoCollectionMainDriverQuery($trace);
        $isMagentoCollectionIteratorQuery = $collectionIteratorManager
            ->isInsideIterator() ?? false;
        if ($isMagentoCollectionDriverQuery) {
            $collectionIteratorManager->registerDriverQuery(
                $currentQueryIndex,
                $isMagentoCollectionMainDriverQuery
            );
        }

        $data = [
            'html_block' => $this->energeticRegistry->get(
                RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK
            ) ?? null,

            'fetch_mode' => $fetchMode,
            'result_type' => $resultType,
            'result_length' => $resultLength,

            'is_cacheable' => $this->isCacheableSql($sqlStr, true),

            'is_magento_collection_driver_query' => $isMagentoCollectionDriverQuery,
            'is_magento_collection_main_driver_query' => $isMagentoCollectionMainDriverQuery,
            'magento_collection_driver_query_item_location' => $collectionIteratorManager
                ->getDriverQueryItemLocation(),
            'is_magento_collection_iterator_query' => $isMagentoCollectionIteratorQuery,
            'magento_collection_driver_index' => $isMagentoCollectionIteratorQuery
                ? $collectionIteratorManager->getDriverQueryIndex()
                : null,
            'magento_collection_driver_candidate_indexes' => $isMagentoCollectionIteratorQuery
                ? $collectionIteratorManager->getDriverQueryIndexes()
                : [],
            'magento_collection_main_driver_indexes' => $isMagentoCollectionIteratorQuery
                ? $collectionIteratorManager->getMainDriverQueryIndexes()
                : [],
            'iterator_context' => $collectionIteratorManager->getIteratorContext(),

            'sql' => $sqlStr,
            'bind' => $bind,
            'result' => $result,

            'trace' => $trace,
        ];

        $collectedQueries[] = $data;

        $this->energeticRegistry->set($registryKey, $collectedQueries);
    }

    /**
     * @param array $trace
     *
     * @return bool
     */
    private function isMagentoCollectionMainDriverQuery(array $trace)
    {
        foreach ($trace as $traceItem) {
            if (false !== strpos($traceItem, 'Collection\AbstractDb->_fetchAll(')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $result
     * @param string $resultType
     *
     * @return mixed
     */
    private function filterResult($result, $resultType)
    {
        switch ($resultType) {
            case ResultTypeMetadataInterface::FETCH_ALL:
            case ResultTypeMetadataInterface::FETCH_ASSOC:
                if (!is_array($result)) {
                    return $this->filterHtmlValue($result);
                }

                foreach ($result as $key => $row) {
                    $result[$key] = $this->filterResultRow($row);
                }

                return $result;

            case ResultTypeMetadataInterface::FETCH_ROW:
                return $this->filterResultRow($result);

            case ResultTypeMetadataInterface::FETCH_COL:
            case ResultTypeMetadataInterface::FETCH_PAIRS:
                if (!is_array($result)) {
                    return $this->filterHtmlValue($result);
                }

                foreach ($result as $key => $value) {
                    $result[$key] = $this->filterHtmlValue($value);
                }

                return $result;

            case ResultTypeMetadataInterface::FETCH_ONE:
            default:
                return $this->filterHtmlValue($result);
        }
    }

    /**
     * @param mixed $result
     * @param string $resultType
     *
     * @return int
     */
    private function getResultLength($result, $resultType)
    {
        switch ($resultType) {
            case ResultTypeMetadataInterface::FETCH_ALL:
            case ResultTypeMetadataInterface::FETCH_ASSOC:
                if (!is_array($result)) {
                    return 1;
                }

                return count($result);

            case ResultTypeMetadataInterface::FETCH_ROW:
                return 1;

            case ResultTypeMetadataInterface::FETCH_COL:
            case ResultTypeMetadataInterface::FETCH_PAIRS:
                if (!is_array($result)) {
                    return 1;
                }

                return count($result);

            case ResultTypeMetadataInterface::FETCH_ONE:
            default:
                return 1;
        }
    }

    /**
     * @param mixed $row
     *
     * @return mixed
     */
    private function filterResultRow($row)
    {
        if (!is_array($row)) {
            return $this->filterHtmlValue($row);
        }

        foreach ($row as $column => $value) {
            $row[$column] = $this->filterHtmlValue($value);
        }

        return $row;
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function filterHtmlValue($value)
    {
        if (is_array($value)) {
            foreach ($value as $key => $nestedValue) {
                $value[$key] = $this->filterHtmlValue($nestedValue);
            }

            return $value;
        }

        // IsHtmlProvider is used only during collect
        // pull it from deferred dependencies
        if (!is_string($value) || !$this->getIsHtmlProvider()->provide($value)) {
            return $value;
        }

        return self::HTML_PLACEHOLDER;
    }

    /**
     * @param mixed $variable
     *
     * @return int
     */
    private function getBinarySize($variable)
    {
        if (is_object($variable)) {
            throw new InvalidArgumentException('Objects are not allowed.');
        }

        // phpcs:disable Magento2.Security.InsecureFunction
        return strlen(serialize($variable));
        // phpcs:enable Magento2.Security.InsecureFunction
    }
}
