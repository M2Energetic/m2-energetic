<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\LoggerTrait;
use Zend_Db_Select;

class TriggerTimeLogger
{
    use LoggerTrait;

    private const LOG_FILE_TEMPLATE = BP.'/var/energetic/%s/trigger.log';

    /**
     * @param string $cacheId
     * @param bool $ttWasCached
     * @param float $tt
     * @param array $cacheIdParts
     * @param string|Zend_Db_Select $sql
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

        $logRecord = sprintf(
            <<<EOT
energetic_session_id: %s
uri: %s
time_from_trigger: %s
cache_id: %s
cached: %s
cache_id_parts: %s
sql: %s

EOT
            ,
            $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null',
            $this->energeticRegistry->get(RegistryMetadataInterface::URI) ?? 'null',
            $tt,
            $cacheId,
            $ttWasCached ? 'YES' : 'NO',
            var_export($cacheIdParts, true),
            (string) $sql
        );

        // TODO: rewrite using Filesystem
        file_put_contents(
            $this->getLogFileName(self::LOG_FILE_TEMPLATE),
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
        $logFileName = $this->getLogFileName(self::LOG_FILE_TEMPLATE);
        if (file_exists($logFileName)) {
            file_put_contents($logFileName, '');
        }
    }
}
