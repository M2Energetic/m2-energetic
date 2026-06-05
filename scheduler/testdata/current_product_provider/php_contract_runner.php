<?php

declare(strict_types=1);

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;
use PCODE\M2Energetic\Provider\CurrentProductProvider;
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
$registryMetadataInterfacePath = $moduleRoot . '/src/Api/RegistryMetadataInterface.php';
$registryPath = $moduleRoot . '/src/Model/Registry.php';
$utilPath = $moduleRoot . '/src/Model/Util.php';
$systemEntitiesProviderPath = $moduleRoot . '/src/Provider/SystemEntitiesProvider.php';
$currentProductProviderPath = $moduleRoot . '/src/Provider/CurrentProductProvider.php';

foreach ([$resourceConnectionPath, $registryMetadataInterfacePath, $registryPath, $utilPath, $systemEntitiesProviderPath, $currentProductProviderPath, $fixturePath] as $path) {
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
require_once $registryMetadataInterfacePath;
require_once $registryPath;
require_once $utilPath;
require_once $systemEntitiesProviderPath;
require_once $currentProductProviderPath;

$fixture = decodeM2EnergeticContractJsonFile($fixturePath);

final class CurrentProductFixtureResourceConnection extends ResourceConnection
{
    /**
     * @var CurrentProductFixtureConnection
     */
    private $connection;

    /**
     * @var string
     */
    private $fixtureTablePrefix;

    /**
     * @param CurrentProductFixtureConnection $connection
     * @param string $tablePrefix
     *
     * @return void
     */
    public function __construct(CurrentProductFixtureConnection $connection, string $tablePrefix)
    {
        $this->connection = $connection;
        $this->fixtureTablePrefix = $tablePrefix;
    }

    /**
     * @param string $resourceName
     *
     * @return CurrentProductFixtureConnection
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
        return $this->prefixedTableName($modelEntity);
    }

    /**
     * @param string|array $modelEntity
     *
     * @return string
     */
    private function prefixedTableName($modelEntity): string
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

final class CurrentProductFixtureConnection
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
     * @param string $sql
     *
     * @return array
     */
    public function fetchRow($sql)
    {
        if (
            strpos($sql, 'attribute_set_id') !== false
            && strpos($sql, 'type_id') !== false
            && strpos($sql, 'sku') !== false
        ) {
            $this->assertTableInSQL($sql, 'catalog_product_entity');
            return $this->fetchProductBaseData();
        }

        throw new RuntimeException('Unsupported SQL in PHP contract runner: ' . $sql);
    }

    /**
     * @param string $sql
     *
     * @return string|int
     */
    public function fetchOne($sql)
    {
        if (strpos($sql, 'GROUP_CONCAT(category_id SEPARATOR') !== false) {
            $this->assertTableInSQL($sql, 'catalog_category_product');
            return implode(',', array_map('strval', $this->fetchProductCategoryIds()));
        }

        if (strpos($sql, 'SELECT attribute_set_id') !== false) {
            $this->assertTableInSQL($sql, 'catalog_product_entity');
            return $this->fetchProductAttributeSetId();
        }

        if (strpos($sql, 'SELECT value') !== false) {
            $this->assertTableInSQL($sql, 'catalog_product_entity_int');
            return $this->fetchProductManufacturerAttributeValue();
        }

        if (strpos($sql, 'SELECT sg.root_category_id') !== false) {
            $this->assertTableInSQL($sql, 'store');
            $this->assertTableInSQL($sql, 'store_group');
            return $this->fetchStoreRootCategoryId();
        }

        throw new RuntimeException('Unsupported SQL in PHP contract runner: ' . $sql);
    }

    /**
     * @param string $sql
     *
     * @return array
     */
    public function fetchAll($sql)
    {
        if (strpos($sql, 'values_by_attribute.value') !== false) {
            $this->assertTableInSQL($sql, 'eav_entity_attribute');
            $this->assertTableInSQL($sql, 'eav_attribute');
            $this->assertTableInSQL($sql, 'catalog_eav_attribute');
            $this->assertTableInSQL($sql, 'catalog_product_entity_int');
            $this->assertTableInSQL($sql, 'catalog_product_entity_text');
            $this->assertTableInSQL($sql, 'catalog_product_entity_varchar');
            return $this->fetchFrontendAttributeOptionRows();
        }

        if (strpos($sql, 'catalog_product_super_attribute') !== false) {
            $this->assertTableInSQL($sql, 'catalog_product_super_attribute');
            $this->assertTableInSQL($sql, 'catalog_product_super_link');
            $this->assertTableInSQL($sql, 'catalog_product_entity_int');
            return $this->fetchConfigurableSwatchOptionRows();
        }

        if (strpos($sql, 'SELECT entity_type_id, attribute_code, attribute_id') !== false) {
            $this->assertTableInSQL($sql, 'eav_attribute');
            return $this->fetchKnownAttributeRows();
        }

        if (
            strpos($sql, 'eav_entity_attribute') !== false
            && strpos($sql, 'GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR') !== false
        ) {
            $this->assertTableInSQL($sql, 'eav_entity_attribute');
            $this->assertTableInSQL($sql, 'eav_attribute');
            return $this->fetchCurrentProductAttributesRows();
        }

        if (strpos($sql, 'GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR') !== false) {
            $this->assertTableInSQL($sql, 'eav_attribute');
            $this->assertTableInSQL($sql, 'catalog_eav_attribute');
            $excludePrice = strpos($sql, "ea.attribute_code <> 'price'") !== false;
            return $this->fetchUsedInProductListingRows($excludePrice);
        }

        throw new RuntimeException('Unsupported SQL in PHP contract runner: ' . $sql);
    }

    /**
     * @param string $sql
     *
     * @return array
     */
    public function fetchAssoc($sql)
    {
        if (strpos($sql, 'SELECT entity_id, path') !== false) {
            $this->assertTableInSQL($sql, 'catalog_category_entity');
            return $this->fetchCategoryPathRows();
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
    private function fetchProductCategoryIds(): array
    {
        $ids = [];
        foreach ($this->fixture['catalog_category_product'] as $row) {
            if ((int) $row['product_id'] !== (int) $this->fixture['product_id']) {
                continue;
            }
            $ids[] = (int) $row['category_id'];
        }

        return $ids;
    }

    /**
     * @return array
     */
    private function fetchCategoryPathRows(): array
    {
        $categoryIds = $this->fetchProductCategoryIds();
        $rows = [];
        foreach ($this->fixture['catalog_category_entity'] as $row) {
            if (!in_array((int) $row['entity_id'], $categoryIds, true)) {
                continue;
            }
            $rows[(int) $row['entity_id']] = [
                'entity_id' => (int) $row['entity_id'],
                'path' => (string) $row['path'],
            ];
        }

        return $rows;
    }

    /**
     * @return array
     */
    private function fetchFrontendAttributeOptionRows(): array
    {
        $values = [];
        foreach ($this->fixture['catalog_product_entity_int'] ?? [] as $row) {
            $this->setFrontendAttributeOptionValue($values, $row, (string) $row['value']);
        }
        foreach ($this->fixture['catalog_product_entity_text'] ?? [] as $row) {
            $this->setFrontendAttributeOptionValue($values, $row, (string) $row['value']);
        }
        foreach ($this->fixture['catalog_product_entity_varchar'] ?? [] as $row) {
            $this->setFrontendAttributeOptionValue($values, $row, (string) $row['value']);
        }

        $attributeSetId = $this->fetchProductAttributeSetId();
        $attributeIds = [];
        foreach ($this->fixture['eav_entity_attribute'] as $row) {
            if ((int) $row['attribute_set_id'] !== $attributeSetId) {
                continue;
            }
            $attributeId = (int) $row['attribute_id'];
            $attribute = $this->findAttribute($attributeId);
            if ($attribute === null) {
                continue;
            }
            if ((int) $attribute['entity_type_id'] !== 4) {
                continue;
            }
            if (!in_array((string) ($attribute['frontend_input'] ?? ''), ['select', 'multiselect'], true)) {
                continue;
            }
            if (!$this->isVisibleOnFront($attributeId)) {
                continue;
            }
            $attributeIds[] = $attributeId;
        }

        sort($attributeIds, SORT_NUMERIC);
        $rows = [];
        foreach ($attributeIds as $attributeId) {
            $rows[] = [
                'attribute_id' => (int) $attributeId,
                'value' => $values[$attributeId] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @return array
     */
    private function fetchConfigurableSwatchOptionRows(): array
    {
        $superAttributes = [];
        foreach ($this->fixture['catalog_product_super_attribute'] ?? [] as $row) {
            if ((int) $row['product_id'] !== (int) $this->fixture['product_id']) {
                continue;
            }
            $superAttributes[] = $row;
        }

        usort($superAttributes, function (array $left, array $right): int {
            $positionDiff = (int) $left['position'] <=> (int) $right['position'];
            if ($positionDiff !== 0) {
                return $positionDiff;
            }

            return (int) $left['product_super_attribute_id'] <=> (int) $right['product_super_attribute_id'];
        });

        $links = [];
        foreach ($this->fixture['catalog_product_super_link'] ?? [] as $row) {
            if ((int) $row['parent_id'] !== (int) $this->fixture['product_id']) {
                continue;
            }
            $links[] = $row;
        }

        usort($links, function (array $left, array $right): int {
            return (int) $left['product_id'] <=> (int) $right['product_id'];
        });

        $rows = [];
        foreach ($links as $link) {
            foreach ($superAttributes as $superAttribute) {
                $value = $this->fetchProductIntValue(
                    (int) $link['product_id'],
                    (int) $superAttribute['attribute_id'],
                    (int) $this->fixture['store_id']
                );
                if ($value === null) {
                    continue;
                }
                $rows[] = [
                    'option_id' => (string) $value,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param array $values
     * @param array $row
     * @param string $value
     *
     * @return void
     */
    private function setFrontendAttributeOptionValue(array &$values, array $row, string $value): void
    {
        if ((int) $row['entity_id'] !== (int) $this->fixture['product_id']) {
            return;
        }
        $storeId = (int) $row['store_id'];
        if ($storeId !== 0 && $storeId !== (int) $this->fixture['store_id']) {
            return;
        }

        $attributeId = (int) $row['attribute_id'];
        if ($storeId === 0 && isset($values[$attributeId])) {
            return;
        }

        $values[$attributeId] = $value;
    }

    /**
     * @return int
     */
    private function fetchStoreRootCategoryId(): int
    {
        $storeGroupId = null;
        foreach ($this->fixture['store'] as $row) {
            if ((int) $row['store_id'] !== (int) $this->fixture['store_id']) {
                continue;
            }
            $storeGroupId = (int) $row['group_id'];
            break;
        }
        if ($storeGroupId === null) {
            return 0;
        }

        foreach ($this->fixture['store_group'] as $row) {
            if ((int) $row['group_id'] === $storeGroupId) {
                return (int) $row['root_category_id'];
            }
        }

        return 0;
    }

    /**
     * @return int
     */
    private function fetchProductAttributeSetId(): int
    {
        foreach ($this->fixture['catalog_product_entity'] as $row) {
            if ((int) $row['entity_id'] === (int) $this->fixture['product_id']) {
                return (int) $row['attribute_set_id'];
            }
        }

        return 0;
    }

    /**
     * @param int $entityId
     * @param int $attributeId
     * @param int $storeId
     *
     * @return int|null
     */
    private function fetchProductIntValue(int $entityId, int $attributeId, int $storeId): ?int
    {
        $defaultValue = null;
        foreach ($this->fixture['catalog_product_entity_int'] as $row) {
            if ((int) $row['entity_id'] !== $entityId) {
                continue;
            }
            if ((int) $row['attribute_id'] !== $attributeId) {
                continue;
            }
            if ((int) $row['store_id'] === $storeId) {
                return (int) $row['value'];
            }
            if ((int) $row['store_id'] === 0) {
                $defaultValue = (int) $row['value'];
            }
        }

        return $defaultValue;
    }

    /**
     * @return array
     */
    private function fetchProductBaseData(): array
    {
        foreach ($this->fixture['catalog_product_entity'] as $row) {
            if ((int) $row['entity_id'] !== (int) $this->fixture['product_id']) {
                continue;
            }

            return [
                'attribute_set_id' => (int) $row['attribute_set_id'],
                'type_id' => (string) ($row['type_id'] ?? ''),
                'sku' => (string) ($row['sku'] ?? ''),
            ];
        }

        return [
            'attribute_set_id' => 0,
            'type_id' => '',
            'sku' => '',
        ];
    }

    /**
     * @return array
     */
    private function fetchCurrentProductAttributesRows(): array
    {
        $attributeSetId = $this->fetchProductAttributeSetId();
        $grouped = [];
        foreach ($this->fixture['eav_entity_attribute'] as $row) {
            if ((int) $row['attribute_set_id'] !== $attributeSetId) {
                continue;
            }

            $attribute = $this->findAttribute((int) $row['attribute_id']);
            if ($attribute === null) {
                continue;
            }
            if ((int) $attribute['entity_type_id'] !== 4) {
                continue;
            }
            if ((string) $attribute['backend_type'] === 'static') {
                continue;
            }

            $backendType = (string) $attribute['backend_type'];
            if (!isset($grouped[$backendType])) {
                $grouped[$backendType] = [];
            }
            $grouped[$backendType][] = (int) $attribute['attribute_id'];
        }

        return $this->groupedAttributeRows($grouped);
    }

    /**
     * @return int
     */
    private function fetchProductManufacturerAttributeValue(): int
    {
        $manufacturerAttributeId = $this->findProductAttributeId('manufacturer');
        foreach ($this->fixture['catalog_product_entity_int'] as $row) {
            if ((int) $row['store_id'] !== 0) {
                continue;
            }
            if ((int) $row['attribute_id'] !== $manufacturerAttributeId) {
                continue;
            }
            if ((int) $row['entity_id'] !== (int) $this->fixture['product_id']) {
                continue;
            }

            return (int) $row['value'];
        }

        return 0;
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

        return $this->groupedAttributeRows($grouped);
    }

    /**
     * @param array $grouped
     *
     * @return array
     */
    private function groupedAttributeRows(array $grouped): array
    {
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
     * @return array|null
     */
    private function findAttribute(int $attributeId): ?array
    {
        foreach ($this->fixture['eav_attribute'] as $row) {
            if ((int) $row['attribute_id'] === $attributeId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param string $attributeCode
     *
     * @return int
     */
    private function findProductAttributeId(string $attributeCode): int
    {
        foreach ($this->fixture['eav_attribute'] as $row) {
            if ((int) $row['entity_type_id'] !== 4) {
                continue;
            }
            if ((string) $row['attribute_code'] === $attributeCode) {
                return (int) $row['attribute_id'];
            }
        }

        return 0;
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
     * @param int $attributeId
     *
     * @return bool
     */
    private function isVisibleOnFront(int $attributeId): bool
    {
        foreach ($this->fixture['catalog_eav_attribute'] as $row) {
            if ((int) $row['attribute_id'] === $attributeId) {
                return (int) ($row['is_visible_on_front'] ?? 0) === 1;
            }
        }

        return false;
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

$connection = new CurrentProductFixtureConnection($fixture);
$resourceConnection = new CurrentProductFixtureResourceConnection(
    $connection,
    (string) ($fixture['table_prefix'] ?? '')
);
$registry = new Registry();
$configProvider = createM2EnergeticContractConfigProvider();
initializeM2EnergeticContractRegistry($registry);
$util = new Util();
$systemEntitiesProvider = new SystemEntitiesProvider($resourceConnection, $registry, $configProvider, $util);
$provider = new CurrentProductProvider($resourceConnection, $registry, $configProvider, $util);
$reflection = new ReflectionClass($provider);
$systemEntitiesProviderProperty = $reflection->getProperty('systemEntitiesProvider');
if (PHP_VERSION_ID < 80100) {
    $systemEntitiesProviderProperty->setAccessible(true);
}
$systemEntitiesProviderProperty->setValue($provider, $systemEntitiesProvider);

echo encodeM2EnergeticContractJson(
    $provider->provide((int) $fixture['store_id'], (int) $fixture['product_id']),
    JSON_UNESCAPED_SLASHES
) . PHP_EOL;
