<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use Symfony\Component\Yaml\Yaml;

class DumpCollectedDataBeforeSendResponse implements ObserverInterface
{
    use DeferredDependenciesTrait;
    use StatsTrait;

    private const FULL_ACTION_NAME = 'catalog_product_view';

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

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider,
        Util $energeticUtil
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->energeticUtil = $energeticUtil;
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

        if (!$this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT)) {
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

        if (!$collectedQueries) {
            return;
        }

        // mark end of stats gathering during collect,
        // because next we will do our queries (to gather DB schema)
        // and those queries should not be counted in stats
        $this->doneStats();

        $yaml = $this->generateYaml(
            $collectedQueries,
            $requestAttributes
        );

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
     * @param array $collectedQueries
     * @param array $requestAttributes
     *
     * @return string
     */
    private function generateYaml($collectedQueries, $requestAttributes)
    {
        $collectedQueriesYaml = [];
        foreach ($collectedQueries as $index => $query) {
            // make "index" key a first key
            $query = ['index' => $index] + $query;
            $collectedQueriesYaml[] = $query;
        }

        // DBSchemaProvider is used only during collect
        // pull it from deferred dependencies
        $dbSchemaProvider = $this->getDBSchemaProvider();

        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);

        $yamlDumpArgs = [
            [
                'request_attributes' => $requestAttributes,

                // SystemConfigProvider is used only during collect
                // pull it from deferred dependencies
                'system_config' => $this->getSystemConfigProvider()->provide(),

                // SystemEntitiesProvider is used only during collect or logging
                // pull it from deferred dependencies
                'system_entities' => $this->getSystemEntitiesProvider()->provide(),

                'collected_queries' => $collectedQueriesYaml,
                'db_schema' => [
                    'tables_columns' => $dbSchemaProvider->getTablesColumns(),
                    'foreign_keys' => $dbSchemaProvider->getForeignKeys(),
                ],
                'stats' => [
                    StatsMetadataInterface::QUERY => $stats[StatsMetadataInterface::QUERY],
                    StatsMetadataInterface::QUERY_COUNT => $stats[StatsMetadataInterface::QUERY_COUNT],
                    StatsMetadataInterface::SQL_CACHE_ID => $stats[StatsMetadataInterface::SQL_CACHE_ID],
                    StatsMetadataInterface::DEPLOYMENT_CONFIG_GET => $stats[StatsMetadataInterface::DEPLOYMENT_CONFIG_GET],
                    StatsMetadataInterface::GENERATE_CACHED_CONFIG => $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG],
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
        return call_user_func_array([Yaml::class, 'dump'], $yamlDumpArgs);
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged
    }
}
