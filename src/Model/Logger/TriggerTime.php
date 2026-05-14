<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Zend_Db_Select;

class TriggerTime
{
    const LOG_FILE = BP.'/var/energetic/trigger.log';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
    }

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
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
            return;
        }

        // create log directory
        if (!file_exists(dirname(self::LOG_FILE))) {
            mkdir(dirname(self::LOG_FILE));
        }

        file_put_contents(
            self::LOG_FILE,
            'energetic_session_id: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            'time_from_trigger: '.$tt.PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            'cache_id: '.(string) $cacheId.PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            'cached: '.($ttWasCached ? 'YES' : 'NO').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            'cache_id_parts: '.var_export($cacheIdParts, true).PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::LOG_FILE,
            'sql: '.$sql.PHP_EOL.PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @return void
     */
    public function clearLogs()
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_TRIGGER_TIME)) {
            return;
        }

        if (file_exists(self::LOG_FILE)) {
            file_put_contents(self::LOG_FILE, '');
        }
    }
}
