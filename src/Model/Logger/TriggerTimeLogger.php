<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\LoggerTrait;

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
        $this->createLogDirectory(self::LOG_FILE_TEMPLATE);

        $isColdRequest = $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLD_REQUEST);

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
store_id: %d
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
