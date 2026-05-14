<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\BacktraceProvider;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Zend_Db_Select;

class Query
{
    const UNCACHED_QUERIES_LOG_FILE = BP.'/var/energetic/db.log';
    const CACHED_QUERIES_LOG_FILE = BP.'/var/energetic/db_cached.log';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var BacktraceProvider
     */
    private $backtraceProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider,
        BacktraceProvider $backtraceProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->backtraceProvider = $backtraceProvider;
    }

    /**
     * @param string|Zend_Db_Select $sql
     * @param mixed $bind
     *
     * @return void
     */
    public function logCachedQuery($sql, $bind)
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_CACHED_QUERIES)) {
            return;
        }

        // create log directory
        if (!file_exists(dirname(self::CACHED_QUERIES_LOG_FILE))) {
            mkdir(dirname(self::CACHED_QUERIES_LOG_FILE));
        }

        file_put_contents(
            self::CACHED_QUERIES_LOG_FILE,
            'energetic_session_id: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::CACHED_QUERIES_LOG_FILE,
            'html_block: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE)) {
            file_put_contents(
                self::CACHED_QUERIES_LOG_FILE,
                'trace: '
                    .PHP_EOL.(implode(PHP_EOL, $this->backtraceProvider->provide())).PHP_EOL,
                FILE_APPEND
            );
        }
        file_put_contents(
            self::CACHED_QUERIES_LOG_FILE,
            'bind: '
                .PHP_EOL.(var_export($bind, true)).PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::CACHED_QUERIES_LOG_FILE,
            'sql: '
                .(string) $sql.PHP_EOL.PHP_EOL,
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
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES)) {
            return;
        }

        $systemEntities = $this->energeticRegistry->get(RegistryMetadataInterface::SYSTEM_ENTITIES);
        $currentProductData = $this->energeticRegistry->get(RegistryMetadataInterface::CURRENT_PRODUCT_DATA);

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

        // create log directory
        if (!file_exists(dirname(self::UNCACHED_QUERIES_LOG_FILE))) {
            mkdir(dirname(self::UNCACHED_QUERIES_LOG_FILE));
        }

        file_put_contents(
            self::UNCACHED_QUERIES_LOG_FILE,
            'energetic_session_id: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::UNCACHED_QUERIES_LOG_FILE,
            'has_request_attributes: '
                .(null === $requestAttributes ? 'false' : 'true').PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::UNCACHED_QUERIES_LOG_FILE,
            'html_block: '
                .($this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? 'null').PHP_EOL,
            FILE_APPEND
        );
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_ENABLE_BACKTRACE)) {
            file_put_contents(
                self::UNCACHED_QUERIES_LOG_FILE,
                'trace: '
                    .PHP_EOL.(implode(PHP_EOL, $this->backtraceProvider->provide())).PHP_EOL,
                FILE_APPEND
            );
        }
        file_put_contents(
            self::UNCACHED_QUERIES_LOG_FILE,
            'bind: '
                .PHP_EOL.(var_export($bind, true)).PHP_EOL,
            FILE_APPEND
        );
        file_put_contents(
            self::UNCACHED_QUERIES_LOG_FILE,
            'sql: '
                .(string) $sql.PHP_EOL.PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * @return void
     */
    public function clearLogs()
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_UNCACHED_QUERIES)
            && !$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_CACHED_QUERIES)
        ) {
            return;
        }

        if (file_exists(self::UNCACHED_QUERIES_LOG_FILE)) {
            file_put_contents(self::UNCACHED_QUERIES_LOG_FILE, '');
        }
        if (file_exists(self::CACHED_QUERIES_LOG_FILE)) {
            file_put_contents(self::CACHED_QUERIES_LOG_FILE, '');
        }
    }
}
