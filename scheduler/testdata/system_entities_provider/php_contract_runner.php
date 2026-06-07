<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util\Sql as SqlUtil;
use PCODE\M2Energetic\Provider\SystemEntitiesProvider;

require_once __DIR__ . '/../php_contract_bootstrap.php';

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php_contract_runner.php <fixture.json> <magento-root> <module-root>\n");
    exit(2);
}

$fixturePath = $argv[1];
$magentoRoot = rtrim($argv[2], DIRECTORY_SEPARATOR);
$moduleRoot = rtrim($argv[3], DIRECTORY_SEPARATOR);
registerM2EnergeticContractAutoload($moduleRoot);

$frameworkRoot = findM2EnergeticContractFrameworkRoot($magentoRoot);
$resourceConnectionPath = $frameworkRoot . '/App/ResourceConnection.php';
$zendDbExprPath = findSystemEntitiesContractVendorFile(
    $magentoRoot,
    [
        'zend-db/library/Zend/Db/Expr.php',
        'zendframework1/library/Zend/Db/Expr.php',
    ]
);
$registryMetadataInterfacePath = $moduleRoot . '/src/Api/RegistryMetadataInterface.php';
$registryPath = $moduleRoot . '/src/Model/Registry.php';
$utilPath = $moduleRoot . '/src/Model/Util/Sql.php';
$providerPath = $moduleRoot . '/src/Provider/SystemEntitiesProvider.php';

foreach (
    [
        $resourceConnectionPath,
        $zendDbExprPath,
        $registryMetadataInterfacePath,
        $registryPath,
        $utilPath,
        $providerPath,
        $fixturePath,
    ] as $path
) {
    if (!is_file($path)) {
        fwrite(STDERR, "Required file not found: " . $path . "\n");
        exit(2);
    }
}

$resetAfterRequestInterfacePath = $frameworkRoot . '/ObjectManager/ResetAfterRequestInterface.php';
if (is_file($resetAfterRequestInterfacePath)) {
    require_once $resetAfterRequestInterfacePath;
} elseif (!interface_exists('Magento\Framework\ObjectManager\ResetAfterRequestInterface', false)) {
    eval('namespace Magento\Framework\ObjectManager; interface ResetAfterRequestInterface { public function _resetState(): void; }');
}

require_once $resourceConnectionPath;
require_once $zendDbExprPath;
require_once $registryMetadataInterfacePath;
require_once $registryPath;
require_once $utilPath;
require_once $providerPath;

$fixture = decodeM2EnergeticContractJsonFile($fixturePath);

/**
 * @param string $magentoRoot
 * @param string[] $packageRelativePaths
 *
 * @return string
 */
function findSystemEntitiesContractVendorFile(string $magentoRoot, array $packageRelativePaths): string
{
    $magentoRoot = rtrim($magentoRoot, DIRECTORY_SEPARATOR);

    foreach (['magento', 'mage-os'] as $packageVendor) {
        foreach ($packageRelativePaths as $packageRelativePath) {
            $candidate = $magentoRoot . '/vendor/' . $packageVendor . '/' . $packageRelativePath;
            if (is_file($candidate)) {
                return $candidate;
            }
        }
    }

    throw new RuntimeException(
        'Required Magento vendor file not found: ' . implode(' or ', $packageRelativePaths)
    );
}

final class SystemEntitiesFixtureResourceConnection extends ResourceConnection
{
    /**
     * @var SystemEntitiesFixtureConnection
     */
    private $connection;

    /**
     * @var string
     */
    private $fixtureTablePrefix;

    /**
     * @param SystemEntitiesFixtureConnection $connection
     * @param string $tablePrefix
     *
     * @return void
     */
    public function __construct(SystemEntitiesFixtureConnection $connection, string $tablePrefix)
    {
        $this->connection = $connection;
        $this->fixtureTablePrefix = $tablePrefix;
    }

    /**
     * @param string $resourceName
     *
     * @return SystemEntitiesFixtureConnection
     */
    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this->connection;
    }

    /**
     * @param string|array $modelEntity
     * @param string|null $connectionName
     *
     * @return string
     */
    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        $tableSuffix = null;
        if (is_array($modelEntity)) {
            [$modelEntity, $tableSuffix] = $modelEntity;
        }

        $tableName = (string) $modelEntity;
        if ($this->fixtureTablePrefix !== '' && strpos($tableName, $this->fixtureTablePrefix) !== 0) {
            $tableName = $this->fixtureTablePrefix . $tableName;
        }
        if ($tableSuffix) {
            $tableName .= '_' . $tableSuffix;
        }

        return $tableName;
    }
}

final class SystemEntitiesFixtureConnection
{
    /**
     * @var array
     */
    private $fixture;

    /**
     * @var string
     */
    private $tablePrefix;

    /**
     * @param array $fixture
     *
     * @return void
     */
    public function __construct(array $fixture)
    {
        $this->fixture = $fixture;
        $this->tablePrefix = (string) ($fixture['table_prefix'] ?? '');
    }

    /**
     * @param string|array $modelEntity
     *
     * @return string
     */
    public function getTableName($modelEntity)
    {
        $tableSuffix = null;
        if (is_array($modelEntity)) {
            [$modelEntity, $tableSuffix] = $modelEntity;
        }

        $tableName = (string) $modelEntity;
        if ($this->tablePrefix !== '' && strpos($tableName, $this->tablePrefix) !== 0) {
            $tableName = $this->tablePrefix . $tableName;
        }
        if ($tableSuffix) {
            $tableName .= '_' . $tableSuffix;
        }

        return $tableName;
    }

    /**
     * @param string $sql
     * @param mixed $value
     *
     * @return string
     */
    public function quoteInto($sql, $value)
    {
        $replacement = $this->quote($value);
        return preg_replace('/\?/', $replacement, $sql, 1);
    }

    /**
     * @return SystemEntitiesFixtureSelect
     */
    public function select(): SystemEntitiesFixtureSelect
    {
        return new SystemEntitiesFixtureSelect();
    }

    /**
     * @param string $sql
     * @param array $bind
     *
     * @return array
     */
    public function fetchAll($sql, array $bind = [])
    {
        if (
            strpos($sql, 'entity_type_id') !== false
            && strpos($sql, 'attribute_code') !== false
            && strpos($sql, 'attribute_id') !== false
            && strpos($sql, 'GROUP_CONCAT') === false
        ) {
            $this->assertTableInSQL($sql, 'eav_attribute');
            return $this->fetchKnownAttributeRows();
        }

        if (strpos($sql, 'GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR') !== false) {
            $this->assertTableInSQL($sql, 'eav_attribute');
            $this->assertTableInSQL($sql, 'catalog_eav_attribute');
            $excludePrice = ($bind[':exclude_attribute_code'] ?? null) === 'price'
                || strpos($sql, "ea.attribute_code <> 'price'") !== false;
            return $this->fetchUsedInProductListingRows($excludePrice);
        }

        throw new RuntimeException('Unsupported SQL in PHP contract runner: ' . $sql);
    }

    /**
     * @param string $sql
     * @param array $bind
     *
     * @return int|null
     */
    public function fetchOne($sql, array $bind = [])
    {
        if (
            strpos($sql, 'root_category_id') !== false
            && strpos($sql, 'store_group') !== false
            && strpos($sql, 'store_id') !== false
        ) {
            $this->assertTableInSQL($sql, 'store');
            $this->assertTableInSQL($sql, 'store_group');
            return $this->fetchStoreRootCategoryId(
                (int) ($bind[':store_id'] ?? $this->fixture['store_id'])
            );
        }

        throw new RuntimeException('Unsupported SQL in PHP contract runner: ' . $sql);
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private function quote($value)
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, 'quote'], $value));
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value === null) {
            return 'NULL';
        }

        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    /**
     * @return array
     */
    private function fetchKnownAttributeRows(): array
    {
        $allowedCodes = array_flip([
            'is_active',
            'status',
            'visibility',
            'manufacturer',
            'media_gallery',
        ]);

        $rows = [];
        foreach ($this->fixture['eav_attribute'] as $row) {
            if (!in_array((int) $row['entity_type_id'], [3, 4], true)) {
                continue;
            }
            if (!isset($allowedCodes[$row['attribute_code']])) {
                continue;
            }
            $rows[] = [
                'entity_type_id' => (int) $row['entity_type_id'],
                'attribute_code' => (string) $row['attribute_code'],
                'attribute_id' => (int) $row['attribute_id'],
            ];
        }

        return $rows;
    }

    /**
     * @param bool $excludePrice
     *
     * @return array
     */
    private function fetchUsedInProductListingRows(bool $excludePrice): array
    {
        $grouped = [];
        foreach ($this->fixture['eav_attribute'] as $row) {
            if ((int) $row['entity_type_id'] !== 4) {
                continue;
            }
            if ((string) $row['backend_type'] === 'static') {
                continue;
            }
            if ($excludePrice && (string) $row['attribute_code'] === 'price') {
                continue;
            }
            if (!$this->isUsedInProductListing((int) $row['attribute_id'])) {
                continue;
            }

            $backendType = (string) $row['backend_type'];
            if (!isset($grouped[$backendType])) {
                $grouped[$backendType] = [];
            }
            $grouped[$backendType][] = (int) $row['attribute_id'];
        }

        ksort($grouped);
        $rows = [];
        foreach ($grouped as $backendType => $attributeIds) {
            sort($attributeIds, SORT_NUMERIC);
            $rows[] = [
                'backend_type' => $backendType,
                'attribute_ids' => implode(',', array_map('strval', $attributeIds)),
            ];
        }

        return $rows;
    }

    /**
     * @param int $attributeId
     *
     * @return bool
     */
    private function isUsedInProductListing(int $attributeId): bool
    {
        foreach ($this->fixture['catalog_eav_attribute'] as $row) {
            if ((int) $row['attribute_id'] === $attributeId) {
                return (int) $row['used_in_product_listing'] === 1;
            }
        }

        return false;
    }

    /**
     * @param int|null $storeId
     *
     * @return int|null
     */
    private function fetchStoreRootCategoryId(?int $storeId = null): ?int
    {
        $storeId = $storeId ?? (int) $this->fixture['store_id'];
        $groupId = null;
        foreach ($this->fixture['store'] as $row) {
            if ((int) $row['store_id'] === $storeId) {
                $groupId = (int) $row['group_id'];
                break;
            }
        }
        if ($groupId === null) {
            return null;
        }

        foreach ($this->fixture['store_group'] as $row) {
            if ((int) $row['group_id'] === $groupId) {
                return (int) $row['root_category_id'];
            }
        }

        return null;
    }

    /**
     * @param string $sql
     * @param string $table
     *
     * @return void
     */
    private function assertTableInSQL(string $sql, string $table): void
    {
        $expected = $this->tablePrefix . $table;
        if (strpos($sql, $expected) === false) {
            throw new RuntimeException(sprintf('Expected SQL to reference table "%s": %s', $expected, $sql));
        }
    }
}

final class SystemEntitiesFixtureSelect
{
    /**
     * @var string[]
     */
    private $columns = [];

    /**
     * @var string|null
     */
    private $from;

    /**
     * @var string[]
     */
    private $joins = [];

    /**
     * @var string[]
     */
    private $where = [];

    /**
     * @var string[]
     */
    private $groups = [];

    /**
     * @param string|array $name
     * @param string|array $columns
     *
     * @return self
     */
    public function from($name, $columns = '*')
    {
        $this->from = $this->tableExpression($name);
        $this->columns = array_merge($this->columns, $this->columnExpressions($columns));

        return $this;
    }

    /**
     * @param string|array $name
     * @param string $condition
     * @param string|array $columns
     *
     * @return self
     */
    public function join($name, $condition, $columns = '*')
    {
        $this->joins[] = sprintf(
            'INNER JOIN %s ON %s',
            $this->tableExpression($name),
            $condition
        );
        $this->columns = array_merge($this->columns, $this->columnExpressions($columns));

        return $this;
    }

    /**
     * @param string $condition
     *
     * @return self
     */
    public function where($condition)
    {
        $this->where[] = $condition;

        return $this;
    }

    /**
     * @param string $group
     *
     * @return self
     */
    public function group($group)
    {
        $this->groups[] = $group;

        return $this;
    }

    /**
     * @return string
     */
    public function __toString()
    {
        $sql = sprintf(
            'SELECT %s FROM %s',
            $this->columns ? implode(', ', $this->columns) : '*',
            $this->from
        );
        if ($this->joins) {
            $sql .= ' ' . implode(' ', $this->joins);
        }
        if ($this->where) {
            $sql .= ' WHERE ' . implode(' AND ', $this->where);
        }
        if ($this->groups) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }

        return $sql;
    }

    /**
     * @param string|array $name
     *
     * @return string
     */
    private function tableExpression($name): string
    {
        if (is_array($name)) {
            $alias = key($name);
            $tableName = current($name);

            return sprintf('%s AS %s', $tableName, $alias);
        }

        return (string) $name;
    }

    /**
     * @param string|array $columns
     *
     * @return string[]
     */
    private function columnExpressions($columns): array
    {
        if ($columns === [] || $columns === null) {
            return [];
        }
        if (!is_array($columns)) {
            return [(string) $columns];
        }

        $expressions = [];
        foreach ($columns as $alias => $column) {
            if (is_int($alias)) {
                $expressions[] = (string) $column;
                continue;
            }
            $expressions[] = sprintf('%s AS %s', (string) $column, $alias);
        }

        return $expressions;
    }
}

$connection = new SystemEntitiesFixtureConnection($fixture);
$resourceConnection = new SystemEntitiesFixtureResourceConnection(
    $connection,
    (string) ($fixture['table_prefix'] ?? '')
);
$registry = new Registry();
$configProvider = createM2EnergeticContractConfigProvider();
initializeM2EnergeticContractRegistry($registry);
$util = new SqlUtil();
$provider = new SystemEntitiesProvider($resourceConnection, $registry, $configProvider, $util);

echo encodeM2EnergeticContractJson(
    $provider->provide((int) $fixture['store_id']),
    JSON_UNESCAPED_SLASHES
) . PHP_EOL;
