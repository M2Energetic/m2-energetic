<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\Logger;

use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Traits\LoggerTrait;
use Energetic\M2Energetic\Provider\SqlCacheIdProvider;

class TriggerTimeLogger
{
    use LoggerTrait;

    private const LOG_FILE_TEMPLATE = 'energetic/%s/trigger.log';

    /**
     * @param string $cacheId
     * @param bool $ttWasCached
     * @param float $tt
     * @param array $cacheIdParts
     * @param string|\Zend_Db_Select $sql
     *
     * @return void
     */
    public function log(
        $cacheId,
        $ttWasCached,
        $tt,
        $cacheIdParts,
        $sql
    ) {
        $isUncacheable = SqlCacheIdProvider::UNCACHEABLE_MARKER === $cacheId;

        [
            'has_request_attributes' => $hasRequestAttributes,
            'is_energetic_query' => $isEnergeticQuery,
            'is_energetic_log_query' => $isEnergeticLogQuery,
            'is_uncacheable' => $isUncacheable,
            'skip_log' => $skipLog

        ] = $this->getLoggingContext($isUncacheable);

        if ($skipLog) {
            return;
        }

        $sql = $this->prepareSqlForLog($sql);

        $this->createLogDirectory(self::LOG_FILE_TEMPLATE);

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
time_from_trigger: %s
cache_id: %s
cached: %s
cache_id_parts: %s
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
            $tt,
            $cacheId,
            $ttWasCached ? 'YES' : 'NO',
            var_export($cacheIdParts, true),
            (string) $sql
        );

        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->appendVarFile(
            $this->getLogFileName(self::LOG_FILE_TEMPLATE),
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
            $this->getLogFileName(self::LOG_FILE_TEMPLATE)
        );
    }
}
