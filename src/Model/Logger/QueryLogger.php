<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\LoggerTrait;

class QueryLogger
{
    use LoggerTrait;

    private const CACHED_QUERIES_LOG_FILE_TEMPLATE = 'energetic/%s/db_cached.log';
    private const UNCACHED_QUERIES_LOG_FILE_TEMPLATE = 'energetic/%s/db.log';

    /**
     * @param string|\Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return void
     */
    public function logCachedQuery($sql, $bind)
    {
        $sql = $this->prepareSqlForLog($sql);

        $this->createLogDirectory(self::CACHED_QUERIES_LOG_FILE_TEMPLATE);

        $backtrace = $this->getBacktraceForLog();
        $isColdRequest = $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLD_REQUEST);

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
store_id: %d
is_cold_request: %s
html_block: %s
trace: %s
bind: %s
sql: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::STORE_ID) ?? 'null',
            $isColdRequest ? 'true' : 'false',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null',
            $backtrace,
            var_export($bind, true),
            $sql
        );

        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->appendVarFile(
            $this->getLogFileName(self::CACHED_QUERIES_LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL
        );
    }

    /**
     * @param string|\Zend_Db_Select $sql
     * @param mixed $bind
     * @param bool $isUncacheable
     *
     * @return void
     */
    public function logUncachedQuery(
        $sql,
        $bind,
        $isUncacheable
    ) {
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

        $isLogUncachedQueriesOnlyCacheable = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES_ONLY_CACHEABLE
        );
        if ($isLogUncachedQueriesOnlyCacheable && $isUncacheable) {
            return;
        }

        $sql = $this->prepareSqlForLog($sql);

        $this->createLogDirectory(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE);

        $backtrace = $this->getBacktraceForLog();
        $isColdRequest = $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLD_REQUEST);

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
store_id: %d
has_request_attributes: %s
is_energetic_query: %s
is_energetic_log_query: %s
is_uncacheable: %s
is_cold_request: %s
html_block: %s
trace: %s
bind: %s
sql: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::STORE_ID) ?? 'null',
            $hasRequestAttributes ? 'true' : 'false',
            $isEnergeticQuery ? 'true' : 'false',
            $isEnergeticLogQuery ? 'true' : 'false',
            $isUncacheable ? 'true' : 'false',
            $isColdRequest ? 'true' : 'false',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null',
            $backtrace,
            var_export($bind, true),
            $sql
        );

        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->appendVarFile(
            $this->getLogFileName(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL
        );
    }

    /**
     * @return void
     */
    public function clearLogs()
    {
        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->truncateVarFile(
            $this->getLogFileName(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE)
        );
        $this->getFilesystem()->truncateVarFile(
            $this->getLogFileName(self::CACHED_QUERIES_LOG_FILE_TEMPLATE)
        );
    }

    /**
     * @return string
     */
    private function getBacktraceForLog()
    {
        $enableBacktrace = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE
        );
        if (!$enableBacktrace) {
            return '';
        }

        // BacktraceProvider is used only during collect or logging
        // pull it from deferred dependencies
        return PHP_EOL . implode(PHP_EOL, $this->getBacktraceProvider()->provide());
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
