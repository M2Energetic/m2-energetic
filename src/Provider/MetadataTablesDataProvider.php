<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Api\MetadataTablesInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Model\Util\Sql as EnergeticSqlUtil;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class MetadataTablesDataProvider
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticSqlUtil
     */
    private $energeticSqlUtil;

    /**
     * @var array
     */
    private $extraTablesColumns;

    public function __construct(
        ResourceConnection $resourceConnection,
        EnergeticRegistry $energeticRegistry,
        EnergeticSqlUtil $energeticSqlUtil,
        array $extraTablesColumns = []
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticSqlUtil = $energeticSqlUtil;
        $this->extraTablesColumns = $extraTablesColumns;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $tablePrefix
     *
     * @return array
     */
    public function provide($tablePrefix)
    {
        $result = [];

        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();

            $tableColumns = array_merge(
                MetadataTablesInterface::TABLES_COLUMNS,
                $this->extraTablesColumns
            );
            $dbSchemaTablesColumns = $this->getDBSchemaProvider()->getTablesColumns();

            foreach ($tableColumns as $tableName => $tableColumnsData) {
                if (in_array($tableName, MetadataTablesInterface::TABLES_EXCLUDE)) {
                    continue;
                }

                $tableNamePrefixed = $tablePrefix . $tableName;
                if (!isset($dbSchemaTablesColumns[$tableNamePrefixed])) {
                    continue;
                }

                $includeColumns = $tableColumnsData['include_columns'];
                $excludeColumns = $tableColumnsData['exclude_columns'];
                $dbSchemaTableColumns = $dbSchemaTablesColumns[$tableNamePrefixed];

                $tableColumns = [];
                foreach ($dbSchemaTableColumns as $column) {
                    if (null != $includeColumns) {
                        if (!in_array($column, $includeColumns)) {
                            continue;
                        }
                    }
                    if (in_array($column, $excludeColumns)) {
                        continue;
                    }
                    $tableColumns[] = $column;
                }

                $quotedTableColumns = [];
                foreach ($tableColumns as $tableColumn) {
                    $quotedTableColumns[] = $connection->quoteIdentifier($tableColumn);
                }

                $sql = sprintf(
                    'SELECT %s FROM %s',
                    implode(', ', $quotedTableColumns),
                    $connection->quoteIdentifier($tableNamePrefixed)
                );

                $sql = $this->energeticSqlUtil->normalizeEnergeticSql(
                    $sql,
                    'MetadataTablesDataProvider'
                );
                $rows = $connection->fetchAll($sql);

                $result[$tableNamePrefixed] = [
                    'columns' => $tableColumns,
                    'rows' => $rows,
                ];
            }
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }

        return $result;
    }
}
