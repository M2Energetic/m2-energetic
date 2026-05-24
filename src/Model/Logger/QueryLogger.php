<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\LoggerTrait;
use Zend_Db_Select;

class QueryLogger
{
    use LoggerTrait;

    private const CACHED_QUERIES_LOG_FILE_TEMPLATE = BP.'/var/energetic/%s/db_cached.log';
    private const UNCACHED_QUERIES_LOG_FILE_TEMPLATE = BP.'/var/energetic/%s/db.log';

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return void
     */
    public function logCachedQuery($sql, $bind)
    {
        $this->createLogDirectory(self::CACHED_QUERIES_LOG_FILE_TEMPLATE);

        $backtrace = '';
        $enableBacktrace = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE);
        if ($enableBacktrace) {
            // BacktraceProvider is used only during collect or logging
            // pull it from deferred dependencies
            $backtrace = implode(PHP_EOL, $this->getBacktraceProvider()->provide());
        }

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
html_block: %s
trace: %s
bind: %s
sql: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null',
            $enableBacktrace ? PHP_EOL . $backtrace : '',
            var_export($bind, true),
            (string) $sql
        );

        // TODO: rewrite using Filesystem
        file_put_contents(
            $this->getLogFileName(self::CACHED_QUERIES_LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return void
     */
    public function logUncachedQuery($sql, $bind)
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
                $systemEntities = $this->getSystemEntitiesProvider()->provide();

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
                $sql = str_ireplace(
                    '('.implode(', ', $attributeIds).')',
                    'any.attributes_ids.used_in_product_listing_'.$backendType.'_attributes_ids',
                    $sql
                );
            }
            $data = $systemEntities['attributes']['used_in_product_listing_decimal_attributes_without_price_ids'];
            $sql = str_ireplace(
                '('.implode(', ', $data).')',
                'any.attributes_ids.used_in_product_listing_decimal_attributes_without_price_ids',
                $sql
            );
        }

        if ($currentProductData) {
            $data = $currentProductData['attributes_ids_per_backend'];
            foreach ($data as $backendType => $attributeIds) {
                $sql = str_ireplace(
                    '('.implode(', ', $attributeIds).')',
                    'any.attributes_ids.current_product_'.$backendType.'_attributes_ids',
                    $sql
                );
            }
        }

        $requestAttributes = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::REQUEST_ATTRIBUTES) ?? null;

        $this->createLogDirectory(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE);

        $backtrace = '';
        $enableBacktrace = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE);
        if ($enableBacktrace) {
            // BacktraceProvider is used only during collect or logging
            // pull it from deferred dependencies
            $backtrace = implode(PHP_EOL, $this->getBacktraceProvider()->provide());
        }

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
has_request_attributes: %s
is_energetic_query: %s
is_energetic_log_query: %s
html_block: %s
trace: %s
bind: %s
sql: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            null === $requestAttributes ? 'false' : 'true',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY)
                        ? 'true'
                        : 'false',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_LOG_QUERY)
                        ? 'true'
                        : 'false',
            $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null',
            $enableBacktrace ? PHP_EOL . $backtrace : '',
            var_export($bind, true),
            $sql
        );

        // TODO: rewrite using Filesystem
        file_put_contents(
            $this->getLogFileName(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE),
            trim($logRecord) . PHP_EOL . PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @return void
     */
    public function clearLogs()
    {
        // TODO: rewrite using Filesystem
        $logFileName = $this->getLogFileName(self::UNCACHED_QUERIES_LOG_FILE_TEMPLATE);
        if (file_exists($logFileName)) {
            file_put_contents($logFileName, '');
        }
        $logFileName = $this->getLogFileName(self::CACHED_QUERIES_LOG_FILE_TEMPLATE);
        if (file_exists($logFileName)) {
            file_put_contents($logFileName, '');
        }
    }
}
