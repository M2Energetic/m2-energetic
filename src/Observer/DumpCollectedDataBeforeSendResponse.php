<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Api\ConceptDTOInterface;
use PCODE\M2Energetic\Provider\ConceptsProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use Symfony\Component\Yaml\Yaml;

class DumpCollectedDataBeforeSendResponse implements ObserverInterface
{
    use CollectTrait;
    use DeferredDependenciesTrait;
    use StatsTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var ConceptsProvider
     */
    private $conceptsProvider;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        ConceptsProvider $conceptsProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->conceptsProvider = $conceptsProvider;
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
        if (!$requestAttributes) {
            return;
        }

        $collectFullActionName = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME);
        if ($requestAttributes['full_action_name'] !== $collectFullActionName) {
            return;
        }

        $collectedQueries = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::COLLECTED_QUERIES) ?? [];

        if (!$collectedQueries) {
            return;
        }

        // mark end of stats gathering during collect,
        // next we will do our own queries (to get DB schema)
        // and those queries should not be counted in stats
        $this->doneStats();

        $yaml = $this->generateYaml(
            $collectedQueries,
            $requestAttributes
        );

        $fileName = $this->generateFileName(
            $requestAttributes,
            $collectFullActionName
        );

        // Filesystem is used only during collect
        // pull it from deferred dependencies
        $this->getFilesystem()->saveVarFile($fileName, $yaml);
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

        // SystemConfigProvider is used only during collect
        // pull it from deferred dependencies
        $systemConfig = $this->getSystemConfigProvider()->provide();
        $systemConfig['magento_metadata']['is_hyva'] = $this
            ->getIsHyvaProvider()
            ->provide($requestAttributes['store_id']);
        $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);

        $yamlDumpArgs = [
            [
                'system_config' => $systemConfig,

                'request_attributes' => $requestAttributes,

                // SystemEntitiesProvider is used only during collect or logging
                // pull it from deferred dependencies
                'system_entities' => $this->getSystemEntitiesProvider()->provide(
                    $requestAttributes['store_id']
                ),
                'concepts' => array_map(
                    function (ConceptDTOInterface $c) { return $c->toArray(); },
                    $this->getConcepts(
                        $systemConfig['table_prefix'],
                        $requestAttributes['website_id'],
                        $requestAttributes['store_id'],
                        $requestAttributes['current_customer']['entity_id'] ?? null,
                        $requestAttributes['current_product']['entity_id'] ?? null
                    )
                ),

                'collected_queries' => $collectedQueriesYaml,
                'db_schema' => [
                    'tables_columns' => $dbSchemaProvider->getTablesColumns(),
                    'foreign_keys' => $dbSchemaProvider->getForeignKeys(),
                ],
                'stats' => [
                    StatsMetadataInterface::QUERY => $stats[StatsMetadataInterface::QUERY],
                    StatsMetadataInterface::QUERY_COUNT => $stats[StatsMetadataInterface::QUERY_COUNT],
                    StatsMetadataInterface::CACHEABLE_QUERY_COUNT => $stats[StatsMetadataInterface::CACHEABLE_QUERY_COUNT],
                    StatsMetadataInterface::SQL_CACHE_ID => $stats[StatsMetadataInterface::SQL_CACHE_ID],
                    StatsMetadataInterface::DEPLOYMENT_CONFIG_GET => $stats[StatsMetadataInterface::DEPLOYMENT_CONFIG_GET],
                    StatsMetadataInterface::GENERATE_CACHED_CONFIG => $stats[StatsMetadataInterface::GENERATE_CACHED_CONFIG],
                ],
            ],
            90,
            4,
        ];

        // ReflectionUtil is used only during collect
        // pull it from deferred dependencies
        $yamlDumpHasFlagsParam = $this->getReflectionUtil()->methodHasParameter(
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

    /**
     * @param array $requestAttributes
     * @param string $collectFullActionName
     *
     * @return string
     */
    private function generateFileName(
        $requestAttributes,
        $collectFullActionName
    ) {
        $fileNameSuffix = '';
        $isColdRequest = $requestAttributes['is_cold_request'];
        if ($isColdRequest) {
            $fileNameSuffix = '_cold';
        }

        $hyvaDirectory = '';
        if ($this->getIsHyvaProvider()->provide($requestAttributes['store_id'])) {
            $hyvaDirectory = 'hyva/';
        }

        return sprintf(
            '%s/%s%s/%s/%s%s.yaml',
            CollectMetadataInterface::OUTPUT_DIRECTORY,
            $hyvaDirectory,
            $collectFullActionName,
            $requestAttributes['current_product']['product_type'],
            $requestAttributes['current_customer']['entity_id'] ? 'customer' : 'guest',
            $fileNameSuffix
        );
    }

    /**
     * @param string $tablePrefix
     * @param int $currentWebsiteId
     * @param int $currentStoreId
     * @param int|null $currentCustomerId
     * @param int|null $currentProductId
     *
     * @return ConceptDTOInterface[]
     */
    private function getConcepts(
        $tablePrefix,
        $currentWebsiteId,
        $currentStoreId,
        $currentCustomerId,
        $currentProductId
    ) {
        $currentCustomerId = $currentCustomerId ? (int) $currentCustomerId : null;
        $currentProductId = $currentProductId ? (int) $currentProductId : null;

        return $this->conceptsProvider->provide(
            $tablePrefix,
            (int) $currentWebsiteId,
            (int) $currentStoreId,
            $currentCustomerId,
            $currentProductId
        );
    }
}
