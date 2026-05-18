<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

// use Magento\Framework\App\CacheInterface; // TODO: remove
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
// use PCODE\M2Energetic\Api\CacheMetadataInterface; // TODO: remove
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\DeferredDependenciesTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Symfony\Component\Yaml\Yaml;

class DumpCollectedDataBeforeSendResponse implements ObserverInterface
{
    use DeferredDependenciesTrait;

    const FULL_ACTION_NAME = 'catalog_product_view';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Util
     */
    private $energeticUtil;

    // TODO: remove
    // /**
    //  * @var CacheInterface
    //  */
    // private $cache;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider,
        Util $energeticUtil
        // CacheInterface $cache // TODO: remove
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->energeticUtil = $energeticUtil;
        // $this->cache = $cache; // TODO: remove
    }

    /**
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            return;
        }

        if (!$this->isCollect()) {
            return;
        }

        $requestAttributes = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::REQUEST_ATTRIBUTES) ?? null;

        if (!$requestAttributes
            || $requestAttributes['full_action_name'] !== self::FULL_ACTION_NAME
        ) {
            return;
        }

        $collectedQueries = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::COLLECTED_QUERIES) ?? [];

        // TODO: remove
        // $this->cache->clean(
        //     // Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG,
        //     [CacheMetadataInterface::CACHE_TAG.'_'.strtoupper($requestAttributes['session_id'])]
        // );

        if (!$collectedQueries) {
            return;
        }

        $collectedQueriesYaml = [];
        foreach ($collectedQueries as $index => $query) {
            $query['index'] = $index;
            $collectedQueriesYaml[] = $query;
        }

        // DBSchemaProvider is used only during collect
        // pull it from deferred dependencies
        $dbSchemaProvider = $this->getDBSchemaProvider();

        $yamlDumpArgs = [
            [
                'request_attributes' => $requestAttributes,

                // SystemEntitiesProvider is used only during collect or logging
                // pull it from deferred dependencies
                'system_entities' => $this->getSystemEntitiesProvider()->provide(),

                'collected_queries' => $collectedQueriesYaml,
                'db_schema' => [
                    'tables_columns' => $dbSchemaProvider->getTablesColumns(),
                    'foreign_keys' => $dbSchemaProvider->getForeignKeys(),
                ],
            ],
            90,
            4,
        ];

        $yamlDumpHasFlagsParam = $this->energeticUtil->methodHasParameter(
            Yaml::class,
            'dump',
            'flags'
        );
        if ($yamlDumpHasFlagsParam) {
            $yamlDumpArgs[] = 128; // Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK
        }

        // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
        $yaml = call_user_func_array([Yaml::class, 'dump'], $yamlDumpArgs);
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged

        $uri = $requestAttributes['uri'];
        $uri = substr($uri, 1);

        # strip path, leave only last part
        $uri = explode('/', $uri);
        $uri = end($uri);
        if (!$uri) {
            $uri = $requestAttributes['current_product']['entity_id'];
        }

        $fileNameSuffix = '';
        $isColdRequest = $requestAttributes['is_cold_request'];
        if ($isColdRequest) {
            $fileNameSuffix = '_cold';
        }

        $fileName = "/input_$uri$fileNameSuffix.yaml";

        file_put_contents(BP.$fileName, $yaml);
    }

    /**
     * @return bool
     */
    private function isCollect()
    {
        return $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }
}
