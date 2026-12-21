<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SqlResultFromRedisProvider;

trait LoggerTrait
{
    use DeferredAssertTrait;
    use DeferredDependenciesTrait;
    use HtmlBlockExclusionTrait;

    /**
     * @var SqlResultFromRedisProvider
     */
    private $sqlResultFromRedisProvider;

    public function __construct(
        ConfigProvider $configProvider,
        Registry $energeticRegistry,
        SqlResultFromRedisProvider $sqlResultFromRedisProvider
    ) {
        $this->energeticConfigProvider = $configProvider;
        $this->energeticRegistry = $energeticRegistry;
        $this->sqlResultFromRedisProvider = $sqlResultFromRedisProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isLogging(),
            'Should only be used when logging'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $logFileTemplate
     *
     * @return string
     */
    private function getLogFileName($logFileTemplate)
    {
        $isLogPerSession = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_PER_SESSION);

        $result = sprintf(
            $logFileTemplate,
            $isLogPerSession
                ? $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
                : ''
        );

        return str_replace('//', '/', $result);
    }

    /**
     * @param string $logFileTemplate
     *
     * @return void
     */
    private function createLogDirectory($logFileTemplate)
    {
        $logFileName = $this->getLogFileName($logFileTemplate);

        // Filesystem is used only during logging
        // pull it from deferred dependencies
        $this->getFilesystem()->createVarDirectory(dirname($logFileName));
    }

    /**
     * @param bool $isUncacheable
     *
     * @return array
     */
    private function getLoggingContext($isUncacheable)
    {
        $requestAttributes = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::REQUEST_ATTRIBUTES) ?? null;

        $hasRequestAttributes = null !== $requestAttributes;
        $isEnergeticQuery = $this->energeticRegistry->get(
            RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY
        );
        $isEnergeticLogQuery = $this->energeticRegistry->get(
            RegistryMetadataInterface::INSIDE_ENERGETIC_LOG_QUERY
        );

        if (!$hasRequestAttributes
            || $isEnergeticQuery
            || $isEnergeticLogQuery
        ) {
            // energetic queries are uncacheable
            $isUncacheable = true;
        }

        $skipLog = false;
        $isLogUncachedQueriesOnlyCacheable = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES_ONLY_CACHEABLE
        );
        if ($isLogUncachedQueriesOnlyCacheable && $isUncacheable) {
            $skipLog = true;
        }
        if ($this->isCurrentHtmlBlockExcluded()) {
            $skipLog = true;
        }

        return [
            'has_request_attributes' => $hasRequestAttributes,
            'is_energetic_query' => $isEnergeticQuery,
            'is_energetic_log_query' => $isEnergeticLogQuery,
            'is_uncacheable' => $isUncacheable,
            'skip_log' => $skipLog,
        ];
    }

    /**
     * @param string|\Zend_Db_Select $sql
     *
     * @return string
     */
    private function prepareSqlForLog($sql)
    {
        $systemEntities = null;
        $currentProductData = null;
        if ($this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
            // do not call any providers if we are inside energetic query
            && !$this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY)
        ) {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_LOG_QUERY, true);
            try {
                $storeId = $this->energeticRegistry->get(RegistryMetadataInterface::STORE_ID);
                $currentProductId = $this->energeticRegistry->get(RegistryMetadataInterface::CURRENT_PRODUCT_ID);

                // SystemEntitiesProvider is used only during collect or logging
                // pull it from deferred dependencies
                $systemEntities = $this->getSystemEntitiesProvider()->provide($storeId);

                // CurrentProductProvider is used only during collect or logging
                // pull it from deferred dependencies
                $currentProductData = $this->getCurrentProductProvider()->provide($storeId, $currentProductId);
            } finally {
                $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_LOG_QUERY, false);
            }
        }

        $sql = (string) $sql;

        if ($systemEntities) {
            $data = $systemEntities['attributes']['used_in_product_listing_attributes_ids_per_backend'];
            foreach ($data as $backendType => $attributeIds) {
                $sql = $this->replaceListValuesIgnoringOrder(
                    $sql,
                    $attributeIds,
                    'any.attributes_ids.used_in_product_listing_' . $backendType . '_attributes_ids'
                );
            }
            $data = $systemEntities['attributes']['used_in_product_listing_decimal_attributes_without_price_ids'];
            $sql = $this->replaceListValuesIgnoringOrder(
                $sql,
                $data,
                'any.attributes_ids.used_in_product_listing_decimal_attributes_without_price_ids'
            );
        }

        if ($currentProductData) {
            $data = $currentProductData['attributes_ids_per_backend'];
            foreach ($data as $backendType => $attributeIds) {
                $sql = $this->replaceListValuesIgnoringOrder(
                    $sql,
                    $attributeIds,
                    'any.attributes_ids.current_product_' . $backendType . '_attributes_ids'
                );
            }

            $data = $currentProductData['attribute_option_ids'] ?? [];
            foreach ($data as $attributeId => $optionIds) {
                $sql = $this->replaceCurrentProductAttributeOptionIds(
                    $sql,
                    (string) $attributeId,
                    $optionIds
                );
            }

            $sql = $this->replaceCurrentProductConfigurableSwatchOptionIds(
                $sql,
                $currentProductData['configurable_swatch_option_ids'] ?? []
            );
        }

        return $sql;
    }

    /**
     * @param string $sql
     * @param string $attributeId
     * @param array $optionIds
     *
     * @return string
     */
    private function replaceCurrentProductAttributeOptionIds(
        $sql,
        $attributeId,
        array $optionIds
    ) {
        if (!$optionIds) {
            return $sql;
        }

        $expectedOptionIds = $this->normalizeSQLListValues($optionIds);
        $replacement = '(any.option_ids.current_product_attribute_'
            . $attributeId
            . '_option_ids)';

        return preg_replace_callback(
            '/((?:`main_table`\.)?`?attribute_id`?\s*=\s*\'?'
                . preg_quote($attributeId, '/')
                . '\'?.*?(?:`main_table`\.)?`?option_id`?\s+IN\s*)\(\s*'
                . '([^)]*)'
                . '\s*\)/is',
            function ($matches) use ($expectedOptionIds, $replacement) {
                $actualOptionIds = $this->normalizeSQLListValues(
                    explode(',', $matches[2])
                );
                if ($actualOptionIds !== $expectedOptionIds) {
                    return $matches[0];
                }

                return $matches[1] . $replacement;
            },
            $sql
        );
    }

    /**
     * @param string $sql
     * @param array $optionIds
     *
     * @return string
     */
    private function replaceCurrentProductConfigurableSwatchOptionIds(
        $sql,
        array $optionIds
    ) {
        if (!$optionIds || stripos($sql, 'eav_attribute_option_swatch') === false) {
            return $sql;
        }

        $expectedOptionIds = $this->normalizeSQLListValues($optionIds);
        $replacement = '(any.option_ids.current_product_configurable_swatch_option_ids)';

        return preg_replace_callback(
            '/((?:`main_table`\.)?`?option_id`?\s+IN\s*)\(\s*'
                . '([^)]*)'
                . '\s*\)/is',
            function ($matches) use ($expectedOptionIds, $replacement) {
                $actualOptionIds = $this->normalizeSQLListValues(
                    explode(',', $matches[2])
                );
                if ($actualOptionIds !== $expectedOptionIds) {
                    return $matches[0];
                }

                return $matches[1] . $replacement;
            },
            $sql
        );
    }

    /**
     * @param string $sql
     * @param array $expectedValues
     * @param string $replacement
     *
     * @return string
     */
    private function replaceListValuesIgnoringOrder(
        $sql,
        array $expectedValues,
        $replacement
    ) {
        if (!$expectedValues) {
            return $sql;
        }

        $expectedValues = $this->normalizeSQLListValues($expectedValues);

        return preg_replace_callback(
            '/\(([^()]*)\)/',
            function ($matches) use ($expectedValues, $replacement) {
                $actualValues = $this->normalizeSQLListValues(
                    explode(',', $matches[1])
                );
                if ($actualValues !== $expectedValues) {
                    return $matches[0];
                }

                return $replacement;
            },
            $sql
        );
    }

    /**
     * @param array $values
     *
     * @return array
     */
    private function normalizeSQLListValues(array $values)
    {
        $result = array_map(
            function ($value) {
                $value = trim((string) $value);
                $value = trim($value, "'\"");

                return ctype_digit($value) ? (string) ((int) $value) : $value;
            },
            $values
        );
        sort($result, SORT_STRING);

        return $result;
    }
}
