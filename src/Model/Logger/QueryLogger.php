<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\Logger;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Traits\LoggerTrait;

class QueryLogger
{
    use LoggerTrait;

    private const CACHED_QUERIES_LOG_FILE_TEMPLATE = 'energetic/%s/db_cached.log';
    private const UNCACHED_QUERIES_LOG_FILE_TEMPLATE = 'energetic/%s/db.log';
    private const MISSED_QUERIES_LOG_FILE_TEMPLATE = 'energetic/%s/db_missed.log';

    /**
     * @param string|\Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return void
     */
    public function logCachedQuery($sql, $bind)
    {
        if ($this->isCurrentHtmlBlockExcluded()) {
            return;
        }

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
        [
            'has_request_attributes' => $hasRequestAttributes,
            'is_energetic_query' => $isEnergeticQuery,
            'is_energetic_log_query' => $isEnergeticLogQuery,
            'is_uncacheable' => $isUncacheable,
            'skip_log' => $skipLog,

        ] = $this->getLoggingContext($isUncacheable);

        if ($skipLog) {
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
    public function logMissedQueries()
    {
        $allData = $this->sqlResultFromRedisProvider->getAllData();
        if (!$allData) {
            return;
        }

        $cacheSeenHitCacheIds = $this->energeticRegistry->get(
            RegistryMetadataInterface::CACHE_SEEN_HIT_CACHE_IDS
        ) ?? [];

        $this->createLogDirectory(self::MISSED_QUERIES_LOG_FILE_TEMPLATE);

        foreach ($allData as $cacheId => $data) {
            if (in_array($cacheId, $cacheSeenHitCacheIds)
                || !is_array($data)
                || !isset($data['sql_template'])
            ) {
                continue;
            }

            $bindTemplate = isset($data['bind_template'])
                ? $this->formatBindTemplateForLog($data['bind_template'])
                : 'null';

            $logRecord = sprintf(
                <<<EOT
energetic_session_id: %s
uri: %s
store_id: %d
sql_template: %s
bind_template: %s
EOT
                ,
                $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
                $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
                $this->energeticRegistry->get(RegistryMetadataInterface::STORE_ID) ?? 'null',
                $data['sql_template'],
                $bindTemplate
            );

            // Filesystem is used only during logging or collect
            // pull it from deferred dependencies
            $this->getFilesystem()->appendVarFile(
                $this->getLogFileName(self::MISSED_QUERIES_LOG_FILE_TEMPLATE),
                trim($logRecord) . PHP_EOL . PHP_EOL
            );
        }
    }

    /**
     * @param array $bindTemplate
     * @return string
     */
    private function formatBindTemplateForLog(array $bindTemplate): string
    {
        $formatted = [];
        foreach ($bindTemplate as $key => $entry) {
            if (is_object($entry)) {
                // Handle __PHP_Incomplete_Class or regular objects
                $type = $entry->type ?? 'unknown';
                $value = $entry->value ?? 'null';
                $formatted[$key] = [$type, $value];
            } elseif (is_array($entry)) {
                // Already an array format
                $formatted[$key] = $entry;
            } else {
                $formatted[$key] = $entry;
            }
        }

        return var_export($formatted, true);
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
}
