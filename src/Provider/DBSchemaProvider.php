<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;

class DBSchemaProvider
{
    use DeferredAssertTrait;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var array|null
     */
    private $tablesColumnsCache = null;

    /**
     * @var array|null
     */
    private $foreignKeysCache = null;

    public function __construct(
        ResourceConnection $resourceConnection,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * Fetches the database schema from MySQL and returns it as an array.
     *
     * @return array
     */
    public function getTablesColumns(): array
    {
        if (null === $this->tablesColumnsCache) {
            $result = [];

            $connection = $this->resourceConnection->getConnection();

            $tables = $connection->fetchCol('SHOW TABLES');
            foreach ($tables as $table) {
                $columns = $connection->fetchCol(
                    'SHOW COLUMNS FROM ' . $connection->quoteIdentifier($table)
                );

                $result[$table] = $columns;
            }

            $this->tablesColumnsCache = $result;
        }

        return $this->tablesColumnsCache;
    }

    /**
     * @return array
     */
    public function getForeignKeys(): array
    {
        if (null === $this->foreignKeysCache) {
            $connection = $this->resourceConnection->getConnection();

            $tables = $connection->fetchCol('SHOW TABLES');

            $relations = [];
            $pattern = '/CONSTRAINT `[^`]+` FOREIGN KEY \(`([^`]+)`\) '
                . 'REFERENCES `([^`]+)` \(`([^`]+)`\)/';

            foreach ($tables as $table) {
                $sql = 'SHOW CREATE TABLE ' . $connection->quoteIdentifier($table);
                $row = $connection->fetchRow($sql);
                if (!$row) {
                    continue;
                }

                $values = array_values($row);
                $createStmt = $values[1] ?? '';
                if ($createStmt === '') {
                    continue;
                }

                $matches = [];
                if (preg_match_all($pattern, $createStmt, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $col = $match[1];
                        $refTable = $match[2];
                        $refCol = $match[3];

                        $relations[] = [$table, $col, $refTable, $refCol];
                    }
                }
            }

            $result = [];
            foreach ($relations as [$table, $col, $refTable, $refCol]) {
                $result["{$table}.{$col}"] = [$refTable, $refCol];
            }

            $this->foreignKeysCache = $result;
        }

        return $this->foreignKeysCache;
    }
}
